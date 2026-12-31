<?php

namespace App\Modules\Payments\Outside;

use App\Modules\Payments\Contracts\PayDoor;
use App\Modules\Payments\PayFailed;
use App\Modules\Payments\PayKeys;
use App\Modules\Payments\Told;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Local work only: no money, calls nobody. A page of our own stands in for the page of
 * bKash, and what is pressed there decides what happens, so every road can be walked by hand.
 *
 * paid, broke (no balance), late (paid, but the answer gets lost), lost (no answer and not paid).
 */
final class PracticePay implements PayDoor
{
    public const ENDS = ['paid', 'broke', 'late', 'lost'];

    public function check(PayKeys $keys): void
    {
        if ($keys->password === 'wrong') {
            throw new PayFailed('keys');
        }
    }

    public function begin(PayKeys $keys, string $invoice, int $amount, string $back): array
    {
        $id = 'PR'.Str::random(20);
        self::put($id, ['invoice' => $invoice, 'amount' => $amount, 'back' => $back, 'end' => null, 'given' => []]);

        return ['id' => $id, 'link' => '/practice-pay/'.$id];
    }

    public function finish(PayKeys $keys, string $paymentId): Told
    {
        return match (self::kept($paymentId)['end'] ?? null) {
            'paid' => $this->said($paymentId),
            'broke' => throw new PayFailed('refused', '2023'),
            null => throw new PayFailed('refused', '2060'),
            default => throw new PayFailed('unsure'),
        };
    }

    public function ask(PayKeys $keys, string $paymentId): ?Told
    {
        $kept = self::kept($paymentId);

        return match (true) {
            $kept === null => null,
            in_array($kept['end'], ['paid', 'late'], true) => $this->said($paymentId, fee: true),
            default => new Told(false),
        };
    }

    public function giveBack(PayKeys $keys, string $paymentId, string $trx, int $amount, string $about): string
    {
        $kept = self::kept($paymentId) ?? throw new PayFailed('refused', '2002');
        $number = 'BK'.strtoupper(Str::random(8));
        $kept['given'][$number] = $amount;
        self::put($paymentId, $kept);

        return $number;
    }

    public function gaveBack(PayKeys $keys, string $paymentId, string $trx): array
    {
        return array_map(fn (int $amount) => [$amount, true], self::kept($paymentId)['given'] ?? []);
    }

    /** @return array{invoice: string, amount: int, back: string, end: string|null, given: array<string, int>}|null */
    public static function kept(string $paymentId): ?array
    {
        /** @var array{invoice: string, amount: int, back: string, end: string|null, given: array<string, int>}|null */
        return Cache::get("practice-pay:$paymentId");
    }

    /** @param array{invoice: string, amount: int, back: string, end: string|null, given: array<string, int>} $what */
    public static function put(string $paymentId, array $what): void
    {
        Cache::put("practice-pay:$paymentId", $what, now()->addDays(3));
    }

    private function said(string $paymentId, bool $fee = false): Told
    {
        $kept = self::kept($paymentId) ?? throw new PayFailed('unsure');

        return new Told(true, 'T'.strtoupper(substr(hash('sha256', $paymentId), 0, 9)), $kept['amount'], 'BDT', $kept['invoice'], $kept['amount'], $fee ? intdiv($kept['amount'] * 15, 1000) : null, $kept['amount']);
    }
}
