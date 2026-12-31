<?php

namespace App\Modules\Inbox;

use App\Support\Words;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Reads what Meta posts to us. One post can hold messages for many shops, and fields that
 * we do not know. What is not understood is left out; it never stops the rest.
 */
final class MetaPost
{
    /** @see https://developers.facebook.com/documentation/business-messaging/whatsapp/support/error-codes */
    public const TOO_LATE = [131047];

    public const NO_MONEY = [131042];

    private const LONGEST = 5000;

    /** Messenger lets a person send some thirty pictures at once. */
    private const MOST_TOGETHER = 30;

    private const MESSENGER_KINDS = ['image' => 'photo', 'audio' => 'voice', 'video' => 'video', 'reel' => 'video', 'ig_reel' => 'video', 'file' => 'file', 'location' => 'place'];

    private const WHATSAPP_KINDS = ['image' => 'photo', 'audio' => 'voice', 'video' => 'video', 'document' => 'file', 'sticker' => 'sticker', 'location' => 'place'];

    /**
     * @param  array<mixed>  $post
     * @return list<Heard|Told|Changed|Pressed>
     */
    public static function read(array $post): array
    {
        $found = [];
        foreach (self::rows($post, 'entry') as $entry) {
            if (($post['object'] ?? null) === 'page') {
                $page = self::text($entry, 'id');
                // "standby" is the same talk while another program of the seller holds it.
                foreach ([...self::rows($entry, 'messaging'), ...self::rows($entry, 'standby')] as $event) {
                    array_push($found, ...self::messenger($page, $event));
                }
            } elseif (($post['object'] ?? null) === 'whatsapp_business_account') {
                foreach (self::rows($entry, 'changes') as $change) {
                    array_push($found, ...self::whatsapp((string) self::text($change, 'field'), self::row($change, 'value')));
                }
            }
        }

        return array_values(array_filter($found));
    }

    /**
     * @param  array<mixed>  $event
     * @return list<Heard|Told|Changed|Pressed>
     */
    private static function messenger(?string $page, array $event): array
    {
        $message = self::row($event, 'message');
        $fromUs = ($message['is_echo'] ?? false) === true;
        $person = self::text(self::row($event, $fromUs ? 'recipient' : 'sender'), 'id');
        if ($page === null || $person === null || $person === $page) {
            return [];
        }
        foreach (['delivery' => 'delivered', 'read' => 'read'] as $name => $state) {
            $row = self::row($event, $name);
            if ($row !== []) {
                $ids = array_values(array_filter(is_array($row['mids'] ?? null) ? $row['mids'] : [], is_string(...)));

                return [new Told('messenger', $page, $state, array_slice($ids, 0, 200), person: $person, upTo: self::time($row['watermark'] ?? null, 1000))];
            }
        }
        $at = self::time($event['timestamp'] ?? null, 1000) ?? now();
        $edit = self::row($event, 'message_edit');
        if ($edit !== []) {
            [$id, $body] = [self::text($edit, 'mid'), self::words($edit['text'] ?? null)];

            return $id === null || $body === null ? [] : [new Changed('messenger', $page, $person, null, $id, $body, $at)];
        }
        $ad = self::number(self::row($event, 'referral')['ad_id'] ?? null);
        if ($message === [] && $ad !== null) {
            return [new Pressed('messenger', $page, $person, $ad, $at)];
        }
        // A button that was pressed says its own words.
        $pressed = self::row($event, 'postback');
        $id = self::text($message, 'mid') ?? self::text($pressed, 'mid');
        // Room for a count behind it, see below.
        if ($id === null || strlen($id) > 290) {
            return [];
        }
        if (($message['is_deleted'] ?? false) === true) {
            return $fromUs ? [] : [new Changed('messenger', $page, $person, null, $id, null, $at)];
        }

        $body = self::words($message['text'] ?? $pressed['title'] ?? null);
        $found = [];
        // Three pictures sent together are one message there and three lines here. The words stand with the first.
        foreach (array_slice(self::rows($message, 'attachments'), 0, self::MOST_TOGETHER) ?: [[]] as $n => $attached) {
            $found[] = self::part($page, $person, $n === 0 ? $id : "$id#$n", $fromUs, $at, $attached, $n === 0 ? $body : null,
                $fromUs && $n === 0 ? self::key($message['metadata'] ?? null) : null,
                self::number(self::row($message, 'referral')['ad_id'] ?? self::row($pressed, 'referral')['ad_id'] ?? null));
        }

        return $found;
    }

