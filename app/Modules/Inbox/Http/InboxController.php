<?php

namespace App\Modules\Inbox\Http;

use App\Http\Controllers\Controller;
use App\Modules\Inbox\Actions\SendReply;
use App\Modules\Inbox\Models\Chat;
use App\Modules\Inbox\Models\ChatMessage;
use App\Modules\Inbox\Models\InboxLine;
use App\Modules\Inbox\ReplyRefused;
use App\Modules\Orders\Models\Order;
use App\Modules\Returns\PrivatePhotos;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Audit\AuditLog;
use App\Support\Phone;
use App\Support\Typed;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as Answer;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Messenger and WhatsApp in one list, for the people who answer buyers. */
final class InboxController extends Controller
{
    private const PER_PAGE = 30;

    private const TALK = 50;

    public function index(Request $request, Shop $shop, ?int $chat = null): Response
    {
        $open = $chat === null ? null : Chat::query()->with('line')->findOrFail($chat);
        $talk = $open === null ? null : $this->talk($request, $shop, $open);
        $q = Typed::text($request, 'q');
        $tab = Typed::text($request, 'tab') === 'waits' ? 'waits' : 'all';

        return Inertia::render('inbox/index', [
            'tab' => $tab, 'q' => $q, 'connected' => InboxLine::query()->exists(), 'maySet' => self::may($request, Permission::Settings), 'practice' => self::practice(),
            // Read after the talk, so a chat that was just opened is no longer marked as new.
            ...$this->chats($request, $q, $tab),
            'chat' => $open === null ? null : $this->about($request, $open), 'talk' => $talk,
        ]);
    }

    public function reply(Request $request, Shop $shop, int $chat, SendReply $send): RedirectResponse
    {
        $data = $request->validate(['key' => ['required', 'uuid'], 'body' => ['required', 'string', 'max:'.SendReply::LONGEST]], [], ['body' => __('ui.inbox.answer')]);
        $member = $request->attributes->get('member');
        try {
            $send($chat, $data['body'], strtolower($data['key']), $member instanceof Member ? $member->name : null);
        } catch (ReplyRefused $e) {
            throw ValidationException::withMessages(['body' => __("ui.inbox.no.$e->why")]);
        }

        return redirect()->route('inbox.chat', [$shop, $chat, ...$request->only(['tab', 'q'])]);
    }

