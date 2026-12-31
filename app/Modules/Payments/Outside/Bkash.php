<?php

namespace App\Modules\Payments\Outside;

use App\Modules\Payments\Contracts\PayDoor;
use App\Modules\Payments\PayFailed;
use App\Modules\Payments\PayKeys;
use App\Modules\Payments\Told;
use App\Support\Outgoing;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\PendingRequest;

/** bKash, tokenized checkout version 2, without an agreement. As on developer.bka.sh in December 2026. */
final class Bkash implements PayDoor
{
    /** Where a buyer may be sent. begin() lets no other address through. */
    public const HOUSES = ['https://*.bkash.com', 'https://bkash.com', 'https://*.bka.sh'];

    /**
     * After these the buyer's money surely did not move: a wrong PIN, no balance, not a wallet.
     * Every other number is looked into with a question before anybody is told "not paid".
     */
    private const SURELY_NOT = ['2009', '2010', '2011', '2014', '2015', '2016', '2017', '2018', '2019', '2023', '2037', '2038', '2043', '2045', '2057', '2058', '2060'];

    /** About our keys and not about the payment. */
    private const KEYS = ['2001', '2067', '2079'];

    /** They have trouble themselves, or say it was done before. */
    private const NOT_CLEAR = ['503', '2003', '2020', '2024', '2029', '2062', '2068', '2117'];

    private const UNKNOWN = ['2002', '2033'];

    /** Words that end a payment back without money. Every other word but "completed" means: wait. */
    private const NOT_GIVEN = ['failed', 'cancelled', 'canceled', 'declined', 'rejected'];

    public function __construct(private readonly Passes $passes) {}

    public function check(PayKeys $keys): void
    {
        $this->pass($keys);
    }

    public function begin(PayKeys $keys, string $invoice, int $amount, string $back): array
    {
        $body = $this->call($keys, 'payment/create', [
            'payerReference' => $invoice, 'callbackURL' => $back, 'amount' => self::taka($amount), 'currency' => 'BDT',
            'intent' => 'sale', 'merchantInvoiceNumber' => $invoice,
        ]);
        $id = self::sign($body['paymentid'] ?? null, 80);
        $link = $body['bkashurl'] ?? null;

        // The buyer is sent there, so it has to be their house and no other.
        if ($id === null || ! is_string($link) || preg_match('#^https://([a-z0-9-]+\.)*(bkash\.com|bka\.sh)/#iD', $link) !== 1 || strlen($link) > 2000) {
            throw new PayFailed('away');
        }

        return ['id' => $id, 'link' => $link];
    }

    public function finish(PayKeys $keys, string $paymentId): Told
    {
        try {
            $body = $this->call($keys, 'payment/execute', ['paymentId' => $paymentId], takes: true);
        } catch (PayFailed $e) {
            throw $e->why === 'refused' && ! in_array($e->number, self::SURELY_NOT, true) ? new PayFailed('unsure', $e->number) : $e;
        }
        $told = self::told($body, $paymentId);

        return $told !== null && $told->paid ? $told : throw new PayFailed('unsure');
    }

    public function ask(PayKeys $keys, string $paymentId): ?Told
    {
        try {
            $body = $this->call($keys, 'query/payment', ['paymentId' => $paymentId]);
        } catch (PayFailed $e) {
            return in_array($e->number, self::UNKNOWN, true) ? null : throw $e;
        }

        return self::told($body, $paymentId) ?? throw new PayFailed('away');
    }

    public function giveBack(PayKeys $keys, string $paymentId, string $trx, int $amount, string $about): string
    {
        try {
            $body = $this->call($keys, 'refund/payment/transaction', [
                'paymentId' => $paymentId, 'trxId' => $trx, 'refundAmount' => self::taka($amount), 'sku' => $about, 'reason' => 'Order '.$about,
            ], takes: true);
        } catch (PayFailed $e) {
            // Their pages do not say which of their "no" means that nothing went. Their list of what went back does, a few minutes later.
            throw $e->why === 'refused' ? new PayFailed('unsure', $e->number) : $e;
        }
        $number = self::sign($body['refundtrxid'] ?? null, 40);

        return $number !== null && self::word($body['refundtransactionstatus'] ?? null) === 'completed' && self::poisha($body['refundamount'] ?? null) === $amount
            ? $number : throw new PayFailed('unsure');
    }

    public function gaveBack(PayKeys $keys, string $paymentId, string $trx): array
    {
        $body = $this->call($keys, 'refund/payment/status', ['paymentId' => $paymentId, 'trxId' => $trx]);
        $rows = $body['refundtransactions'] ?? null;
        if (! is_array($rows)) {
            throw new PayFailed('away');
        }

        $all = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $row = array_change_key_case($row);
            $word = self::word($row['refundtransactionstatus'] ?? null);
            if (in_array($word, self::NOT_GIVEN, true)) {
                continue;
            }
            $number = self::sign($row['refundtrxid'] ?? null, 40);
            $amount = self::poisha($row['refundamount'] ?? null);
            // A word that we do not know may still turn into money, and so may a line that cannot be read.
            $all[$number ?? 'line '.count($all)] = [$amount ?? 0, $word === 'completed' && $number !== null && $amount !== null];
        }

