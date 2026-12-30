<?php

namespace App\Modules\Import\Actions;

use App\Modules\Import\Found;
use App\Modules\Import\Kind;
use App\Modules\Import\Models\Import;
use App\Modules\Import\Models\ImportRow;
use App\Modules\Import\Questions;

/** Writes down what was found, with what still has to be asked. */
final class KeepRows
{
    public function __construct(private readonly Questions $questions) {}

    /**
     * @param  iterable<Found|null>  $all
     * @param  callable(): bool  $goOn  asked before each one
     * @return string|null why it is not everything
     */
    public function __invoke(Import $import, iterable $all, callable $goOn): ?string
    {
        $kept = 0;
        $why = null;
        foreach ($all as $found) {
            if (! $goOn()) {
                return 'time';
            }
            if ($found === null) {
                continue;
            }
            if ($kept === Import::MOST_ROWS) {
                return 'many';
            }
            $row = new ImportRow([
                'import_id' => $import->id, 'key' => $found->key, 'name' => $found->name, 'category' => $found->category,
                'about' => [
                    'description' => $found->description, 'option1_name' => self::optionName($found->option1Name, $found->kinds, 1), 'option2_name' => self::optionName($found->option2Name, $found->kinds, 2),
                    'kinds' => array_map(fn (Kind $kind): array => self::kind($kind, $import->source === 'sheet'), $found->kinds), 'photos' => $found->photos, 'money' => $found->money, 'cut' => $found->cut,
                ],
            ]);
            if (ImportRow::query()->where('import_id', $import->id)->where('key', $found->key)->exists()) {
                continue;
            }
            $row->ask = $this->questions->of($row);
            // The same thing twice is most often the same product: left out until somebody wants it.
            $row->skip = $row->ask === 'twice';
            $row->save();
            $kept++;
        }

        return $why;
    }

    /** @param list<Kind> $kinds */
    private static function optionName(?string $name, array $kinds, int $which): ?string
    {
        $used = array_filter($kinds, fn (Kind $kind) => ($which === 1 ? $kind->option1 : $kind->option2) !== '') !== [];

        return $used ? $name ?? (string) trans('import.option') : null;
    }

    /** @return array{option1: string, option2: string, code: string|null, price: int|null, offer: int|null, said: 'in'|'out'|'unknown', pieces: int|null, stock: int|null} */
    private static function kind(Kind $kind, bool $ownList): array
    {
        return [
            'option1' => $kind->option1, 'option2' => $kind->option2, 'code' => $kind->code, 'price' => $kind->price ?: null, 'offer' => $kind->offer ?: null,
            'said' => $kind->stock, 'pieces' => $kind->pieces,
            // A number in the seller's own list is their count. From a site only "sold out" is
            // taken over, everything else must be counted by somebody.
            'stock' => $kind->stock === 'out' ? 0 : ($ownList ? $kind->pieces : null),
        ];
    }
}
