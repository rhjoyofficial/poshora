<?php

namespace Tests\Feature;

use App\Modules\Payments\Outside\Bkash;
use App\Modules\Payments\PayFailed;
use App\Modules\Payments\PayKeys;
use App\Modules\Payments\Told;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The shapes stand on developer.bka.sh, December 2026. Nothing here was tried with a true account. */
final class BkashTest extends TestCase
{
    private const AT = 'https://pay.bkash.test/v2/tokenized-checkout';

    private PayKeys $keys;

    /** @var array<string, list<mixed>> what each way answers, one after the other; the last one stays */
    private array $answers = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['poshora.pay.bkash' => self::AT]);
        $this->keys = new PayKeys('shop', 'secret-word', 'app', 'more');
        $this->answers['auth/grant-token'] = [['statusCode' => '0000', 'id_token' => 'PASS-1', 'expires_in' => 3600], ['statusCode' => '0000', 'id_token' => 'PASS-2', 'expires_in' => 3600]];
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $way = str_replace(self::AT.'/', '', $request->url());
            $all = &$this->answers[$way];
            $answer = count($all) > 1 ? array_shift($all) : $all[0];

            return match (true) {
                $answer instanceof Closure => $answer($request),
                is_array($answer) && isset($answer[0]) => Http::response($answer[1], $answer[0]),
                default => Http::response($answer),
            };
        });
    }

    private function door(): Bkash
    {
        return app(Bkash::class);
    }

    private function asked(string $way): int
    {
        return Http::recorded(fn (Request $request) => str_ends_with($request->url(), $way))->count();
    }

    /** @param Closure(): mixed $work */
    private function why(Closure $work): string
    {
        try {
            $work();
        } catch (PayFailed $e) {
            $this->assertStringNotContainsString('secret-word', $e->getMessage());

            return $e->why;
        }

        return 'fine';
    }

    /** @param array<string, mixed> $more
     * @return array<string, mixed> */
    private static function done(array $more = []): array
    {
        return $more + ['paymentId' => 'TR1', 'trxId' => 'CHK1AB', 'transactionStatus' => 'Completed', 'amount' => '1070.50', 'currency' => 'BDT', 'merchantInvoiceNumber' => 'P1', 'creditedAmount' => '1070.50', 'maxRefundableAmount' => '1070.50'];
    }

    public function test_a_page_is_asked_for_with_our_name_and_the_sum_in_taka(): void
    {
        $this->answers['payment/create'] = [['paymentId' => 'TR1', 'bkashURL' => 'https://sandbox.payment.bkash.com/?paymentId=TR1']];
        $this->assertSame(['id' => 'TR1', 'link' => 'https://sandbox.payment.bkash.com/?paymentId=TR1'], $this->door()->begin($this->keys, 'P1', 107005, 'https://shop.test/back'));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), 'auth/grant-token') && $request->hasHeader('username', 'shop') && $request->hasHeader('password', 'secret-word') && $request->data() === ['app_key' => 'app', 'app_secret' => 'more']);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), 'payment/create') && $request->hasHeader('Authorization', 'PASS-1') && $request->hasHeader('X-App-Key', 'app')
            && $request['amount'] === '1070.05' && $request['currency'] === 'BDT' && $request['intent'] === 'sale' && $request['merchantInvoiceNumber'] === 'P1' && $request['callbackURL'] === 'https://shop.test/back');

        // The buyer is sent to their house and to no other.
        foreach (['http://payment.bkash.com/', 'https://payment.bkash.com.evil.test/', 'https://evil.test/bkash.com/', "https://payment.bkash.com\n.evil.test/", 'https://x@evil.test/.bkash.com/', null, ['x']] as $link) {
            $this->answers['payment/create'] = [['paymentId' => 'TR1', 'bKashURL' => $link]];
            $this->assertSame('away', $this->why(fn () => $this->door()->begin($this->keys, 'P1', 100, 'x')), (string) json_encode($link));
        }
    }

    public function test_only_completed_with_a_number_is_paid(): void
    {
        $finish = fn () => $this->door()->finish($this->keys, 'TR1');
        $this->answers['payment/execute'] = [self::done()];
        $told = $finish();
        $this->assertEquals(new Told(true, 'CHK1AB', 107050, 'BDT', 'P1', 107050, null, 107050), $told);

        foreach ([
            'another payment' => self::done(['paymentId' => 'TR2']), 'no number' => self::done(['trxId' => '']), 'begun' => self::done(['transactionStatus' => 'Initiated']), 'nothing' => ['x' => 1],
            'no sense' => [200, 'hello'], 'their fault' => [500, ''], 'our fault' => [400, ''], 'done before' => ['externalCode' => '2062', 'errorMessageEn' => 'x'], 'never heard' => ['externalCode' => '9999'],
            'no answer' => fn () => throw new ConnectionException('cURL error 28: Operation timed out'),
        ] as $name => $answer) {
            $this->answers['payment/execute'] = [$answer];
            $this->assertSame('unsure', $this->why($finish), $name);
        }
        foreach (['2023', '2014'] as $code) {
            $this->answers['payment/execute'] = [[400, ['externalCode' => $code, 'errorMessageEn' => 'Insufficient Balance']]];
            $this->assertSame('refused', $this->why($finish), $code);
        }
        // One pass was enough for all of it.
        $this->assertSame(1, $this->asked('grant-token'));
    }

    public function test_a_question_reads_both_spellings(): void
    {
        $ask = fn () => $this->door()->ask($this->keys, 'TR1');
        $this->answers['query/payment'] = [['paymentID' => 'TR1', 'trxID' => 'CHK1AB', 'transactionStatus' => 'Completed', 'amount' => 1070.5, 'currency' => 'BDT', 'merchantInvoice' => 'P1', 'serviceFee' => '16.05']];
        $told = $ask();
        $this->assertSame([true, 107050, 'P1', 1605], [$told?->paid, $told?->amount, $told?->invoice, $told?->fee]);
        $this->answers['query/payment'] = [['paymentId' => 'TR1', 'transactionStatus' => 'Initiated']];
        $this->assertFalse($ask()?->paid);
        $this->answers['query/payment'] = [[404, ['externalCode' => '2033']]];
        $this->assertNull($ask());
        foreach ([[500, ''], ['x' => 1], ['paymentId' => 'TR1', 'transactionStatus' => 'Completed'], ['paymentId' => 'TR9', 'transactionStatus' => 'Initiated']] as $odd) {
            $this->answers['query/payment'] = [$odd];
            $this->assertSame('away', $this->why($ask), (string) json_encode($odd));
        }
    }

    public function test_money_back(): void
    {
        $give = fn () => $this->door()->giveBack($this->keys, 'TR1', 'CHK1AB', 20050, '1042');
        $good = ['refundTrxId' => 'RF1', 'refundTransactionStatus' => 'Completed', 'refundAmount' => '200.50', 'originalTrxId' => 'CHK1AB'];
        $this->answers['refund/payment/transaction'] = [$good];
        $this->assertSame('RF1', $give());
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), 'refund/payment/transaction') && $request['refundAmount'] === '200.50' && $request['paymentId'] === 'TR1' && $request['trxId'] === 'CHK1AB' && $request['sku'] === '1042');
        foreach ([['refundAmount' => '200.00'] + $good, ['refundTransactionStatus' => 'Pending'] + $good, ['refundTrxId' => null] + $good, [502, '']] as $odd) {
            $this->answers['refund/payment/transaction'] = [$odd];
            $this->assertSame('unsure', $this->why($give));
        }
        // No list says which of their refusals is final.
        $this->answers['refund/payment/transaction'] = [[400, ['externalCode' => '2071']]];
        $this->assertSame('unsure', $this->why($give));
        $this->answers['refund/payment/status'] = [['originalTrxId' => 'CHK1AB', 'refundTransactions' => [$good, ['refundTrxId' => 'RF2', 'refundTransactionStatus' => 'Failed', 'refundAmount' => '5'], 'odd', ['refundTrxId' => 'RF3', 'refundTransactionStatus' => 'completed', 'refundAmount' => 7]]]];
        $this->assertSame(['RF1' => [20050, true], 'RF3' => [700, true]], $this->door()->gaveBack($this->keys, 'TR1', 'CHK1AB'));
        // Only their "no" is a no. What is on its way, or cannot be read, may still turn into money.
        foreach (['Pending', 'Initiated', null, ''] as $word) {
            $this->answers['refund/payment/status'] = [['originalTrxId' => 'CHK1AB', 'refundTransactions' => [['refundTransactionStatus' => $word] + $good]]];
            $this->assertSame(['RF1' => [20050, false]], $this->door()->gaveBack($this->keys, 'TR1', 'CHK1AB'));
        }
        $this->answers['refund/payment/status'] = [['originalTrxId' => 'CHK1AB', 'refundTransactions' => [['refundTrxId' => null] + $good, ['refundAmount' => 'x'] + $good]]];
        $this->assertSame([false, false], array_column($this->door()->gaveBack($this->keys, 'TR1', 'CHK1AB'), 1));
        $this->answers['refund/payment/status'] = [['x' => 1]];
        $this->assertSame('away', $this->why(fn () => $this->door()->gaveBack($this->keys, 'TR1', 'CHK1AB')));
    }

    public function test_a_third_pass_in_an_hour_is_never_asked_for(): void
    {
        $this->answers['query/payment'] = [[401, ''], ['paymentId' => 'TR1', 'transactionStatus' => 'Initiated']];
        $ask = fn () => $this->door()->ask($this->keys, 'TR1');
        // The first pass was turned away, a new one opens.
        $this->assertFalse($ask()?->paid);
        $this->assertSame([2, 2], [$this->asked('grant-token'), $this->asked('query/payment')]);
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'PASS-2'));
        $this->answers['query/payment'] = [[401, '']];
        $this->assertSame(['busy', 'busy'], [$this->why($ask), $this->why($ask)]);
        $this->assertSame(2, $this->asked('grant-token'));

        $this->travel(61)->minutes();
        $this->answers['query/payment'] = [['paymentId' => 'TR1', 'transactionStatus' => 'Initiated']];
        $this->assertFalse($ask()->paid);
        $this->assertSame(3, $this->asked('grant-token'));
        // Kept locked, and under a name that says nothing.
        $row = DB::table('pay_passes')->sole();
        $this->assertStringNotContainsString('PASS', (string) $row->pass);
        $this->assertSame(64, strlen(trim((string) $row->door)));
    }

    public function test_wrong_keys_are_told_from_trouble_on_their_side(): void
    {
        $check = fn () => $this->door()->check($this->keys);
        $this->answers['auth/grant-token'] = [['statusCode' => '9999', 'statusMessage' => 'Invalid username']];
        $this->assertSame('keys', $this->why($check));
        $this->answers['auth/grant-token'] = [[503, '']];
        $this->assertSame('away', $this->why($check));
        // Both counted, though neither gave a pass.
        $this->assertSame('busy', $this->why($check));
        $this->keys = new PayKeys('other', 'secret-word', 'app', 'more');
        $this->answers['auth/grant-token'] = [['statusCode' => '0000', 'id_token' => 'PASS-3', 'expires_in' => '3600']];
        $this->assertSame('fine', $this->why($check));
    }
}