        return $all;
    }

    /** @param array<string, mixed> $body */
    private static function told(array $body, string $paymentId): ?Told
    {
        $word = self::word($body['transactionstatus'] ?? null);
        if (($body['paymentid'] ?? null) !== $paymentId || ! in_array($word, ['completed', 'initiated'], true)) {
            return null;
        }
        $trx = self::sign($body['trxid'] ?? null, 40);
        // "Completed" without a number cannot be found again, so it is no proof.
        if ($word === 'completed' && $trx === null) {
            return null;
        }

        return new Told(
            $word === 'completed', $trx, self::poisha($body['amount'] ?? null), self::sign($body['currency'] ?? null, 8),
            self::sign($body['merchantinvoicenumber'] ?? $body['merchantinvoice'] ?? null, 40),
            self::poisha($body['creditedamount'] ?? null), self::poisha($body['servicefee'] ?? null), self::poisha($body['maxrefundableamount'] ?? null),
        );
    }

    /**
     * @param  array<string, string>  $what
     * @return array<string, mixed> with all names in small letters: their pages and their answers do not agree on them
     */
    private function call(PayKeys $keys, string $way, array $what, bool $takes = false): array
    {
        $pass = $this->pass($keys);

        try {
            return $this->say($this->line(['Authorization' => $pass, 'X-App-Key' => $keys->appKey]), $way, $what, $takes);
        } catch (PayFailed $e) {
            if ($e->why !== 'keys') {
                throw $e;
            }
            // Turned away at the door, so nothing was done. The pass may simply be over: once more with a new one.
            $this->passes->forget($keys->door(), $pass);
        }

        return $this->say($this->line(['Authorization' => $this->pass($keys), 'X-App-Key' => $keys->appKey]), $way, $what, $takes);
    }

    private function pass(PayKeys $keys): string
    {
        return $this->passes->get($keys->door(), function () use ($keys): array {
            try {
                $body = $this->say($this->line(['username' => $keys->username, 'password' => $keys->password]), 'auth/grant-token', ['app_key' => $keys->appKey, 'app_secret' => $keys->appSecret]);
            } catch (PayFailed $e) {
                throw $e->why === 'refused' ? new PayFailed('keys', $e->number) : $e;
            }
            $pass = $body['id_token'] ?? null;
            if (! is_string($pass) || $pass === '') {
                throw new PayFailed('away');
            }

            return ['pass' => $pass, 'lasts' => is_numeric($body['expires_in'] ?? null) ? max(60, min((int) $body['expires_in'], 86400)) : 3600];
        });
    }

    /** @param array<string, string> $headers */
    private function line(#[\SensitiveParameter] array $headers): PendingRequest
    {
        // Their own word is to wait half a minute.
        return Outgoing::to((string) config('poshora.pay.bkash'), $headers)->timeout(30);
    }

    /**
     * @param  array<string, string>  $what
     * @return array<string, mixed>
     */
    private function say(PendingRequest $line, string $way, #[\SensitiveParameter] array $what, bool $takes = false): array
    {
        try {
            $answer = $line->post($way, $what);
        } catch (HttpClientException $e) {
            // Only when no connection was ever made do we know that nothing was done.
            throw new PayFailed($takes && ! $e->getPrevious() instanceof ConnectException ? 'unsure' : 'away');
        }

        $body = $answer->json();
        $body = is_array($body) ? array_change_key_case($body) : null;
        $code = self::sign($body['externalcode'] ?? null, 12);
        $first = self::sign($body['statuscode'] ?? null, 12);
        $code ??= $first === '0000' ? null : $first;

        return match (true) {
            $answer->status() === 401, in_array($code, self::KEYS, true) => throw new PayFailed('keys', $code),
            $answer->status() === 429 => throw new PayFailed('busy', $code),
            in_array($code, self::NOT_CLEAR, true), $answer->serverError() => throw new PayFailed($takes ? 'unsure' : 'away', $code),
            $code !== null => throw new PayFailed('refused', $code),
            $answer->successful() && $body !== null => $body,
            $answer->clientError() => throw new PayFailed($takes ? 'unsure' : 'refused'),
            default => throw new PayFailed($takes ? 'unsure' : 'away'),
        };
    }

    private static function taka(int $poisha): string
    {
        return intdiv($poisha, 100).'.'.str_pad((string) ($poisha % 100), 2, '0', STR_PAD_LEFT);
    }

    private static function poisha(mixed $taka): ?int
    {
        return is_numeric($taka) && $taka >= 0 && $taka < 10_000_000 ? (int) round((float) $taka * 100) : null;
    }

    private static function word(mixed $value): ?string
    {
        return is_string($value) ? strtolower(trim($value)) : null;
    }

    private static function sign(mixed $value, int $most): ?string
    {
        $text = is_string($value) || is_int($value) ? trim((string) $value) : '';

        return $text !== '' && strlen($text) <= $most && preg_match('/^[\w.\-]+$/D', $text) === 1 ? $text : null;
    }
}
