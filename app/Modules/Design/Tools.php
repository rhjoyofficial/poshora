<?php

namespace App\Modules\Design;

use App\Modules\Design\Models\Tool;
use App\Support\Tenancy\Tenant;
use Illuminate\Support\Facades\DB;

/** Small tools that a shop had made for its buyers: a size guide, a quiz, a counter. */
final class Tools
{
    /** The writer sees the code of so many tools, and of none that is longer. */
    private const TOLD = [2, 8000];

    public function __construct(private readonly Tenant $tenant) {}

    public static function on(): bool
    {
        return (bool) config('poshora.tools');
    }

    /**
     * Looks the code through and keeps it. The same code is kept once.
     *
     * @param  array<string, mixed>  $step
     * @return string its sign
     *
     * @throws DesignRefused
     */
    public function keep(array $step, string $said): string
    {
        self::on() || throw new DesignRefused('no_tools');
        $code = ToolCode::read($step['html'] ?? null, $step['css'] ?? null, $step['script'] ?? null, $said);
        DB::table('design_tools')->insertOrIgnore(['shop_id' => $this->tenant->requireShopId(), 'sign' => $sign = $code->sign(), 'html' => $code->html, 'css' => $code->css, 'script' => $code->script]);

        return $sign;
    }

    public static function find(string $sign): ?Tool
    {
        return self::on() ? Tool::query()->where('sign', $sign)->first() : null;
    }

    /**
     * @param  list<array<string, mixed>>  $sections
     * @return list<string> the signs of the tools in them that can be shown
     */
    public static function there(array $sections): array
    {
        $signs = array_values(array_filter(array_column($sections, 'tool'), is_string(...)));

        return $signs === [] || ! self::on() ? [] : array_values(Tool::query()->whereIn('sign', $signs)->pluck('sign')->all());
    }

    /**
     * The sections as the writer gets them, with the code in place of the sign.
     *
     * @param  list<array<string, mixed>>  $sections
     * @return list<array<string, mixed>>
     */
    public static function told(array $sections): array
    {
        [$left, $long] = self::TOLD;

        return array_map(function (array $one) use (&$left, $long): array {
            if (! isset($one['tool'])) {
                return $one;
            }
            $tool = $left > 0 ? self::find((string) $one['tool']) : null;
            unset($one['tool']);
            if ($tool === null || mb_strlen($tool->html.$tool->css.$tool->script) > $long) {
                return $one + ['cut_off' => true];
            }
            $left--;

            return $one + ['html' => $tool->html, 'css' => $tool->css, 'script' => $tool->script];
        }, $sections);
    }
}
