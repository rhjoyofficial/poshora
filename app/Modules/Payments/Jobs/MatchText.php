<?php

namespace App\Modules\Payments\Jobs;

use App\Modules\Payments\Actions\DecideClaim;
use App\Modules\Payments\Models\PayClaim;
use App\Modules\Payments\Models\PayPhone;
use App\Modules\Payments\Models\PayText;
use App\Modules\Payments\PayRefused;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The word of a buyer and the message on the phone meet here, whichever came first.
 * Only what agrees in everything counts by itself. The rest waits for a person.
 */
final class MatchText implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 5;

    /** The clocks of two phones are never quite the same. */
    private const MINUTES_OFF = 5;

    public function __construct(public readonly int $shopId, public readonly string $how, public readonly string $trx)
    {
        $this->afterCommit();
    }

    public function handle(Tenant $tenant, DecideClaim $decide): void
    {
        $shop = Shop::query()->find($this->shopId);
        if ($shop === null || $shop->status === 'closed' || ! config('poshora.pay_phones.on')) {
            return;
        }
        $tenant->run($shop, function () use ($decide): void {
            $text = PayText::query()->where('how', $this->how)->where('trx', $this->trx)->whereIn('phone_id', PayPhone::working()->select('id'))->first();
            $claim = $text === null ? null : PayClaim::waiting()->where('how', $this->how)->where('trx', $this->trx)->with('order')->first();
            if ($text === null || $claim === null || ! self::agree($text, $claim)) {
                return;
            }
            try {
                $decide->yes($claim->id, $text->came, byItself: true);
            } catch (PayRefused) {
                // It is too much for nobody to look at, the money counts already, or something moved in the same moment. The claim still stands in the list of the shop.
            }
        });
    }

    private static function agree(PayText $text, PayClaim $claim): bool
    {
        return $claim->order !== null
            && $text->came === $claim->asked + $claim->charge
            // Both have to name the sender. Where one of them does not, a person looks.
            && $text->sender_end !== null && $claim->sender !== null && str_ends_with($claim->sender, $text->sender_end)
            // Money from before the order was for something else.
            && $text->sent_at->greaterThan($claim->order->created_at->subMinutes(self::MINUTES_OFF));
    }
}
