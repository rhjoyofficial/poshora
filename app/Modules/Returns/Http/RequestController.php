<?php

namespace App\Modules\Returns\Http;

use App\Http\Controllers\Controller;
use App\Modules\Returns\Actions\AnswerRequest;
use App\Modules\Returns\Models\ReturnPhoto;
use App\Modules\Returns\PrivatePhotos;
use App\Modules\Returns\ReturnRefused;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

final class RequestController extends Controller
{
    public function answer(Request $request, Shop $shop, int $order, int $ask, AnswerRequest $answer): RedirectResponse
    {
        $data = $request->validate(['yes' => ['required', 'boolean'], 'answer' => ['nullable', 'required_if_declined:yes', 'string', 'max:300']], ['answer.required_if_declined' => __('returns.why_no')]);

        try {
            $answer($order, $ask, (bool) $data['yes'], $data['answer'] ?? null);
        } catch (ReturnRefused $e) {
            throw ValidationException::withMessages(['answer' => __("returns.refused.$e->reason")]);
        }

        return back()->with('note', __('returns.answered'));
    }

    /** What a buyer sent is for those who read orders. What the shop took is also for those who pack. */
    public function photo(Request $request, Shop $shop, int $photo, PrivatePhotos $photos): Response
    {
        $found = ReturnPhoto::query()->findOrFail($photo);
        $member = $request->attributes->get('member');
        abort_unless($member instanceof Member && $member->may($found->request_id === null ? Permission::Packing : Permission::Orders), 404);

        return response($photos->bytes($found) ?? abort(404), 200, ['Content-Type' => 'image/webp', 'X-Content-Type-Options' => 'nosniff']);
    }
}