    /** @param array<mixed> $attached */
    private static function part(string $page, string $person, string $id, bool $fromUs, Carbon $at, array $attached, ?string $body, ?string $key, ?string $ad): Heard
    {
        $kind = $attached === [] ? 'text' : self::MESSENGER_KINDS[(string) self::text($attached, 'type')] ?? 'other';
        $payload = self::row($attached, 'payload');
        if ($kind === 'photo' && isset($payload['sticker_id'])) {
            $kind = 'sticker';
        }
        // A shared link comes as words and as a card. The words are enough.
        if ($kind === 'other' && $body !== null || $kind === 'text' && $body === null) {
            $kind = $body === null ? 'other' : 'text';
        }

        return new Heard(
            'messenger', $page, $person, null, null, $id, $fromUs, $at, $kind, $body, $kind === 'photo' ? self::address($payload['url'] ?? null) : null, $key, $ad,
        );
    }

    /**
     * @param  array<mixed>  $value
     * @return list<Heard|Told|Changed|null>
     */
    private static function whatsapp(string $field, array $value): array
    {
        $line = self::text(self::row($value, 'metadata'), 'phone_number_id');
        if ($line === null || ! in_array($field, ['messages', 'smb_message_echoes'], true)) {
            return [];
        }
        $found = [];
        foreach (self::rows($value, 'messages') as $message) {
            $found[] = self::whatsappMessage($line, $message, false, self::rows($value, 'contacts'));
        }
        // What the seller wrote in the WhatsApp Business app on the phone.
        foreach (self::rows($value, 'message_echoes') as $message) {
            $found[] = self::whatsappMessage($line, $message, true, []);
        }
        foreach (self::rows($value, 'statuses') as $status) {
            $found[] = self::whatsappStatus($line, $status);
        }

        return $found;
    }

    /**
     * @param  array<mixed>  $message
     * @param  list<array<mixed>>  $contacts
     */
    private static function whatsappMessage(string $line, array $message, bool $fromUs, array $contacts): Heard|Changed|null
    {
        [$id, $type] = [self::text($message, 'id'), (string) self::text($message, 'type')];
        $person = self::text($message, $fromUs ? 'to_user_id' : 'from_user_id');
        $phone = self::phone($message[$fromUs ? 'to' : 'from'] ?? null);
        // A thumb on a message is no message, and a group is not a buyer.
        if ($id === null || strlen($id) > 300 || ($person === null && $phone === null) || isset($message['group_id']) || in_array($type, ['reaction', 'system'], true)) {
            return null;
        }
        if ($type === 'edit' || $type === 'revoke') {
            $row = self::row($message, $type);
            [$first, $now] = [self::text($row, 'original_message_id'), self::row($row, 'message')];
            $part = self::row($now, (string) self::text($now, 'type'));
            $body = $type === 'revoke' ? null : self::words($part['body'] ?? $part['caption'] ?? null);

            return $fromUs || $first === null || ($type === 'edit' && $body === null) ? null : new Changed('whatsapp', $line, $person, $phone, $first, $body, self::time($message['timestamp'] ?? null, 1) ?? now());
        }
        $name = null;
        foreach ($contacts as $contact) {
            if (($person !== null && self::text($contact, 'user_id') === $person) || ($phone !== null && self::phone($contact['wa_id'] ?? null) === $phone)) {
                $profile = self::row($contact, 'profile');
                $name = self::text($profile, 'name') ?? self::text($profile, 'username');
            }
        }

        $part = self::row($message, $type);
        $body = self::words(match ($type) {
            'text' => $part['body'] ?? null,
            'button' => $part['text'] ?? null,
            'interactive' => self::row($part, 'button_reply')['title'] ?? self::row($part, 'list_reply')['title'] ?? null,
            'document' => $part['caption'] ?? $part['filename'] ?? null,
            default => $part['caption'] ?? null,
        });
        $kind = self::WHATSAPP_KINDS[$type] ?? ($body === null ? 'other' : 'text');

        return new Heard(
            'whatsapp', $line, $person === null || strlen($person) > 160 ? null : $person, $phone, $name, $id, $fromUs, self::time($message['timestamp'] ?? null, 1) ?? now(), $kind, $body,
            $kind === 'photo' ? self::number($part['id'] ?? null) : null, null, self::number(self::row($message, 'referral')['source_id'] ?? null),
        );
    }

