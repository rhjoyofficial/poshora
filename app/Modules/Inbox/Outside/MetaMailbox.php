<?php

namespace App\Modules\Inbox\Outside;

use App\Modules\Inbox\Contracts\Mailbox;
use App\Modules\Inbox\InboxFailed;
use App\Modules\Inbox\MetaPost;
use App\Modules\Inbox\Models\Chat;
use App\Modules\Inbox\Models\InboxLine;
use App\Support\Outgoing;
use App\Support\SiteFailed;
use App\Support\StrangerSite;
use App\Support\Words;
use Closure;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Messenger: https://developers.facebook.com/documentation/business-messaging/messenger-platform/send-messages
 * WhatsApp: https://developers.facebook.com/documentation/business-messaging/whatsapp/messages/send-messages
 */
final class MetaMailbox implements Mailbox
{
    private const MOST_PICTURE = 8_388_608;

    /** The only place WhatsApp keeps pictures at. The key goes nowhere else. */
    private const PICTURE_HOST = 'lookaside.fbsbx.com';

    private const TOO_LATE = [2018278, 2534022, 2018065];

    /** This one buyer takes nothing from the page, most often because they blocked it. The page itself is fine. */
    private const GONE = [1545041, 2018108];

    private const BUSY = [4, 17, 32, 613, 80006, 80007, 130429, 131056];

    public function __construct(private readonly StrangerSite $site) {}

    public function send(InboxLine $line, Chat $chat, string $text, string $key): string
    {
        $body = $line->place === 'messenger'
            ? ['recipient' => ['id' => $chat->person], 'messaging_type' => 'RESPONSE', 'message' => ['text' => $text, 'metadata' => $key]]
            : ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'type' => 'text', 'text' => ['body' => $text, 'preview_url' => true], 'biz_opaque_callback_data' => $key,
                // Their own sign first: a phone number can belong to somebody else by now. The number only when it is all we have.
                ...(str_starts_with($chat->person, '+') ? ['to' => ltrim($chat->person, '+')] : ['recipient' => $chat->person])];

        $answer = $this->answer(fn () => $this->to($line)->post("/$line->outside_id/messages", $body), true);
        $id = $line->place === 'messenger' ? $answer['message_id'] ?? null : $answer['messages'][0]['id'] ?? null;
        if (! is_string($id) || $id === '' || strlen($id) > 300) {
            throw new InboxFailed('unsure');
        }

        return $id;
    }

    public function picture(InboxLine $line, string $from): string
    {
        if ($line->place === 'messenger') {
            try {
                $page = $this->site->get($from, self::MOST_PICTURE, false);
            } catch (SiteFailed) {
                throw new InboxFailed('away');
            }

            return $page->isGood() ? $page->body : throw new InboxFailed($page->status === 429 || $page->status >= 500 ? 'away' : 'refused');
        }

        $url = $this->answer(fn () => $this->to($line)->get("/$from", ['phone_number_id' => $line->outside_id]))['url'] ?? null;
        if (! is_string($url) || strlen($url) > 2000 || preg_match('#^https://'.preg_quote(self::PICTURE_HOST, '#').'/[\x21-\x7E]*$#D', $url) !== 1) {
            throw new InboxFailed('refused');
        }
        try {
            $file = Http::withToken($line->secret)->connectTimeout(5)->timeout(30)
                ->withOptions(['allow_redirects' => false, 'progress' => fn (int $whole, int $come): int => max($whole, $come) > self::MOST_PICTURE ? 1 : 0])->get($url);
        } catch (HttpClientException) {
            throw new InboxFailed('away');
        }

        return $file->successful() ? $file->body() : throw new InboxFailed('away');
    }

    public function nameOf(InboxLine $line, string $person): ?string
    {
        if ($line->place !== 'messenger') {
            return null;
        }
        $answer = $this->answer(fn () => $this->to($line)->get("/$person", ['fields' => 'first_name,last_name']));
        $name = trim(implode(' ', array_filter([$answer['first_name'] ?? null, $answer['last_name'] ?? null], is_string(...))));

        return $name === '' ? null : Words::cut(Words::clean($name), 120);
    }

    private function to(InboxLine $line): PendingRequest
    {
        return Outgoing::to((string) config('poshora.inbox.address'), ['Authorization' => "Bearer $line->secret"]);
    }

    /**
     * @param  Closure(): Response  $call
     * @return array<mixed>
     */
    private function answer(Closure $call, bool $takes = false): array
    {
        try {
            $answer = $call();
        } catch (HttpClientException $e) {
            // Only when no line was ever open do we know that nothing went.
            throw new InboxFailed($takes && ! $e->getPrevious() instanceof ConnectException ? 'unsure' : 'away');
        }
        $body = $answer->json();
        if ($answer->successful() && is_array($body)) {
            return $body;
        }
        $error = is_array($body) && is_array($body['error'] ?? null) ? $body['error'] : [];
        $code = is_int($error['code'] ?? null) ? $error['code'] : 0;
        $sub = $error['error_subcode'] ?? null;

        throw new InboxFailed(match (true) {
            in_array($sub, self::TOO_LATE, true), in_array($code, MetaPost::TOO_LATE, true) => 'closed',
            $code === 551, in_array($sub, self::GONE, true) => 'gone',
            in_array($code, MetaPost::NO_MONEY, true) => 'money',
            in_array($code, self::BUSY, true), $answer->status() === 429 => 'away',
            // Only a bad key stops the whole line. The codes from 200 on mostly speak of one buyer or of our own app.
            $code === 190, $answer->status() === 401 => 'keys',
            $answer->clientError() => 'refused',
            default => $takes ? 'unsure' : 'away',
        });
    }
}
