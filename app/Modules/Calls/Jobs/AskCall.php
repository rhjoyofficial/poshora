<?php

namespace App\Modules\Calls\Jobs;

use App\Modules\Calls\Actions\HearCall;
use App\Modules\Calls\CallFailed;
use App\Modules\Calls\Contracts\PhoneCompany;
use App\Modules\Calls\Models\Call;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** The end of a call was not told in time, so we ask for it. */
final class AskCall implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    /** After that nobody will tell us any more, and the shop gets back what was held. */
    private const MINUTES = 60;

    public function __construct(public readonly int $shopId, public readonly int $callId) {}

    public function handle(Tenant $tenant, PhoneCompany $company, HearCall $hear): void
    {
        $shop = Shop::query()->find($this->shopId);
        if ($shop === null) {
            return;
        }
        $tenant->run($shop, function () use ($company, $hear): void {
            $call = Call::query()->whereKey($this->callId)->whereNull('ended_at')->first();
            if ($call === null) {
                return;
            }
            try {
                $told = $company->look($call->key);
                DB::transaction(fn () => $told === null ? $call->become($call->way === 'in' ? 'missed' : 'failed') : $hear->tell($told));
            } catch (CallFailed $e) {
                Log::warning('The telephone company does not say how a call ended', ['call' => $call->id]);
            } catch (Throwable $e) {
                // Whatever is wrong, the money must not stay away for ever.
                report($e);
            }
            $call->refresh();
            if ($call->ended_at === null && $call->created_at->lt(now()->subMinutes(self::MINUTES)) && $call->become('unsure')) {
                Log::error('The end of a call was never told', ['call' => $call->id]);
            }
        });
    }
}
