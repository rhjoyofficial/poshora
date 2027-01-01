<?php

namespace App\Modules\Signs;

use App\Modules\Catalogue\PhotoStore;
use App\Modules\Design\Credits;
use App\Modules\Design\DesignRefused;
use App\Modules\Design\Drafts;
use App\Modules\Design\Models\Turn;
use App\Modules\Design\Wishes;
use App\Modules\Shopfront\Library;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shopfront\Models\ShopPicture;
use App\Modules\Shops\Models\Member;
use App\Modules\Writing\DayBook;
use App\Modules\Writing\WriterFailed;
use App\Support\Tenancy\Tenant;
use App\Support\Words;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Signs for a shop and backgrounds for its ads, drawn for credits. They are kept with its pictures, because they were paid for. */
final class Sketches
{
    public const LONG = 200;

    /** That long they stand on the page to choose from. */
    private const DAYS = 30;

    /** Of so many times. Whoever asks again must not lose what was paid before. */
    private const TIMES = 3;

    public function __construct(
        private readonly Tenant $tenant, private readonly SignMaker $maker, private readonly Credits $credits, private readonly DayBook $book,
        private readonly Wishes $wishes, private readonly Drafts $drafts, private readonly Library $library,
    ) {}

    public static function price(): int
    {
        return (int) config('poshora.signs.credits');
    }

    /** @throws DesignRefused */
    public function ask(Member $by, string $about, string $colour = '', Subject $what = Subject::Logo): Turn
    {
        $about = trim(Words::clean($about));
        if (! $this->maker->isThere() || $about === '' || mb_strlen($about) > self::LONG) {
            throw new DesignRefused('off');
        }

        $turn = DB::transaction(function () use ($by, $about, $what): Turn {
            // The same lock as in the chat, so a shop has one wish at a time.
            ShopFront::query()->lockForUpdate()->firstOrFail();
            if (Turn::busy()) {
                throw new DesignRefused('busy');
            }
            if ($this->book->logosLeft() === 0) {
                throw new DesignRefused('enough');
            }
            $turn = Turn::query()->create(['user_id' => (int) $by->user_id, 'by_name' => (string) $by->name, 'way' => $what->value, 'said' => $about, 'state' => 'waiting', 'base' => $this->drafts->base()]);
            $this->credits->hold($turn->id, self::price());

            return $turn;
        });
        DrawSigns::dispatch($this->tenant->requireShopId(), $turn->id, $by->id, $colour);

        return $turn;
    }

    /** Runs in the worker, as the person who asked. */
    public function work(int $id, Member $by, string $colour): void
    {
        // Only one worker gets it, and only once.
        if (Turn::query()->whereKey($id)->whereIn('way', Subject::cases())->where('state', 'waiting')->update(['state' => 'working']) !== 1) {
            return;
        }
        $turn = Turn::query()->findOrFail($id);
        $what = Subject::from($turn->way);
        // Both count as drawing, and share the number of times in a day.
        $entry = $this->book->begin('logo', (int) $by->user_id);
        $drawn = null;

        try {
            $drawn = $what === Subject::Logo ? $this->maker->draw((string) $turn->said, $colour) : $this->maker->scenes((string) $turn->said);
            $this->finish($turn, $what, $drawn->files);
            $this->book->end($entry, true, $drawn->read, $drawn->wrote);
        } catch (Throwable $e) {
            $this->book->end($entry, false, $drawn->read ?? 0, $drawn->wrote ?? 0);
            $this->wishes->fail($id, $e instanceof WriterFailed ? $e->why : 'odd');

            $e instanceof WriterFailed || throw $e;
        }
    }

    /** @param list<string> $files */
    private function finish(Turn $turn, Subject $what, array $files): void
    {
        $paths = [];
        try {
            foreach (array_slice($files, 0, $what->many()) as $file) {
                $paths[] = $this->keep($file, $what);
            }
            $paths = array_values(array_filter($paths));
            $paths === [] && throw new WriterFailed('away');
            $late = $this->settle($turn, $what, $paths);
        } catch (Throwable $e) {
            // The credits go back, so the pictures go too.
            array_walk($paths, fn (?string $path) => $path === null || $this->library->drop($path));

            throw $e;
        }
        $late && array_walk($paths, fn (string $path) => $this->library->drop($path));
    }

    /**
     * @param  list<string>  $paths
     * @return bool whether it came too late
     */
    private function settle(Turn $turn, Subject $what, array $paths): bool
    {
        return DB::transaction(function () use ($turn, $what, $paths): bool {
            // The clock may have given it up meanwhile. Then its credits are back and nobody waits for the pictures.
            $now = Turn::query()->lockForUpdate()->findOrFail($turn->id);
            if ($now->state !== 'working') {
                return true;
            }
            $now->update([
                'state' => 'done', 'ended_at' => now(), 'closed_at' => now(),
                'answer' => [['say' => $what->value, 'pictures' => array_map(intval(...), ShopPicture::query()->whereIn('path', $paths)->orderBy('id')->pluck('id')->all())]],
                // For fewer pictures less is paid.
                'used' => $this->credits->settle($turn->id, intdiv(self::price() * count($paths), $what->many())),
            ]);

            return false;
        });
    }

    /** @return string|null its path in the store */
    private function keep(string $file, Subject $what): ?string
    {
        $logo = $what === Subject::Logo;
        $cut = $logo ? Trim::around($file) : $file;
        $at = $cut === null ? false : tempnam(sys_get_temp_dir(), 'sign');
        if ($at === false) {
            return null;
        }
        try {
            file_put_contents($at, $cut);

            return $this->library->add(new UploadedFile($at, 'drawn', null, null, true), sign: $logo, whole: ! $logo)['path'] ?? null;
        } finally {
            unlink($at);
        }
    }

    /** @return array{credits: int, left: int, about: string, state: string|null, why: string|null, pictures: list<array{id: int, url: string}>}|null null when nothing is drawn here */
    public function view(Subject $what = Subject::Logo): ?array
    {
        if (! $this->maker->isThere()) {
            return null;
        }
        $last = self::recent($what)->first();
        $say = (string) ($last->answer[0]['say'] ?? '');

        return [
            'credits' => self::price(), 'left' => $this->credits->balance(), 'about' => (string) $last?->said, 'state' => $last?->state,
            'why' => str_starts_with($say, 'failed.') ? self::line($say === 'failed.busy' ? 'sign_busy_there' : str_replace('failed.', 'sign_', $say)) : null,
            'pictures' => array_values(ShopPicture::query()->whereIn('id', self::offered($what))->orderByDesc('id')->get()->map(fn (ShopPicture $one) => ['id' => $one->id, 'url' => PhotoStore::url($one->path, 480)])->all()),
        ];
    }

    private static function line(string $key): string
    {
        return __('seller.'.$key);
    }

    /** @return list<int> the pictures of the last times, to choose from */
    public static function offered(Subject $what = Subject::Logo): array
    {
        return array_values(self::recent($what)->where('state', 'done')->limit(self::TIMES)->get()->flatMap(fn (Turn $one) => array_map(intval(...), (array) ($one->answer[0]['pictures'] ?? [])))->all());
    }

    /** @return Builder<Turn> */
    private static function recent(Subject $what): Builder
    {
        return Turn::query()->where('way', $what)->where('created_at', '>', now()->subDays(self::DAYS))->orderByDesc('id');
    }
}
