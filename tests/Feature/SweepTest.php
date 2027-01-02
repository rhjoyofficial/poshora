<?php

namespace Tests\Feature;

use App\Modules\Catalogue\Models\Product;
use App\Modules\Domains\Contracts\DomainHost;
use App\Modules\Domains\Jobs\CloseOutside;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Watching\Fault;
use App\Modules\Watching\Look;
use App\Modules\Watching\Sweep;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\PlanCase;

class SweepTest extends PlanCase
{
    /** @var list<string> */
    protected array $connectionsToTransact = ['owner'];

    protected function rights(): void
    {
        config(['database.default' => 'owner', 'poshora.watch.disk' => 101]);
        array_map(fn (string $disk) => Storage::fake($disk), Sweep::DISKS);
    }

    /** @param list<string> $ends */
    private function file(string $disk, array $ends, int $days = 8, int $signs = 32): string
    {
        $name = Str::lower(Str::random($signs));
        foreach ($ends as $end) {
            Storage::disk($disk)->put($name.$end, 'x');
            touch(Storage::disk($disk)->path($name.$end), now()->subDays($days)->getTimestamp());
        }

        return $name;
    }

    private const PHOTO = ['-1200.webp', '-800.webp', '-480.webp', '-320.webp'];

    public function test_only_old_files_that_no_row_speaks_of_go(): void
    {
        $lost = $this->file('photos', [...self::PHOTO, '-icon.png']);
        $young = $this->file('photos', self::PHOTO, days: 6);
        $half = $this->file('photos', ['-1200.webp']);
        Storage::disk('photos')->put("$half-800.webp", 'x');
        touch(Storage::disk('photos')->path("$half-800.webp"), now()->getTimestamp());
        $ofProduct = $this->file('photos', self::PHOTO);
        $inDesign = $this->file('photos', self::PHOTO);
        $ofBuyer = $this->file('private_photos', ['.webp'], signs: 40);
        $lostBuyer = $this->file('private_photos', ['.webp'], signs: 40);
        $lostCall = $this->file('call_sounds', ['.mp3'], signs: 40);
        Storage::disk('photos')->put('.gitignore', '*');
        Storage::disk('photos')->put('logo-of-ours.webp', 'x');
        array_map(fn (string $one) => touch(Storage::disk('photos')->path($one), now()->subYear()->getTimestamp()), ['.gitignore', 'logo-of-ours.webp']);

        Product::query()->firstOrFail()->photos()->create(['path' => $ofProduct, 'width' => 10, 'height' => 10, 'position' => 1]);
        // Deep in a design, and in a list.
        ShopFront::mine()->update(['sections' => [['kind' => 'text', 'photo' => ['path' => $inDesign, 'width' => 1, 'height' => 1]]]]);
        DB::table('lost_photos')->insert(['name' => $ofBuyer]);

        $this->assertSame(0, Artisan::call('files:sweep'));
        $this->assertCount(21, Storage::disk('photos')->allFiles(), 'without --delete it only counts');

        $this->assertSame(['old' => 3, 'unused' => 1, 'files' => 5, 'stopped' => false], app(Sweep::class)->disk('photos', true));
        $left = implode(' ', Storage::disk('photos')->allFiles());
        foreach ([$young, $half, $ofProduct, $inDesign, '.gitignore', 'logo-of-ours.webp'] as $one) {
            $this->assertStringContainsString($one, $left);
        }
        $this->assertStringNotContainsString($lost, $left);

        $this->assertSame(0, Artisan::call('files:sweep', ['--delete' => true]));
        $this->assertSame(["$ofBuyer.webp"], Storage::disk('private_photos')->allFiles());
        Storage::disk('private_photos')->assertMissing("$lostBuyer.webp");
        Storage::disk('call_sounds')->assertMissing("$lostCall.mp3");
    }

    public function test_the_history_does_not_keep_a_photo(): void
    {
        $name = $this->file('photos', self::PHOTO);
        DB::table('audit_entries')->insert(['shop_id' => $this->shop->id, 'user_id' => $this->owner->id, 'action' => 'shop.details', 'before' => json_encode(['logo' => $name])]);
        $this->assertSame(1, app(Sweep::class)->disk('photos', false)['unused']);
    }

