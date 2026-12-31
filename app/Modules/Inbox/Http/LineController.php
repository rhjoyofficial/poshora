<?php

namespace App\Modules\Inbox\Http;

use App\Http\Controllers\Controller;
use App\Modules\Inbox\Actions\KeepHeard;
use App\Modules\Inbox\Actions\SendReply;
use App\Modules\Inbox\Heard;
use App\Modules\Inbox\Models\InboxLine;
use App\Modules\Shops\Models\Shop;
use App\Support\Audit\AuditLog;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** The pages and numbers of the shop that write to the inbox. */
final class LineController extends Controller
{
    /** Enough for any shop, and an end for a machine. */
    private const MOST = 10;

    public function index(): Response
    {
        return Inertia::render('inbox/lines', [
            'practice' => InboxController::practice(), 'free' => SendReply::FREE,
            'lines' => InboxLine::query()->orderBy('id')->get()->map(fn (InboxLine $one) => [
                'id' => $one->id, 'place' => $one->place, 'name' => $one->name, 'state' => $one->state, 'heard_at' => $one->heard_at?->toIso8601String(),
                'paid_ok' => $one->paid_ok, 'sent' => $one->place === 'whatsapp' ? SendReply::sentThisMonth($one) : null,
            ])->all(),
        ]);
    }

    /** Only on the practice line. A real page comes through Facebook's own sign-in, once our app is approved there. */
    public function practice(Request $request, Shop $shop, AuditLog $audit): RedirectResponse
    {
        abort_unless(InboxController::practice(), 404);
        $data = $request->validate(['place' => ['required', Rule::in(['messenger', 'whatsapp'])], 'name' => ['required', 'string', 'max:120']]);
        if (InboxLine::query()->count() >= self::MOST) {
            throw ValidationException::withMessages(['name' => __('ui.inbox.lines.most', ['most' => self::MOST])]);
        }
        try {
            $line = DB::transaction(fn () => InboxLine::query()->create([...$data, 'outside_id' => (string) random_int(10 ** 14, 10 ** 15 - 1), 'secret' => 'practice']));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => __('ui.inbox.lines.taken')]);
        }
        $audit->write('inbox.line', $line, [], ['place' => $line->place, 'name' => $line->name]);

        return back()->with('note', __('ui.inbox.lines.on'));
    }

    /** Writes like a buyer, to try the inbox without one. */
    public function buyer(Request $request, Shop $shop, int $line, KeepHeard $keep): RedirectResponse
    {
        abort_unless(InboxController::practice(), 404);
        $found = InboxLine::query()->findOrFail($line);
        $data = $request->validate(['who' => ['required', 'integer', 'between:1,9'], 'body' => ['nullable', 'required_unless:photo,true', 'string', 'max:2000'], 'photo' => ['nullable', 'boolean']]);
        $isPhoto = (bool) ($data['photo'] ?? false);
        $isPhone = $found->place === 'whatsapp';
        $keep->message($found, new Heard(
            $found->place, $found->outside_id, ($isPhone ? 'BD.' : '')."10000$data[who]", $isPhone ? "+880171100000$data[who]" : null, $isPhone ? "Buyer $data[who]" : null,
            'practice-'.Str::uuid(), false, now(), $isPhoto ? 'photo' : 'text', $data['body'] ?? null, $isPhoto ? '12345' : null,
        ));
        $found->update(['heard_at' => now()]);

        return back();
    }

    /** Nobody is charged by surprise: from here on the owner has said yes. */
    public function paid(Request $request, Shop $shop, int $line, AuditLog $audit): RedirectResponse
    {
        $on = (bool) $request->validate(['on' => ['required', 'boolean']])['on'];
        $found = InboxLine::query()->where('place', 'whatsapp')->findOrFail($line);
        $audit->write('inbox.paid', $found, ['paid_ok' => $found->paid_ok], ['paid_ok' => $on]);
        $found->update(['paid_ok' => $on]);

        return back()->with('note', __('ui.inbox.lines.'.($on ? 'paid_on' : 'paid_off')));
    }

    public function drop(Shop $shop, int $line, AuditLog $audit): RedirectResponse
    {
        $found = InboxLine::query()->findOrFail($line);
        $audit->write('inbox.line_gone', $found, ['place' => $found->place, 'name' => $found->name], []);
        $found->delete();

        return back()->with('note', __('ui.inbox.lines.gone'));
    }
}
