<?php

namespace App\Modules\Payouts\Actions;

use App\Modules\Orders\Actions\History;
use App\Modules\Payouts\Models\Payout;
use App\Modules\Payouts\PayoutRefused;
use App\Support\Sheets\SheetFault;
use App\Support\Sheets\SheetFile;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/** Keeps the file of a payment. Nothing counts yet. */
final class OpenPayout
{
    public const MOST_LINES = 5000;

    /**
     * @param  array{courier: string, reference: string, day: string, received: int}  $about
     * @param  Payout|null  $open  the payment whose file was the wrong one
     *
     * @throws PayoutRefused|SheetFault|UniqueConstraintViolationException
     */
    public function __invoke(array $about, UploadedFile $file, ?Payout $open = null): Payout
    {
        $path = (string) $file->getRealPath();
        // A letterhead and a sum may stand around the lines.
        $sheet = SheetFile::lines($path, self::MOST_LINES + 21);
        if (count($sheet) > self::MOST_LINES + 20) {
            throw new SheetFault('large');
        }
        if (count(array_filter($sheet, fn (array $line) => implode('', $line) !== '')) < 2) {
            throw new PayoutRefused('empty');
        }

        return DB::transaction(function () use ($about, $file, $path, $sheet, $open): Payout {
            if ($open !== null) {
                Payout::query()->whereKey($open->id)->where('state', 'open')->delete() === 1 || throw new PayoutRefused('closed');
            }

            return Payout::query()->create([
                ...$about, 'file_name' => mb_strcut(basename($file->getClientOriginalName()), 0, 120, 'UTF-8'), 'file_hash' => (string) hash_file('sha256', $path),
                'sheet' => $sheet, 'by_name' => History::person(),
            ])->refresh();
        });
    }
}
