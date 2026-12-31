<?php

namespace App\Modules\Inbox\Actions;

use App\Modules\Inbox\Heard;
use App\Modules\Inbox\Jobs\FetchPicture;
use App\Modules\Inbox\Jobs\KnowChat;
use App\Modules\Inbox\Models\Chat;
use App\Modules\Inbox\Models\ChatMessage;
use App\Modules\Inbox\Models\InboxLine;
use App\Modules\Inbox\Told;
use App\Support\Words;
use Illuminate\Database\Eloquent\Builder;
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
            $chat = $this->chat($line, $heard);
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
            $ad = $heard->ad !== null && $heard->ad !== $chat->ad_id ? $heard->ad : null;
            $ad === null ?: $chat->update(['ad_id' => $ad]);
            if ($ad !== null || ($chat->wasRecentlyCreated && $chat->name === null)) {
                KnowChat::dispatch($line->shop_id, $chat->id)->afterCommit();
            }
        });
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
            $told->charged === null ?: (clone $found)->update(['charged' => $told->charged]);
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
