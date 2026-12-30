<?php

namespace App\Modules\Writing\Http;

use App\Http\Controllers\Controller;
use App\Modules\Catalogue\Models\Photo;
use App\Modules\Catalogue\PhotoStore;
use App\Modules\Shops\Models\Shop;
use App\Modules\Writing\Actions\SuggestText;
use App\Modules\Writing\DayBook;
use App\Modules\Writing\WriterFailed;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

final class ProductTextController extends Controller
{
    public function __invoke(Request $request, Shop $shop, SuggestText $suggest, PhotoStore $store, DayBook $book): JsonResponse
    {
        $typed = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'], 'category' => ['nullable', 'string', 'max:60'], 'price' => ['nullable', 'string', 'max:20'],
            'kinds' => ['nullable', 'string', 'max:300'], 'own' => ['nullable', 'string', 'max:5000'],
            'photo' => ['nullable', 'integer', 'min:1', 'max:999999999999999999'], 'file' => ['nullable', 'file', 'max:12288'],
        ], ['name.required' => __('writing.name_first'), 'name.min' => __('writing.name_first')]);

        $file = $request->file('file');
        $photo = match (true) {
            $file instanceof UploadedFile => $store->small($file) ?? throw ValidationException::withMessages(['writer' => __('products.photo_wrong')]),
            isset($typed['photo']) => $store->bytes(Photo::query()->findOrFail((int) $typed['photo'])->path, 800),
            default => null,
        };
        $price = Money::read($typed['price'] ?? '');

        try {
            $text = $suggest([
                'name' => $typed['name'], 'category' => $typed['category'] ?? '', 'kinds' => $typed['kinds'] ?? '',
                // So that the tone fits. The text itself never holds a price.
                'price_in_taka' => $price === null ? '' : Money::show($price), 'text_of_the_seller' => mb_substr($typed['own'] ?? '', 0, 1500),
            ], $photo, (int) $request->user()?->getAuthIdentifier());
        } catch (WriterFailed $e) {
            throw ValidationException::withMessages(['writer' => __("writing.why.$e->why")]);
        }

        return response()->json(['text' => $text, 'left' => $book->left()]);
    }
}
