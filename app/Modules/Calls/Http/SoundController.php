<?php

namespace App\Modules\Calls\Http;

use App\Http\Controllers\Controller;
use App\Modules\Calls\Models\Call;
use App\Modules\Calls\Models\CallLine;
use App\Modules\Calls\Models\CallSound;
use App\Modules\Calls\SoundStore;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Audit\AuditLog;
use App\Support\Counter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Recorded calls: switched on by the owner, heard by the owner and managers, and every hearing is written down. */
final class SoundController extends Controller
{
    /** A player asks for one file in many pieces. That is one hearing. */
    private const ONE_HEARING = 600;

    public static function mayHear(?Member $member): bool
    {
        return in_array($member?->role, [Role::Owner, Role::Manager], true);
    }

    public function hear(Request $request, Shop $shop, int $call, AuditLog $audit): BinaryFileResponse
    {
        $member = $request->attributes->get('member');
        abort_unless($member instanceof Member && self::mayHear($member), 403);
        $sound = CallSound::query()->where('call_id', $call)->whereNotNull('name')->whereNull('next_ask_at')->firstOrFail();
        $disk = Storage::disk(SoundStore::DISK);
        abort_unless($disk->exists((string) $sound->name), 404);
        Counter::hit("hears $member->id $sound->id", self::ONE_HEARING) > 1 || $audit->write('calls.heard', Call::query()->findOrFail($call));

        // Not response()->file(): that one says that anybody on the way may keep a copy.
        return new BinaryFileResponse($disk->path((string) $sound->name), 200, [
            'Content-Type' => SoundStore::KINDS[pathinfo((string) $sound->name, PATHINFO_EXTENSION)] ?? 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store', 'Content-Disposition' => 'inline',
        ], false);
    }

    public function drop(Request $request, Shop $shop, int $call, AuditLog $audit): RedirectResponse
    {
        $this->ownerOnly($request);
        DB::transaction(function () use ($call, $audit): void {
            $sound = CallSound::query()->where('call_id', $call)->lockForUpdate()->firstOrFail();
            $sound->delete();
            $audit->write('calls.sound_gone', Call::query()->findOrFail($call));
        });

        return back()->with('note', __('calls.sound_gone'));
    }

    /** From the next call on. */
    public function switch(Request $request, Shop $shop, AuditLog $audit): RedirectResponse
    {
        $this->ownerOnly($request);
        $on = (bool) $request->validate(['on' => ['required', 'boolean']])['on'];
        DB::transaction(function () use ($on, $audit): void {
            $line = CallLine::query()->lockForUpdate()->firstOrFail();
            $before = $line->record;
            $line->update(['record' => $on]);
            $before === $on || $audit->write('calls.record', $line, ['record' => $before], ['record' => $on]);
        });

        return back()->with('note', __('seller.saved'));
    }

    private function ownerOnly(Request $request): void
    {
        $member = $request->attributes->get('member');
        abort_unless($member instanceof Member && $member->role === Role::Owner, 403);
    }
}
