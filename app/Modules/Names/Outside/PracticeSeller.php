<?php

namespace App\Modules\Names\Outside;

use App\Modules\Names\Contracts\NameSeller;
use App\Modules\Names\Holder;
use App\Modules\Names\NameFailed;
use App\Modules\Names\Offer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Local work only: a seller that exists only in this program. The beginning of a name decides what
 * happens, so every road can be walked by hand: taken, dear, lost (bought, but the answer does not
 * come), never (no answer and not bought), refused (the holder is not accepted).
 */
final class PracticeSeller implements NameSeller
{
    public function look(array $names): array
    {
        $free = array_filter($names, fn (string $name) => ! str_starts_with($name, 'taken') && self::kept($name) === null);

        return array_map(fn (string $name) => new Offer(str_starts_with($name, 'dear') ? 250000 : 300, 300), array_combine($free, $free));
    }

    public function held(string $name): ?CarbonImmutable
    {
        $kept = self::kept($name);

        return $kept === null ? null : CarbonImmutable::parse($kept['until']);
    }

    public function buy(string $name, Holder $holder, int $most): CarbonImmutable
    {
        if (str_starts_with($name, 'refused')) {
            throw new NameFailed('holder');
        }
        if (str_starts_with($name, 'never')) {
            throw new NameFailed('unsure');
        }
        $until = CarbonImmutable::now()->addYear();
        self::put($name, ['until' => $until->toDateString(), 'holder' => $holder->name, 'target' => null, 'ip' => null]);

        return str_starts_with($name, 'lost') ? throw new NameFailed('unsure') : $until;
    }

    public function renew(string $name, int $most): CarbonImmutable
    {
        $kept = self::kept($name) ?? throw new NameFailed('taken');
        $until = CarbonImmutable::parse($kept['until'])->addYear();
        self::put($name, ['until' => $until->toDateString()] + $kept);

        return str_starts_with($name, 'lost') ? throw new NameFailed('unsure') : $until;
    }

    public function point(string $name, string $target, ?string $bareIp): void
    {
        self::put($name, ['target' => $target, 'ip' => $bareIp] + (self::kept($name) ?? throw new NameFailed('unsure')));
    }

    public function code(string $name): string
    {
        return self::kept($name) === null ? throw new NameFailed('taken') : 'practice-'.substr(hash('sha256', $name), 0, 12);
    }

    /** @return array{until: string, holder: string, target: string|null, ip: string|null}|null */
    public static function kept(string $name): ?array
    {
        /** @var array{until: string, holder: string, target: string|null, ip: string|null}|null */
        return Cache::get("practice-name:$name");
    }

    /** @param array{until: string, holder: string, target: string|null, ip: string|null} $what */
    public static function put(string $name, array $what): void
    {
        Cache::forever("practice-name:$name", $what);
    }
}
