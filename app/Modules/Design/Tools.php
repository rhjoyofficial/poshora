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
     * Looks the code through.
     *
     * @param  array<string, mixed>  $step
     * @param  string|null  $before  the sign of the tool that it takes the place of. What was let through there may stay.
     *
     * @throws DesignRefused
     */
    public function read(array $step, string $said, ?string $before = null): ToolCode
    {
        self::on() || throw new DesignRefused('no_tools');
        $old = $before === null ? null : self::find($before);

        return ToolCode::read($step['html'] ?? null, $step['css'] ?? null, $step['script'] ?? null, $said.($old === null ? '' : "\n".ToolCode::seen($old->html, $old->script)));
    }

    /** The same code is kept once. */
    public function keep(ToolCode $code): string
    {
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
     * The sections as the writer gets them, with the code in place of the sign. The tools that are named in the wish come first.
     *
     * @param  list<array<string, mixed>>  $sections
     * @return list<array<string, mixed>>
     */
    public static function told(array $sections, string $said = ''): array
    {
        [$most, $long] = self::TOLD;
        $said = mb_strtolower($said);
        $named = [];
        foreach ($sections as $at => $one) {
            if (isset($one['tool'])) {
                $words = preg_split('/[^\p{L}\p{M}\p{N}]+/u', mb_strtolower((string) ($one['title'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                $named[$at] = count(array_filter($words, fn (string $word) => mb_strlen($word) > 3 && str_contains($said, $word)));
            }
        }
        arsort($named);
        $shown = array_slice(array_keys($named), 0, $most);

        return array_map(function (array $one, int $at) use ($shown, $long): array {
            if (! isset($one['tool'])) {
                return $one;
            }
            $tool = in_array($at, $shown, true) ? self::find((string) $one['tool']) : null;
            unset($one['tool']);
            if ($tool === null || mb_strlen($tool->html.$tool->css.$tool->script) > $long) {
                return $one + ['cut_off' => true];
            }

            return $one + ['html' => $tool->html, 'css' => $tool->css, 'script' => $tool->script];
        }, $sections, array_keys($sections));
    }
}