    public function photo(Shop $shop, int $message, PrivatePhotos $photos): Answer
    {
        $name = ChatMessage::query()->findOrFail($message)->photo ?? abort(404);

        return response($photos->read($name) ?? abort(404), 200, ['Content-Type' => 'image/webp', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=3600']);
    }

    /** A buyer may ask that their messages go. Orders made from them stay. */
    public function clear(Shop $shop, int $chat, AuditLog $audit): RedirectResponse
    {
        $found = Chat::query()->findOrFail($chat);
        // Neither name nor number: the note must not keep what was asked to go.
        $audit->write('inbox.chat_cleared', $found, [], []);
        $found->delete();

        return redirect()->route('inbox', $shop)->with('note', __('ui.inbox.cleared'));
    }

    public static function practice(): bool
    {
        return config('poshora.inbox.driver') === 'practice' && ! app()->isProduction();
    }

    private static function may(Request $request, Permission $what): bool
    {
        $member = $request->attributes->get('member');

        return $member instanceof Member && $member->may($what);
    }

    /** @return array{chats: list<array<string, mixed>>, before: string|null, after: string|null} */
    private function chats(Request $request, string $q, string $tab): array
    {
        $like = '%'.addcslashes($q, '%_\\').'%';
        $digits = ltrim((string) preg_replace('/\D/', '', strtr($q, array_combine(preg_split('//u', '০১২৩৪৫৬৭৮৯', -1, PREG_SPLIT_NO_EMPTY) ?: [], range('0', '9')))), '0');
        $page = Chat::query()->with('line')
            ->when($tab === 'waits', fn (Builder $query) => $query->where('unread', '>', 0))
            ->when($q !== '', fn (Builder $query) => $query->where(fn (Builder $either) => $either->where('name', 'ilike', $like)
                ->when(strlen($digits) >= 4, fn (Builder $q) => $q->orWhere('phone', 'like', "%$digits%"))))
            ->orderByDesc('last_at')->orderByDesc('id')->simplePaginate(self::PER_PAGE)->withQueryString();

        return [
            'chats' => array_values(array_map(fn (Chat $one) => [
                'id' => $one->id, 'name' => $one->name ?? Phone::local($one->phone), 'place' => $one->line->place, 'unread' => $one->unread, 'at' => $one->last_at->toIso8601String(),
                'text' => $one->last_text, 'kind' => $one->last_kind, 'from_us' => $one->last_from_us,
            ], $page->items())),
            'before' => $page->previousPageUrl(), 'after' => $page->nextPageUrl(),
        ];
    }

    /** @return array{messages: list<array<string, mixed>>, older: int|null, newest: bool} */
    private function talk(Request $request, Shop $shop, Chat $chat): array
    {
        $before = Typed::text($request, 'before');
        $from = preg_match('/^[0-9]{1,18}$/D', $before) === 1 ? ChatMessage::query()->where('chat_id', $chat->id)->find((int) $before) : null;
        $found = ChatMessage::query()->where('chat_id', $chat->id)
            ->when($from !== null, fn (Builder $query) => $query->whereRaw('(created_at, id) < (?, ?)', [$from?->getRawOriginal('created_at'), $from?->id]))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::TALK + 1)->get();
        $shown = $found->take(self::TALK)->reverse()->values();

        $first = $shown->first();
        if ($from === null && $chat->unread > 0 && $first !== null) {
            // Only what was read above: a message that comes at this moment is still new.
            Chat::query()->whereKey($chat->id)->where('unread', $chat->unread)
                ->whereNotExists(ChatMessage::query()->where('chat_id', $chat->id)->where('id', '>', $shown->max('id'))->where('created_at', '>=', $first->getRawOriginal('created_at'))->toBase())
                ->update(['unread' => 0]);
        }

        return [
            'messages' => array_values($shown->map(fn (ChatMessage $one) => [
                'id' => $one->id, 'from_us' => $one->from_us, 'by' => $one->by_name, 'here' => $one->once_key !== null, 'kind' => $one->kind, 'body' => $one->body, 'edited' => $one->edited_at !== null,
                'photo' => $one->photo === null ? null : route('inbox.photo', [$shop, $one->id], false), 'coming' => $one->photo_from !== null,
                // A worker that died in the middle leaves it like this for good.
                'state' => $one->state === 'sending' && $one->created_at->diffInMinutes(now()) > 5 ? 'unsure' : $one->state,
                'fault' => $one->fault, 'charged' => $one->charged === true, 'at' => $one->created_at->toIso8601String(),
            ])->all()),
            'older' => $found->count() > self::TALK ? $shown->first()?->id : null, 'newest' => $from === null,
        ];
    }

    /** @return array<string, mixed> */
    private function about(Request $request, Chat $chat): array
    {
        $line = $chat->line;
        $sent = $line->place === 'whatsapp' ? SendReply::sentThisMonth($line) : 0;
        $orders = self::may($request, Permission::Orders);

        return [
            'id' => $chat->id, 'name' => $chat->name ?? Phone::local($chat->phone), 'phone' => Phone::local($chat->phone), 'place' => $line->place, 'line' => $line->name,
            'open_until' => $chat->openUntil()?->toIso8601String(), 'line_ok' => $line->state === 'ok',
            'sent' => $sent >= SendReply::TELL_FROM ? min($sent, SendReply::FREE) : null, 'free' => SendReply::FREE, 'over' => max(0, $sent - SendReply::FREE), 'stopped' => $sent >= SendReply::FREE && ! $line->paid_ok,
            'orders' => ! $orders ? null : Order::query()->where(fn (Builder $either) => $either->where('chat_id', $chat->id)->when($chat->phone !== null, fn (Builder $q) => $q->orWhere('phone', $chat->phone)))
                ->orderByDesc('id')->limit(5)->get()->map(fn (Order $order) => ['id' => $order->id, 'number' => $order->number, 'state' => $order->state->value, 'total' => $order->total])->all(),
        ];
    }
}