    public function test_a_great_part_of_all_is_not_deleted_without_a_person(): void
    {
        for ($i = 0; $i < 51; $i++) {
            $this->file('private_photos', ['.webp'], signs: 40);
        }
        $said = '';
        Log::listen(function ($one) use (&$said): void {
            $said .= "$one->level $one->message";
        });
        $this->assertSame(1, Artisan::call('files:sweep', ['--delete' => true]));
        $this->assertCount(51, Storage::disk('private_photos')->allFiles());
        $this->assertStringContainsString('critical The sweep of private_photos found 51 of 51 files unneeded and stopped', $said);
        $this->assertSame(0, Artisan::call('files:sweep', ['--delete' => true, '--sure' => true]));
        $this->assertSame([], Storage::disk('private_photos')->allFiles());
    }

    public function test_an_empty_place_is_no_problem(): void
    {
        $this->assertSame(['old' => 0, 'unused' => 0, 'files' => 0, 'stopped' => false], app(Sweep::class)->disk('photos', true));
    }

    public function test_photos_of_parcels_and_talks_with_us_go_after_a_year(): void
    {
        $order = $this->written();
        [$old, $new, $shown] = [Str::lower(Str::random(40)), Str::lower(Str::random(40)), Str::lower(Str::random(40))];
        DB::table('return_photos')->insert([['shop_id' => $this->shop->id, 'order_id' => $order->id, 'name' => $old], ['shop_id' => $this->shop->id, 'order_id' => $order->id, 'name' => $new]]);
        foreach ([['body' => 'It is broken', 'photo' => $shown], ['body' => 'And how do I print?', 'photo' => null], ['body' => 'Thank you', 'photo' => null]] as $one) {
            DB::table('help_messages')->insert($one + ['shop_id' => $this->shop->id, 'from_us' => false, 'user_id' => $this->owner->id]);
        }
        DB::update("update return_photos set created_at = now() - interval '366 days' where name = ?", [$old]);
        DB::statement('alter table help_messages disable trigger mark');
        DB::update("update help_messages set created_at = now() - interval '366 days' where body <> 'Thank you'");
        DB::statement('alter table help_messages enable trigger mark');

        DB::select('select forget_old_photos()');
        $this->assertSame([$new], DB::table('return_photos')->pluck('name')->all());
        $this->assertSame(['Thank you'], DB::table('help_messages')->pluck('body')->all());
        $this->assertEqualsCanonicalizing([$old, $shown], DB::table('lost_photos')->pluck('name')->all());
    }

    public function test_a_name_that_could_not_be_closed_is_kept_in_mind_until_it_is(): void
    {
        $outside = new class implements DomainHost
        {
            public bool $down = true;

            /** @var list<string> */
            public array $closed = [];

            public function open(string $host): string
            {
                return 'x';
            }

            public function find(string $host): ?string
            {
                return null;
            }

            public function isReady(string $id): ?bool
            {
                return null;
            }

            public function close(string $id): void
            {
                $this->down ? throw new RuntimeException('away') : $this->closed[] = $id;
            }
        };
        $this->app->instance(DomainHost::class, $outside);
        CloseOutside::soon('abc', 'www.amardokan.com');
        CloseOutside::soon(null, 'www.never-open.com');
        $work = fn (?string $id, string $host) => rescue(fn () => app()->call([new CloseOutside($id, $host), 'handle']), report: false);
        $work('abc', 'www.amardokan.com');
        $work(null, 'www.never-open.com');
        $this->assertSame(['www.amardokan.com'], DB::table('names_to_close')->pluck('host')->all());
        $seen = fn () => array_map(fn (Fault $one) => $one->name, app(Look::class)->all());
        $this->assertSame([], $seen());
        $this->travel(4)->days();
        $this->assertSame(['names'], $seen());

        $outside->down = false;
        $work('abc', 'www.amardokan.com');
        $this->assertSame([['abc'], 0, []], [$outside->closed, DB::table('names_to_close')->count(), $seen()]);
    }
}
