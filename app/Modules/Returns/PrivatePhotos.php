<?php

namespace App\Modules\Returns;

use App\Modules\Catalogue\PhotoStore;
use App\Modules\Returns\Models\ReturnPhoto;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Photos of parcels, and pictures in the help chat and from buyers in the inbox. They can show a home or a name, so no address on the web leads to
 * them: only our own page hands them out, to people of the shop
 * and, for the help chat, to our own people who answer there.
 */
final class PrivatePhotos
{
    public const MOST = 3;

    private const SIDE = 1200;

    public function __construct(private readonly PhotoStore $photos) {}

    /**
     * Keeps new files made from the pictures alone while the work is done, and takes them away when it fails.
     *
     * @template T
     *
     * @param  list<UploadedFile>  $files
     * @param  callable(list<string>): T  $work  gets the names of the files
     * @return T
     *
     * @throws ReturnRefused if one of them is not a photo we can use
     */
    public function keep(array $files, callable $work): mixed
    {
        $names = [];
        try {
            foreach ($files as $file) {
                $picture = $file->isValid() ? $this->photos->small($file, self::SIDE) : null;
                if ($picture === null) {
                    throw new ReturnRefused('photo');
                }
                $names[] = $name = Str::lower(Str::random(40));
                Storage::disk('private_photos')->put("$name.webp", $picture);
            }

            return $work($names);
        } catch (Throwable $e) {
            Storage::disk('private_photos')->delete(array_map(fn (string $name) => "$name.webp", $names));

            throw $e;
        }
    }

    /** @param list<string> $names */
    public static function write(array $names, int $orderId, ?int $requestId = null): void
    {
        foreach ($names as $name) {
            ReturnPhoto::query()->create(['order_id' => $orderId, 'request_id' => $requestId, 'name' => $name]);
        }
    }

    public function bytes(ReturnPhoto $photo): ?string
    {
        return $this->read($photo->name);
    }

    /** Files whose message is gone. The file goes first: if we stop in between, the name is still there for the next time. */
    public function dropLost(): void
    {
        // A shop that is gone leaves many at once, so more than one round, but not for ever.
        for ($round = 0; $round < 20 && ($lost = DB::table('lost_photos')->limit(500)->get(['name', 'open']))->isNotEmpty(); $round++) {
            foreach ($lost as $one) {
                $one->open ? $this->photos->drop($one->name) : Storage::disk('private_photos')->delete("$one->name.webp");
                DB::table('lost_photos')->where('name', $one->name)->delete();
            }
        }
    }

    public function read(string $name): ?string
    {
        $files = Storage::disk('private_photos');

        return $files->exists("$name.webp") ? $files->get("$name.webp") : null;
    }
}
