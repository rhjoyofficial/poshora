<?php

namespace App\Modules\Calls\Http;

use App\Http\Controllers\Controller;
use App\Modules\Calls\Actions\HearCall;
use App\Modules\Calls\Contracts\PhoneCompany;
use App\Modules\Shops\Models\Shop;
use App\Support\Phone;
use App\Support\Tenancy\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Where the telephone company asks whom to ring, and tells how a call went. */
final class CallDoorController extends Controller
{
    private const MOST_BYTES = 16384;

    public function __invoke(Request $request, PhoneCompany $company, HearCall $hear, Tenant $tenant): JsonResponse
    {
        abort_if(strlen((string) $request->getContent()) > self::MOST_BYTES, 413);
        $told = $company->hear($request);
        abort_if($told === null, 401);
        abort_unless(Str::isUuid($told->key), 400);

        $id = $told->way === 'out' ? DB::scalar('select shop_of_call(?)', [$told->key]) : DB::scalar('select shop_of_line(?)', [self::line($told->line)]);
        $shop = is_numeric($id) ? Shop::query()->whereKey((int) $id)->first() : null;
        if ($shop === null) {
            // A number that we gave to nobody, or a call that we never made. They need not tell it again.
            return $told->state === 'asks' ? $company->answer([], 0, false) : response()->json(['status' => 'ok']);
        }
        if ($told->way === 'in' && $told->state === 'asks') {
            $ring = $tenant->run($shop, fn () => $hear->ask($told, $shop->status === 'closed'));

            return $company->answer($ring['phones'], $ring['minutes'], $ring['record']);
        }
        $tenant->run($shop, fn () => $hear->tell($told));

        return response()->json(['status' => 'ok']);
    }

    /** A number of an office, never of a person. 09617123456, 8809617123456 and +8809617123456 are the same. */
    public static function line(?string $typed): ?string
    {
        return preg_match('/^(?:\+?88)?0([2-9][0-9]{7,9})$/D', (string) preg_replace('/[\s\-().]/', '', Phone::latinDigits($typed ?? '')), $found) === 1 ? '+880'.$found[1] : null;
    }
}
