<?php

namespace App\Modules\Shopfront\Http;

use App\Http\Controllers\Controller;
use App\Modules\Catalogue\PhotoStore;
use App\Modules\Design\Adds;
use App\Modules\Design\DesignRefused;
use App\Modules\Design\Offers;
use App\Modules\Design\Wishes;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Wishes about the shop in the seller's own words, and the yes to a price. */
final class ChatController extends Controller
{
    public function say(Request $request, Shop $shop, Wishes $wishes, PhotoStore $store): RedirectResponse
    {
        $typed = $request->validate([
            'seen' => ['required', 'integer', 'min:0'], 'said' => ['nullable', 'string', 'max:4000'], 'file' => ['nullable', 'file', 'max:8192'],
        ], attributes: ['file' => __('ui.photo')]);
        $file = $typed['file'] ?? null;
        $photo = null;
        if ($file instanceof UploadedFile) {
            $photo = $store->put($file) ?? throw ValidationException::withMessages(['file' => __('products.photo_wrong')]);
        }

        try {
            $wishes->make($this->member($request), (string) ($typed['said'] ?? ''), $photo, (int) $typed['seen']);
        } catch (Throwable $e) {
            $photo === null || $store->drop($photo['path']);

            throw $e instanceof DesignRefused ? ValidationException::withMessages(['said' => __("design.refused.$e->reason")]) : $e;
        }

        return back();
    }

    /** The writer may still be thinking. What it says after this is thrown away. */
    public function stop(Shop $shop, int $turn, Wishes $wishes): RedirectResponse
    {
        $wishes->fail($turn, 'stopped') || throw ValidationException::withMessages(['said' => __('design.refused.too_late')]);

        return back();
    }

    public function offers(Request $request, Shop $shop, int $turn, string $answer, Offers $offers): RedirectResponse
    {
        abort_unless($this->member($request)->may(Permission::Products), 403);

        try {
            $answer === 'yes' ? $offers->accept($turn) : $offers->leave($turn);
        } catch (DesignRefused $e) {
            throw ValidationException::withMessages(['offers' => __("design.refused.$e->reason")]);
        }

        return back()->with('note', __($answer === 'yes' ? 'design.offers_done' : 'design.offers_left'));
    }

    public function adds(Request $request, Shop $shop, int $turn, string $answer, Adds $adds): RedirectResponse
    {
        $member = $this->member($request);
        abort_unless($member->may(Permission::Products), 403);

        try {
            $answer === 'yes' ? $adds->accept($turn, $member) : $adds->leave($turn);
        } catch (DesignRefused $e) {
            throw ValidationException::withMessages(['adds' => __("design.refused.$e->reason")]);
        }

        return back()->with('note', __($answer === 'yes' ? 'design.adds_done' : 'design.adds_left'));
    }

    private function member(Request $request): Member
    {
        $member = $request->attributes->get('member');

        return $member instanceof Member ? $member : abort(403);
    }
}
