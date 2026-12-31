<?php

namespace App\Modules\Stock\Actions;

use App\Modules\Catalogue\Models\Category;
use App\Modules\Orders\Actions\History;
use App\Modules\Stock\Models\Sheet;
use App\Modules\Stock\SheetRefused;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

final class OpenSheet
{
    /** @throws SheetRefused */
    public function __invoke(?int $categoryId, int $userId): Sheet
    {
        $category = $categoryId === null ? null : Category::query()->findOrFail($categoryId);

        try {
            return DB::transaction(fn () => Sheet::query()->create([
                'category_id' => $category?->id, 'category' => $category?->name, 'user_id' => $userId, 'by_name' => History::person(),
            ])->refresh());
        } catch (UniqueConstraintViolationException) {
            throw new SheetRefused('one_open');
        }
    }
}
