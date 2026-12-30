<?php

namespace App\Modules\Import\Actions;

use App\Modules\Import\Jobs\ReadSite;
use App\Modules\Import\Models\Import;
use App\Modules\Import\Sources\Sheet;
use App\Support\Audit\AuditLog;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class StartImport
{
    public const A_DAY = 5;

    public function __construct(private readonly AuditLog $audit, private readonly KeepRows $keep, private readonly Sheet $sheet) {}

    public function site(string $address, int $personId): Import
    {
        return $this->start('site', $address, $personId, fn (Import $import) => ReadSite::dispatch($import->shop_id, $import->id)->afterCommit());
    }

    public function sheet(UploadedFile $file, string $name, int $personId): Import
    {
        $this->mayStart();
        // Read before anything is written: a wrong file leaves no trace.
        [$found, $why] = $this->sheet->read($file);

        return $this->start('sheet', $name, $personId, function (Import $import) use ($found, $why): void {
            $cut = ($this->keep)($import, $found, fn (): bool => true);
            $import->go('reading', 'ready', $cut ?? $why);
        });
    }

    private function mayStart(): void
    {
        if (Import::query()->whereIn('state', Import::ALIVE)->exists()) {
            throw ValidationException::withMessages(['start' => __('import.one_runs')]);
        }
        if (Import::query()->where('created_at', '>', now()->subDay())->count() >= self::A_DAY) {
            throw ValidationException::withMessages(['start' => __('import.enough_today', ['count' => self::A_DAY])]);
        }
    }

    /** @param callable(Import): mixed $then */
    private function start(string $source, string $place, int $personId, callable $then): Import
    {
        try {
            return DB::transaction(function () use ($source, $place, $personId, $then): Import {
                $this->mayStart();
                $import = Import::query()->create(['source' => $source, 'place' => $place, 'user_id' => $personId])->refresh();
                // With the promise that the seller may use these texts and photos.
                $this->audit->write('import.started', $import, null, ['name' => $place]);
                $then($import);

                return $import;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['start' => __('import.one_runs')]);
        }
    }
}
