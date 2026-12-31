<?php

namespace App\Modules\Payments\Actions;

use App\Modules\Payments\Models\PayPhone;
use App\Modules\Shops\Models\Shop;
use App\Support\Audit\AuditLog;
use Illuminate\Support\Facades\DB;

/** Lets a phone in, and takes it off again. */
final class PhoneCode
{
    public const MINUTES = 10;

    /** Without the signs that look like others. */
    private const LETTERS = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    public function __construct(private readonly AuditLog $audit) {}

    /** A new code for the owner to type into the phone. It is shown once. */
    public function make(Shop $shop, int $personId): string
    {
        $code = '';
        for ($i = 0; $i < 8; $i++) {
            $code .= self::LETTERS[random_int(0, strlen(self::LETTERS) - 1)];
        }
        DB::transaction(function () use ($shop, $personId, $code): void {
            Shop::query()->whereKey($shop->id)->lockForUpdate()->first();
            DB::table('pay_phone_codes')->where('shop_id', $shop->id)->delete();
            DB::table('pay_phone_codes')->insert(['shop_id' => $shop->id, 'user_id' => $personId, 'code_hash' => self::hash($code), 'ends_at' => DB::raw("clock_timestamp() + interval '".self::MINUTES." minutes'")]);
        });

        return $code;
    }

    public function off(int $phoneId): void
    {
        DB::transaction(function () use ($phoneId): void {
            $phone = PayPhone::query()->lockForUpdate()->findOrFail($phoneId);
            if ($phone->off_at === null) {
                $phone->update(['off_at' => now()]);
                $this->audit->write('pay.phone_off', $phone, null, ['name' => $phone->name]);
            }
        });
    }

    /** As it may be typed: small letters, blanks, a stroke in the middle. */
    public static function hash(string $code): string
    {
        return hash('sha256', 'pay-phone '.strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code)));
    }
}
