<?php

namespace App\Modules\AdMaking\Actions;

use App\Modules\AdMaking\AdMaker;
use App\Modules\AdMaking\Models\MakerAccount;
use App\Modules\Ads\AdFailed;
use App\Support\Audit\AuditLog;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Takes the ad account of the seller. Its key is tried at once, so a wrong one is never kept. */
final class JoinMaker
{
    public function __construct(private readonly AdMaker $maker, private readonly AuditLog $audit) {}

    public function __invoke(string $code, #[\SensitiveParameter] string $key, ?string $rate): MakerAccount
    {
        // People copy it as "act_123".
        $code = (string) preg_replace('/^act_/', '', trim($code));
        $key = trim($key);
        $wrong = array_filter([
            'code' => preg_match('/^\d{5,30}$/D', $code) === 1 ? '' : __('ad_making.no_code'),
            'keys.token' => preg_match('/^[A-Za-z0-9_|-]{30,500}$/D', $key) === 1 ? '' : __('ads.wrong.key'),
        ]);
        $wrong === [] || throw ValidationException::withMessages($wrong);

        try {
            $told = $this->maker->look($code, $key);
        } catch (AdFailed $e) {
            throw ValidationException::withMessages(['keys.token' => __($e->why === 'away' ? 'ad_making.away' : 'ad_making.key_refused')]);
        }
        $told['open'] || throw ValidationException::withMessages(['code' => __('ad_making.closed')]);
        in_array($told['currency'], ['BDT', 'USD'], true) || throw ValidationException::withMessages(['code' => __('ad_making.money')]);
        $told['pages'] === [] && throw ValidationException::withMessages(['keys.token' => __('ad_making.no_page')]);
        $worth = null;
        if ($told['currency'] === 'USD') {
            $read = Money::read((string) $rate);
            $worth = $read !== null && $read >= 5000 && $read <= 50000 ? bcdiv((string) $read, '100', 2) : throw ValidationException::withMessages(['rate' => __('ad_making.rate')]);
        }

        return DB::transaction(function () use ($code, $key, $told, $worth): MakerAccount {
            $old = MakerAccount::query()->lockForUpdate()->first();
            $ids = array_column($told['pages'], 'id');
            // With one page there is nothing to choose.
            $page = $old !== null && in_array($old->page_id, $ids, true) ? $old->page_id : (count($ids) === 1 ? $ids[0] : null);
            $new = ['code' => $code, 'name' => $told['name'], 'currency' => $told['currency'], 'rate' => $worth, 'secret' => $key, 'key_end' => substr($key, -4), 'pages' => $told['pages'], 'page_id' => $page, 'state' => 'ok'];
            $old === null ? $old = MakerAccount::query()->create($new) : $old->update($new);
            $this->audit->write('ad_making.joined', $old, [], ['code' => $code, 'name' => $told['name']]);

            return $old;
        });
    }
}