    /** @param array<mixed> $status */
    private static function whatsappStatus(string $line, array $status): ?Told
    {
        [$id, $state] = [self::text($status, 'id'), self::text($status, 'status')];
        if ($id === null || ! in_array($state, ['sent', 'delivered', 'read', 'failed'], true)) {
            return null;
        }
        $price = self::row($status, 'pricing');
        $code = (self::rows($status, 'errors')[0] ?? [])['code'] ?? null;

        return new Told(
            'whatsapp', $line, $state, [$id], self::key($status['biz_opaque_callback_data'] ?? null),
            fault: $state !== 'failed' ? null : (in_array($code, self::TOO_LATE, true) ? 'closed' : (in_array($code, self::NO_MONEY, true) ? 'money' : 'refused')),
            // "billable" goes away one day; then the type says it.
            charged: is_bool($price['billable'] ?? null) ? $price['billable'] : (isset($price['type']) ? $price['type'] === 'regular' : null),
        );
    }

    /**
     * @param  array<mixed>  $from
     * @return list<array<mixed>>
     */
    private static function rows(array $from, string $name): array
    {
        return array_values(array_filter(is_array($from[$name] ?? null) ? $from[$name] : [], is_array(...)));
    }

    /**
     * @param  array<mixed>  $from
     * @return array<mixed>
     */
    private static function row(array $from, string $name): array
    {
        return is_array($from[$name] ?? null) ? $from[$name] : [];
    }

    /** @param array<mixed> $from */
    private static function text(array $from, string $name): ?string
    {
        $value = $from[$name] ?? null;
        $value = is_string($value) || is_int($value) ? Words::clean((string) $value) : '';

        return $value === '' ? null : $value;
    }

    private static function words(mixed $value): ?string
    {
        $value = is_string($value) ? trim(Words::clean(mb_strcut($value, 0, 40_000, 'UTF-8'), true)) : '';

        return $value === '' ? null : Words::cut($value, self::LONGEST);
    }

    private static function number(mixed $value): ?string
    {
        return (is_string($value) || is_int($value)) && preg_match('/^\d{5,30}$/D', (string) $value) === 1 ? (string) $value : null;
    }

    private static function phone(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\+?(\d{7,15})$/D', $value, $part) === 1 ? "+$part[1]" : null;
    }

    private static function key(mixed $value): ?string
    {
        return is_string($value) && Str::isUuid($value) ? strtolower($value) : null;
    }

    private static function address(mixed $value): ?string
    {
        return is_string($value) && strlen($value) <= 2000 && str_starts_with($value, 'https://') ? $value : null;
    }

    private static function time(mixed $value, int $parts): ?Carbon
    {
        return (is_int($value) || is_string($value)) && preg_match('/^\d{9,14}$/D', (string) $value) === 1 ? Carbon::createFromTimestampMs(intdiv((int) $value * 1000, $parts)) : null;
    }
}
