<?php

namespace App\Modules\Inbox\Http;

use App\Http\Controllers\Controller;
use App\Modules\Inbox\Actions\KeepHeard;
use App\Modules\Inbox\Changed;
use App\Modules\Inbox\Heard;
use App\Modules\Inbox\MetaPost;
use App\Modules\Inbox\Models\InboxLine;
use App\Modules\Inbox\Pressed;
use App\Modules\Inbox\Told;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Where Meta posts every message of every shop. Nothing is read before the signature is right. */
final class MetaDoorController extends Controller
{
    private const MOST_BYTES = 4_194_304;

    /** Meta asks once whether this address is really ours. */
    public function greet(Request $request): Response
    {
        $word = (string) config('poshora.inbox.word');
        // PHP writes the dots of "hub.mode" as lines.
        [$mode, $said, $back] = array_map(fn (string $name): string => is_string($request->query($name)) ? $request->query($name) : '', ['hub_mode', 'hub_verify_token', 'hub_challenge']);
        abort_unless($word !== '' && $mode === 'subscribe' && hash_equals($word, $said) && preg_match('/^[A-Za-z0-9_-]{1,200}$/D', $back) === 1, 403);

        return response($back, 200, ['Content-Type' => 'text/plain']);
    }

    public function hear(Request $request, Tenant $tenant, KeepHeard $keep): Response
    {
        $secret = (string) config('poshora.inbox.secret');
        abort_if($secret === '', 404);
        $text = (string) $request->getContent();
        abort_if(strlen($text) > self::MOST_BYTES, 413);
        abort_unless(hash_equals('sha256='.hash_hmac('sha256', $text, $secret), (string) $request->header('X-Hub-Signature-256')), 401);
        $post = json_decode($text, true, 32);
        abort_unless(is_array($post), 400);

        $again = false;
        foreach (MetaPost::read($post) as $one) {
            try {
                $door = DB::selectOne('select * from inbox_door(?, ?)', [$one->place, $one->line]);
                $shop = $door === null ? null : Shop::query()->find((int) $door->shop_id);
                // A page that was taken off, or a shop that has closed. Meta may still talk about it for a while.
                $shop === null || $shop->status === 'closed' ?: $tenant->run($shop, fn () => $this->keep($keep, InboxLine::query()->find((int) $door->id), $one));
            } catch (Throwable $e) {
                // One bad message does not hold up the others. No text of the error: it can hold what a buyer wrote.
                Log::error('A message was not kept', ['fault' => $e::class, 'at' => basename($e->getFile()).':'.$e->getLine()]);
                $again = true;
            }
        }

        // Meta then sends all of it again, and what was kept already is not kept twice.
        return response($again ? 'again' : 'ok', $again ? 500 : 200, ['Content-Type' => 'text/plain']);
    }

    private function keep(KeepHeard $keep, ?InboxLine $line, Heard|Told|Changed|Pressed $one): void
    {
        if ($line === null) {
            return;
        }
        if ($line->heard_at === null || $line->heard_at->diffInSeconds(now()) > 60) {
            InboxLine::query()->whereKey($line->id)->toBase()->update(['heard_at' => now()]);
        }
        match (true) {
            $one instanceof Heard => $keep->message($line, $one),
            $one instanceof Changed => $keep->changed($line, $one),
            $one instanceof Pressed => $keep->pressed($line, $one),
            default => $keep->told($line, $one),
        };
    }
}
