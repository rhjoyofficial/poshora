<?php

namespace App\Modules\Inbox\Actions;

use App\Modules\Inbox\Changed;
use App\Modules\Inbox\Heard;
use App\Modules\Inbox\Jobs\FetchPicture;
use App\Modules\Inbox\Jobs\KnowChat;
use App\Modules\Inbox\Models\Chat;
use App\Modules\Inbox\Models\ChatMessage;
use App\Modules\Inbox\Models\InboxLine;
use App\Modules\Inbox\Pressed;
use App\Modules\Inbox\Told;
use App\Support\Words;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Writes down what came in. Meta sends the same thing again whenever it is not sure, so twice must be the same as once. */
final class KeepHeard
{
    /** From which states each one can follow. News that comes late never turns the clock back. */
    private const AFTER = [
        'sent' => ['sending', 'unsure'], 'delivered' => ['sending', 'unsure', 'sent'],
        'read' => ['sending', 'unsure', 'sent', 'delivered'], 'failed' => ['sending', 'unsure', 'sent'],
    ];

    public function message(InboxLine $line, Heard $heard): void
    {
        DB::transaction(function () use ($line, $heard): void {
            // Our own answer comes back as an echo. It may be faster than the answer to our call.
            if ($heard->key !== null && $this->own($heard->key, [$heard->id])->update(['outside_id' => $heard->id]) > 0) {
                $this->own($heard->key)->whereIn('state', self::AFTER['sent'])->update(['state' => 'sent', 'fault' => null]);

                return;
            }
            if (ChatMessage::query()->where('outside_id', $heard->id)->exists()) {
                return;
            }
            $chat = $this->isGone($line, $heard) ? null : $this->chat($line, $heard);
            if ($chat === null) {
                return;
            }
            $isNew = ChatMessage::query()->insertOrIgnore([
                'shop_id' => $line->shop_id, 'chat_id' => $chat->id, 'outside_id' => $heard->id, 'from_us' => $heard->fromUs, 'kind' => $heard->kind,
                'body' => $heard->body, 'photo_from' => $heard->photoFrom, 'state' => $heard->fromUs ? 'sent' : 'here', 'created_at' => $heard->at,
            ]) === 1;
            if (! $isNew) {
                return;
            }
            if ($heard->photoFrom !== null) {
                $id = (int) ChatMessage::query()->where('outside_id', $heard->id)->value('id');
                FetchPicture::dispatch($line->shop_id, $id)->afterCommit();
            }
            $isOther = $heard->ad !== null && $this->fromAd($chat, $heard->ad, $heard->at);
            if ($isOther || ($chat->wasRecentlyCreated && $chat->name === null)) {
                KnowChat::dispatch($line->shop_id, $chat->id)->afterCommit();
            }
        });
    }

    public function changed(InboxLine $line, Changed $changed): void
    {
        DB::select('select change_chat_message(?, ?, ?, ?, ?, ?)', [$line->id, $changed->person, $changed->phone, $changed->id, $changed->body, $changed->at->toIso8601ZuluString('microsecond')]);
    }

    public function pressed(InboxLine $line, Pressed $pressed): void
    {
        $chat = Chat::query()->where('line_id', $line->id)->where('person', $pressed->person)->first();
        if ($chat !== null && $this->fromAd($chat, $pressed->ad, $pressed->at)) {
            KnowChat::dispatch($line->shop_id, $chat->id)->afterCommit();
        }
    }

    /** Notes the ad, and says whether it is another one than before. Until its campaign is known, the old one must not get the orders. */
    private function fromAd(Chat $chat, string $ad, Carbon $at): bool
    {
        if ($chat->ad_at !== null && $at->lt($chat->ad_at)) {
            // An older post that comes late.
            return false;
        }
        $isOther = $ad !== $chat->ad_id;
        $chat->update(['ad_id' => $ad, 'ad_at' => $at, ...($isOther ? ['campaign_id' => null] : [])]);

        return $isOther;
    }

    /** The shop deleted this talk, and this is still a part of it: a post that comes a second time, or our own answer coming back. */
    private function isGone(InboxLine $line, Heard $heard): bool
    {
        $signs = array_map(fn (string $sign) => hash('sha256', $sign), array_values(array_filter([$heard->person, $heard->phone])));

        return DB::table('gone_chats')->where('line_id', $line->id)->whereIn('person_sign', $signs)
            ->when($heard->key === null, fn (Query $query) => $query->where('gone_at', '>=', $heard->at))->exists();
    }

    public function told(InboxLine $line, Told $told): void
    {
        $mine = fn (): Builder => ChatMessage::query()->where('from_us', true)->whereIn('chat_id', Chat::query()->select('id')->where('line_id', $line->id)
            ->when($told->person !== null, fn (Builder $chats) => $chats->where('person', $told->person)));

        foreach (array_filter([
            $told->ids === [] ? null : $mine()->where(fn (Builder $either) => $either->whereIn('outside_id', $told->ids)
                ->when($told->key !== null, fn (Builder $q) => $q->orWhere(fn (Builder $own) => $own->where('once_key', $told->key)->whereNull('outside_id')))),
            $told->upTo === null ? null : $mine()->where('created_at', '<=', $told->upTo)->whereIn('state', ['sent', 'delivered'])->where('created_at', '>', $told->upTo->copy()->subDays(30)),
        ]) as $found) {
            // Once they said that it cost money, a late "no" from before that changes nothing.
            $told->charged === null ?: (clone $found)->when(! $told->charged, fn (Builder $q) => $q->whereNull('charged'))->update(['charged' => $told->charged]);
            $found->whereIn('state', self::AFTER[$told->state])->update(['state' => $told->state, 'fault' => $told->fault]);
        }
    }

    /**
     * @param  list<string>  $or  or the one that has this number already
     * @return Builder<ChatMessage>
     */
    private function own(string $key, array $or = []): Builder
    {
        return ChatMessage::query()->where('once_key', $key)->where('from_us', true)
            ->when($or !== [], fn (Builder $query) => $query->where(fn (Builder $either) => $either->whereNull('outside_id')->orWhereIn('outside_id', $or)));
    }

    private function chat(InboxLine $line, Heard $heard): ?Chat
    {
        $name = $heard->name === null ? null : Words::cut($heard->name, 120);
        $all = Chat::query()->where('line_id', $line->id);
        $chat = $heard->person === null ? null : (clone $all)->where('person', $heard->person)->first();
        if ($chat === null && $heard->phone !== null) {
            // Known by the phone number until now. A number that went to somebody else has another sign.
            $chat = (clone $all)->where('phone', $heard->phone)->when($heard->person !== null, fn (Builder $q) => $q->whereColumn('person', 'phone'))->orderByDesc('last_at')->first();
        }
        $person = $heard->person ?? $heard->phone;
        if ($person === null) {
            return null;
        }
        if ($heard->person !== null && $heard->phone !== null) {
            // The number is with this person now. Whoever had it before is not called or shown the orders of it any more.
            (clone $all)->where('phone', $heard->phone)->where('person', '<>', $heard->person)->whereColumn('person', '<>', 'phone')->update(['phone' => null]);
        }
        if ($chat === null) {
            return Chat::query()->createOrFirst(['line_id' => $line->id, 'person' => $person], ['name' => $name, 'phone' => $heard->phone]);
        }
        $chat->fill(array_filter(['person' => $heard->person, 'phone' => $heard->phone, 'name' => $name], fn ($value) => $value !== null));
        $chat->isDirty() && $chat->save();

        return $chat;
    }
}
