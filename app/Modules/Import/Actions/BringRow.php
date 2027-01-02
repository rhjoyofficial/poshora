<?php

namespace App\Modules\Import\Actions;

use App\Modules\Catalogue\Actions\SaveProduct;
use App\Modules\Catalogue\Http\ProductForm;
use App\Modules\Catalogue\PhotoStore;
use App\Modules\Import\Models\Import;
use App\Modules\Import\Models\ImportRow;
use App\Modules\Import\Questions;
use App\Modules\Shops\Models\Member;
use App\Support\Money;
use App\Support\SiteFailed;
use App\Support\StrangerSite;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

/** Makes one product of one row. The row and the product are written together or not at all. */
final class BringRow
{
    private const MOST_PHOTO = 10_485_760;

    public function __construct(
        private readonly SaveProduct $save,
        private readonly Questions $questions,
        private readonly StrangerSite $site,
    ) {}

    /** @return bool no when too many photos are open just now. The row then still waits. */
    public function __invoke(Import $import, int $id, Member $by): bool
    {
        $row = ImportRow::query()->find($id);
        if ($row === null) {
            return true;
        }
        // Slow work first, so nobody waits on a lock for a stranger's site.
        $photos = $this->photos($row->about['photos']);

        try {
            DB::transaction(function () use ($import, $id, $by, $row, $photos): void {
                // Each photo may wait for a place, and meanwhile the database hears nothing of us.
                DB::statement("set local idle_in_transaction_session_timeout = '10min'");
                $now = ImportRow::query()->lockForUpdate()->find($id);
                if ($now === null || $now->state !== 'waiting' || $now->skip || $now->ask !== null) {
                    return;
                }
                // Something of that name may have come in since the list was made.
                if (($ask = $this->questions->of($now)) !== null) {
                    $now->update(['ask' => $ask]);

                    return;
                }
                // Words that need a proof wait as a draft. The seller settles them on the product page.
                $product = ($this->save)($this->form($now, $photos, $import->live && $now->claims() === []), $by);
                $now->update(['state' => 'here', 'product_id' => $product->id, 'fault' => null, 'photos_missed' => count($row->about['photos']) - count($photos)]);
            });
        } catch (ValidationException $e) {
            $this->failed($id, mb_substr((string) collect($e->errors())->flatten()->first(), 0, 200));
        } catch (ServiceUnavailableHttpException) {
            return false;
        } catch (Throwable $e) {
            Log::error('A row could not become a product', ['row' => $id, 'fault' => $e::class, 'at' => basename($e->getFile()).':'.$e->getLine()]);
            $this->failed($id, __('import.row_failed'));
        } finally {
            foreach ($photos as $photo) {
                @unlink($photo->getPathname());
            }
        }

        return true;
    }

    private function failed(int $id, string $why): void
    {
        ImportRow::query()->whereKey($id)->where('state', 'waiting')->update(['state' => 'failed', 'fault' => $why]);
    }

    /**
     * The same form as the product page sends, so the same checks stand in the way.
     *
     * @param  list<UploadedFile>  $photos
     */
    private function form(ImportRow $row, array $photos, bool $live): ProductForm
    {
        $about = $row->about;
        $taken = $this->questions->takenCodes($row);
        $seen = [];
        $kinds = [];
        foreach ($about['kinds'] as $kind) {
            $code = mb_strtolower($kind['code'] ?? '');
            // A code stands on one thing only. The one that was here first keeps it.
            $free = $code !== '' && ! in_array($code, $taken, true) && ! isset($seen[$code]);
            $seen[$code] = true;
            $kinds[] = [
                'option1' => $kind['option1'], 'option2' => $kind['option2'], 'sku' => $free ? $kind['code'] : null,
                'price' => $kind['price'] === null ? null : Money::plain($kind['price']), 'offer_price' => $kind['offer'] === null ? null : Money::plain($kind['offer']), 'stock' => $kind['stock'] === null ? null : (string) $kind['stock'],
            ];
        }

        $form = ProductForm::create('/', 'POST', [
            'name' => $row->name, 'description' => $about['description'], 'category' => $row->category, 'status' => $live ? 'live' : 'draft',
            'option1_name' => $about['option1_name'], 'option2_name' => $about['option2_name'], 'variants' => $kinds,
            'photos' => array_map(fn (int $i) => "new$i", array_keys($photos)),
        ], [], ['files' => $photos]);
        $form->setContainer(app())->setRedirector(app('redirect'))->validateResolved();

        return $form;
    }

    /**
     * Whatever comes is only a file here. PhotoStore looks inside and writes a new picture.
     *
     * @param  list<string>  $addresses
     * @return list<UploadedFile>
     */
    private function photos(array $addresses): array
    {
        $files = [];
        $this->site->until(microtime(true) + 90);
        foreach ($addresses as $address) {
            try {
                // A picture stands on the page for everybody, so the rules for programs that read pages are not asked.
                $page = $this->site->get($address, self::MOST_PHOTO, false);
            } catch (SiteFailed) {
                continue;
            }
            $path = tempnam(sys_get_temp_dir(), 'import');
            if ($path === false) {
                continue;
            }
            if (! $page->isGood() || file_put_contents($path, $page->body) === false || ! PhotoStore::isPhoto($path)) {
                @unlink($path);

                continue;
            }
            $files[] = new UploadedFile($path, 'photo', test: true);
        }

        return $files;
    }
}
