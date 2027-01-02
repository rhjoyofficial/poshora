<?php

use App\Modules\AdMaking\Jobs\MakeAd;
use App\Modules\AdMaking\Making;
use App\Modules\Ads\Jobs\ReadSpend;
use App\Modules\Ads\Jobs\SendAdEvent;
use App\Modules\Balance\Jobs\TellOfBalance;
use App\Modules\Calls\Http\CallDoorController;
use App\Modules\Calls\Jobs\AskCall;
use App\Modules\Calls\Jobs\TakeSound;
use App\Modules\Calls\SoundStore;
use App\Modules\Catalogue\PhotoStore;
use App\Modules\Couriers\Jobs\AskParcel;
use App\Modules\Domains\Jobs\CheckOneDomain;
use App\Modules\Domains\Jobs\CloseOutside;
use App\Modules\Leaving\Jobs\ForgetShop;
use App\Modules\Leaving\Jobs\TellOwner;
use App\Modules\Messages\Enums\News;
use App\Modules\Messages\Jobs\TellBuyers;
use App\Modules\Names\Jobs\GetName;
use App\Modules\Names\Jobs\TellOfName;
use App\Modules\Payments\Actions\SettleTry;
use App\Modules\Payments\Jobs\AskBack;
use App\Modules\Payments\Jobs\AskTry;
use App\Modules\Plans\Jobs\WarnOfPlan;
use App\Modules\Plans\Ours;
use App\Modules\Returns\PrivatePhotos;
use App\Modules\Shops\Models\Shop;
use App\Modules\Watching\Alarm;
use App\Modules\Watching\Live;
use App\Modules\Watching\Look;
use App\Modules\Watching\Sweep;
use App\Modules\Watching\Watch;
use App\Modules\Woo\Jobs\ReadWoo;
use App\Modules\Woo\Models\WooShop;
use App\Support\Day;
use App\Support\Phone;
use App\Support\Tenancy\Tenant;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;

// First, and without a lock: this is what tells when something else hangs.
Schedule::call(fn (Watch $watch) => $watch->round())->name('watch')->everyMinute()->when(Watch::isOn(...));

Schedule::call(fn () => DB::select('select wake_imports()'))->name('wake-imports')->everyFiveMinutes()->onOneServer();

Schedule::call(fn () => DB::select('select forget_imports()'))->name('forget-imports')->dailyAt('04:00')->onOneServer();

// A checkout that was left is kept for two weeks, as the page promises.
Schedule::call(fn () => DB::select('select forget_unfinished_orders()'))->name('forget-unfinished-orders')->dailyAt('03:30')->onOneServer();

Schedule::call(fn () => DB::select('select forget_courier_messages()'))->name('forget-courier-messages')->dailyAt('03:40')->onOneServer();

Schedule::call(fn () => DB::select('select forget_pay_texts()'))->name('forget-pay-texts')->dailyAt('03:45')->onOneServer();

Schedule::call(fn () => DB::select('select forget_names()'))->name('forget-names')->dailyAt('03:35')->onOneServer();

Schedule::call(fn () => DB::select('select forget_old_bookings()'))->name('forget-old-bookings')->dailyAt('03:55')->onOneServer();

Schedule::call(fn () => DB::select('select give_up_messages()'))->name('give-up-messages')->everyFiveMinutes()->onOneServer();

Schedule::call(fn () => DB::select('select forget_messages()'))->name('forget-messages')->dailyAt('03:50')->onOneServer();

// What has been in a bin for thirty days. The rows go first: a photo without a row harms nobody, a row without its photo does.
Schedule::call(function (PhotoStore $photos): void {
    foreach (DB::select('select path from forget_binned(200) as path') as $row) {
        $photos->drop($row->path);
    }
})->name('empty-bins')->everyTenMinutes()->withoutOverlapping(10)->onOneServer();

Schedule::call(function (): void {
    foreach (DB::select('select * from parcels_due(200)') as $row) {
        AskParcel::dispatch((int) $row->shop_id, (int) $row->id);
    }
})->name('ask-couriers')->everyMinute()->withoutOverlapping(5)->onOneServer();

Schedule::call(function (): void {
    foreach (DB::select('select * from ad_events_due(500)') as $row) {
        SendAdEvent::dispatch((int) $row->shop_id, (int) $row->id);
    }
})->name('tell-ad-accounts')->everyMinute()->withoutOverlapping(5)->onOneServer();

Schedule::call(function (): void {
    foreach (DB::select('select * from spend_due(200)') as $row) {
        ReadSpend::dispatch((int) $row->shop_id, (int) $row->id);
    }
})->name('read-ad-spend')->everyFiveMinutes()->withoutOverlapping(5)->onOneServer();

// Ads that wait for their next try.
Schedule::call(function (): void {
    foreach (Making::isOffered() ? DB::select('select * from ads_to_make(200)') : [] as $row) {
        MakeAd::dispatch((int) $row->shop_id, (int) $row->id);
    }
})->name('make-ads')->everyMinute()->withoutOverlapping(5)->onOneServer();
Schedule::call(fn () => DB::select('select forget_ad_drafts()'))->name('forget-ad-drafts')->dailyAt('03:35')->onOneServer();

// What buyers hear by itself, one job for each shop and kind of news.
Schedule::call(function (): void {
    $told = [];
    foreach (DB::select('select * from news_to_tell(500, ?)', [now()->toIso8601String()]) as $row) {
        $told[(int) $row->shop_id][$row->news][] = (int) $row->order_id;
    }
    foreach ($told as $shop => $kinds) {
        foreach ($kinds as $news => $orders) {
            TellBuyers::dispatch($shop, News::from($news), $orders);
        }
    }
})->name('tell-buyers')->everyMinute()->withoutOverlapping(5)->onOneServer();

Schedule::call(function (): void {
    foreach (Ours::ready() ? DB::select('select * from wallets_to_tell()') : [] as $row) {
        TellOfBalance::dispatch((int) $row->shop_id, $row->how);
    }
})->name('tell-of-balance')->everyTenMinutes()->between('8:00', '22:00')->timezone('Asia/Dhaka')->onOneServer();

Schedule::call(fn () => DB::select('select forget_ad_events()'))->name('forget-ad-events')->hourlyAt(20)->onOneServer();

Schedule::call(function (): void {
    foreach (DB::select('select * from domains_due(100)') as $row) {
        CheckOneDomain::dispatch((int) $row->shop_id, (int) $row->id);
    }
})->name('check-domains')->everyMinute()->withoutOverlapping(5)->onOneServer();

// A name that is paid is got, and sent to its shop.
Schedule::call(function (): void {
    foreach (DB::select('select * from names_due(50)') as $row) {
        GetName::dispatch((int) $row->shop_id, (int) $row->id);
    }
})->name('get-names')->everyMinute()->withoutOverlapping(5)->onOneServer();

Schedule::call(function (): void {
    foreach (DB::select('select * from names_to_tell()') as $row) {
        TellOfName::dispatch((int) $row->shop_id, (int) $row->id, (int) $row->step);
    }
})->name('tell-of-names')->dailyAt('10:10')->timezone('Asia/Dhaka')->onOneServer();

// A payment without a clear answer is asked about until it has one.
Schedule::call(function (): void {
    foreach (DB::select('select * from payments_due(200)') as $row) {
        $row->try_id !== null ? AskTry::dispatch((int) $row->shop_id, (int) $row->try_id) : AskBack::dispatch((int) $row->shop_id, (int) $row->back_id);
    }
})->name('ask-payments')->everyMinute()->withoutOverlapping(5)->onOneServer();

// In the morning, when somebody reads it.
Schedule::call(function (): void {
    foreach (Ours::ready() ? DB::select('select shops_to_warn() as id') : [] as $shop) {
        WarnOfPlan::dispatch((int) $shop->id);
    }
})->name('warn-of-plans')->dailyAt('10:00')->timezone('Asia/Dhaka')->onOneServer();

Schedule::call(fn () => DB::select('select forget_old_pay_keys()'))->name('forget-old-pay-keys')->dailyAt('04:20')->onOneServer();

// Chats that were silent for half a year. Their pictures follow, also those of a chat that somebody cleared.
Schedule::call(fn () => DB::select('select forget_chats()'))->name('forget-chats')->dailyAt('04:10')->onOneServer();

Schedule::call(fn (PrivatePhotos $photos) => $photos->dropLost())->name('drop-lost-photos')->everyTenMinutes()->withoutOverlapping(10)->onOneServer();

// The rows say what is there. A file without a row, from work that broke, is found by its age.
Schedule::call(function (): void {
    DB::select('select forget_exports()');
    foreach (Storage::disk('exports')->allFiles() as $file) {
        Storage::disk('exports')->lastModified($file) > now()->subHours(25)->getTimestamp() || Storage::disk('exports')->delete($file);
    }
    // Sheets of a worker that was killed. The work itself has an end after 1000 seconds.
    foreach (Storage::disk('exports')->directories() as $folder) {
        $path = Storage::disk('exports')->path($folder);
        filemtime($path) > now()->subMinutes(30)->getTimestamp() || File::deleteDirectory($path);
    }
})->name('forget-exports')->hourlyAt(35)->onOneServer();

Schedule::call(function (): void {
    foreach (DB::select('select shops_to_remind() as id') as $shop) {
        TellOwner::dispatch((int) $shop->id, 'shop_closing');
    }
    foreach (DB::select('select shops_to_forget() as id') as $shop) {
        ForgetShop::dispatch((int) $shop->id);
    }
})->name('forget-shops')->dailyAt('11:00')->timezone('Asia/Dhaka')->onOneServer();

Schedule::call(function (PhotoStore $photos): void {
    foreach (DB::select('select forget_adds(500) as path') as $row) {
        $photos->drop($row->path);
    }
})->name('forget-adds')->hourlyAt(25)->onOneServer();
Schedule::call(fn () => DB::select('select forget_woo_asks()'))->name('forget-woo-asks')->hourlyAt(50)->onOneServer();
Schedule::call(function (): void {
    foreach (WooShop::isOffered() ? DB::select('select * from woo_due(200)') : [] as $row) {
        ReadWoo::dispatch((int) $row->shop_id, (int) $row->id);
    }
})->name('read-woo')->everyMinute()->withoutOverlapping(5)->onOneServer();

Schedule::call(fn () => DB::select('select end_free_credits()'))->name('end-free-credits')->dailyAt('03:40')->onOneServer();

Schedule::call(fn () => DB::select('select forget_old_calls()'))->name('forget-old-calls')->dailyAt('04:05')->onOneServer();
// The end of a call that was not told in time.
Schedule::call(function (): void {
    foreach (DB::select('select * from calls_to_ask()') as $row) {
        AskCall::dispatch((int) $row->shop_id, (int) $row->id);
    }
})->name('ask-calls')->everyMinute()->withoutOverlapping(5)->onOneServer();

Schedule::call(function (): void {
    foreach (DB::select('select * from sounds_to_take()') as $row) {
        TakeSound::dispatch((int) $row->shop_id, (int) $row->id);
    }
})->name('take-sounds')->everyMinute()->withoutOverlapping(5)->onOneServer();

Schedule::call(fn () => SoundStore::dropLost())->name('drop-lost-sounds')->everyTenMinutes()->withoutOverlapping(10)->onOneServer();

Schedule::call(fn () => DB::select('select wake_designs()'))->name('wake-designs')->everyMinute()->onOneServer();

// All steps back or none: a "no" from an older step must not leave half of the tables gone.
Artisan::command('tables:back {--sure : do not ask}', function (): int {
    $made = DB::connection('owner')->table('migrations');
    $last = (int) $made->clone()->max('batch');
    $names = $made->clone()->where('batch', $last)->orderBy('id')->pluck('migration')->all();
    if ($this->laravel->isProduction()) {
        // In the first batch are the people, the shops and everything they own.
        if ($last <= 1) {
            $this->error('These are the first tables, so everything would be gone. Nothing was changed.');

            return 1;
        }
        $this->line(implode(PHP_EOL, $names));
        if (! $this->option('sure') && ! $this->confirm('This is the live system. Take these tables back?')) {
            $this->line('Nothing was changed.');

            return 1;
        }
    }

    try {
        DB::connection('owner')->transaction(function (): void {
            if ($this->call('migrate:rollback', ['--database' => 'owner', '--force' => true]) !== 0) {
                throw new RuntimeException('The tables could not go back.');
            }
        });
    } catch (Throwable $e) {
        $this->error($e->getMessage());
        $this->line('Nothing was changed.');

        return 1;
    }

    return 0;
})->purpose('Take the last tables back, all of them or none');

// Only here: no page of the website can give a plan away.
Artisan::command('plan:give {shop : the address of the shop} {plan} {until : last day, like 2027-03-31}', function (): int {
    [$slug, $plan, $until] = array_map(fn (string $name): string => is_string($word = $this->argument($name)) ? $word : '', ['shop', 'plan', 'until']);
    $owner = DB::connection('owner');
    $id = $owner->table('shops')->where('slug', $slug)->value('id');
    if ($id === null || Day::start($until) === null || ! $owner->table('plans')->where('code', $plan)->where('price', '>', 0)->exists()) {
        $this->error('There is no such shop, plan or day.');

        return 1;
    }
    $now = $owner->table('shop_plans')->where('shop_id', $id)->first();
    if ($now !== null && $now->until_day >= now('Asia/Dhaka')->format('Y-m-d') && $owner->table('bills')->where('shop_id', $id)->where('state', 'paid')->whereNull('ended_on')->where('until_day', '>=', now('Asia/Dhaka')->format('Y-m-d'))->exists()) {
        $this->error("This shop has paid for $now->plan until $now->until_day. Give it something after that.");

        return 1;
    }
    $owner->table('shop_plans')->updateOrInsert(['shop_id' => $id], ['plan' => $plan, 'until_day' => $until, 'since' => now()]);
    $this->line("$slug has $plan until $until.");

    return 0;
})->purpose('Give a shop a plan for nothing');

// Only here as well. For a pilot shop, or to make something good.
Artisan::command('balance:give {shop : the address of the shop} {taka}', function (): int {
    [$slug, $taka] = array_map(fn (string $name): string => is_string($word = $this->argument($name)) ? $word : '', ['shop', 'taka']);
    $owner = DB::connection('owner');
    $id = $owner->table('shops')->where('slug', $slug)->whereNull('forgotten_at')->value('id');
    if ($id === null || preg_match('/^[1-9][0-9]{0,4}$/D', $taka) !== 1) {
        $this->error('There is no such shop, or this is no amount: whole taka, 99999 at most.');

        return 1;
    }
    $owner->select("select move_money(?, 'gift', ?)", [$id, (int) $taka * 100]);
    $this->line("$slug has BDT $taka more.");

    return 0;
})->purpose('Give a shop money for SMS and the chat');

Artisan::command('bills:look', function (): int {
    $rows = DB::connection('owner')->table('pay_tries as t')->join('shops as s', 's.id', '=', 't.shop_id')->whereNotNull('t.bill_id')
        ->where(fn ($some) => $some->where(fn ($one) => $one->where('t.state', 'unsure')->whereNull('t.next_ask_at'))->orWhere(fn ($one) => $one->where('t.state', 'paid')->whereNull('t.placed_at')))
        ->orderBy('t.id')->get(['t.id', 's.slug', 't.invoice', 't.payment_id', 't.amount', 't.state', 't.reason', 't.tried_at']);
    $this->table(['try', 'shop', 'invoice', 'bKash id', 'poisha', 'state', 'why', 'when'], $rows->map(fn (stdClass $row) => array_values((array) $row))->all());

    return 0;
})->purpose('Payments of bills that no machine could settle. Look for them in our bKash account');

Artisan::command('bills:ask {try}', function (Tenant $tenant, SettleTry $settle): int {
    $id = (int) (is_string($typed = $this->argument('try')) ? $typed : 0);
    $row = fn (): ?stdClass => DB::connection('owner')->table('pay_tries')->where('id', $id)->whereNotNull('bill_id')->first(['shop_id', 'state', 'placed_at']);
    $shop = Shop::query()->whereKey($row()?->shop_id)->first();
    if ($shop === null || ! $tenant->run($shop, fn () => $settle->again($id))) {
        $this->error('Nothing was asked: it is not a payment that waits for a person.');

        return 1;
    }
    AskTry::dispatchSync($shop->id, $id);
    $now = $row();
    $this->line("bKash was asked. The payment is now: $now?->state".($now?->placed_at === null ? '' : ', and the bill is paid').'.');

    return 0;
})->purpose('Ask bKash once more what became of a payment of a bill');

Artisan::command('bills:never {try}', function (Tenant $tenant, SettleTry $settle): int {
    $id = (int) (is_string($typed = $this->argument('try')) ? $typed : 0);
    $shop = Shop::query()->whereKey(DB::connection('owner')->table('pay_tries')->where('id', $id)->whereNotNull('bill_id')->value('shop_id'))->first();
    $done = $shop !== null && $tenant->run($shop, fn () => $settle->never($id));
    $this->line($done ? 'Written down as not paid. The shop can pay again.' : 'Nothing was changed: it is not a payment that waits for a person.');

    return $done ? 0 : 1;
})->purpose('A payment of a bill did not come, seen in our bKash account');

Artisan::command('names:look', function (): int {
    $rows = DB::connection('owner')->table('bought_names as n')->join('shops as s', 's.id', '=', 'n.shop_id')->where(fn ($some) => $some->where('n.state', 'waiting')->orWhereNotNull('n.renew_bill_id'))
        ->where('n.paid_at', '<', now()->subDay())->orderBy('n.id')->get(['n.id', 's.slug', 'n.name', DB::raw("case when n.renew_bill_id is null then 'name' else 'year' end as what"), 'n.tries', 'n.paid_at']);
    $this->table(['id', 'shop', 'name', 'paid for', 'tries', 'since'], $rows->map(fn (stdClass $row) => array_values((array) $row))->all());

    return 0;
})->purpose('Names that are paid for more than a day and not there. Look for them in our account at the seller of names');

Artisan::command('names:give-back {id}', function (): int {
    $id = (int) (is_string($typed = $this->argument('id')) ? $typed : 0);
    $row = fn (): ?stdClass => DB::connection('owner')->table('bought_names')->where('id', $id)->where('paid_at', '<', now()->subDay())->where(fn ($some) => $some->where('state', 'waiting')->orWhereNotNull('renew_bill_id'))->first(['shop_id', 'name', 'until_day']);
    $before = $row();
    $before === null || app()->call([new GetName((int) $before->shop_id, $id, true), 'handle']);
    $done = $before !== null && $row() === null;
    $got = $done && DB::connection('owner')->table('bought_names')->where('id', $id)->where('state', 'ours')->whereRaw('until_day is distinct from ?::date', [$before->until_day])->exists();
    $this->line(match (true) {
        $got => "The seller has $before->name for us after all. It is written down as got, and no money went back.",
        $done => "The money for $before->name is in the balance of the shop.",
        default => 'Nothing was changed: it is not on the list of names:look, or it is being worked on just now.',
    });

    return $done ? 0 : 1;
})->purpose('A name that was paid for is not in our account at the seller, seen there by a person');

// Only here: no page of the website can make somebody one of us.
Artisan::command('help:person {phone} {--off : take the right away}', function (): int {
    $phone = is_string($typed = $this->argument('phone')) ? Phone::normalise($typed) : null;
    $id = $phone === null ? null : DB::connection('owner')->table('users')->where('phone', $phone)->value('id');
    if ($id === null) {
        $this->error('Nobody has signed in with this phone number.');

        return 1;
    }

    $people = DB::connection('owner')->table('support_people');
    $this->option('off') ? $people->where('user_id', $id)->delete() : $people->insertOrIgnore(['user_id' => $id]);
    $this->option('off') || Log::alert('Somebody was given the right to answer sellers.');
    $this->line($this->option('off') ? 'This person no longer answers sellers.' : 'This person can answer sellers at /help-desk.');

    return 0;
})->purpose('Let a person answer sellers in the help chat, or stop it');

// Only here: each number is registered with the telephone company on papers.
Artisan::command('calls:line {shop : the address of the shop} {number}', function (): int {
    [$slug, $typed] = array_map(fn (string $name): string => is_string($word = $this->argument($name)) ? $word : '', ['shop', 'number']);
    $owner = DB::connection('owner');
    $number = CallDoorController::line($typed);
    $id = $owner->table('shops')->where('slug', $slug)->whereNull('forgotten_at')->value('id');
    if ($id === null || $number === null || $owner->table('call_lines')->where('number', $number)->orWhere('shop_id', $id)->exists()) {
        $this->error('There is no such shop, it has a number, the number is another shop\'s, or it is no number.');

        return 1;
    }
    $ring = $owner->table('shop_members')->where('shop_id', $id)->where('role', 'owner')->where('status', 'active')->limit(1)->pluck('id')->all();
    $owner->table('call_lines')->insert(['shop_id' => $id, 'number' => $number, 'ring' => json_encode($ring)]);
    $this->line("$slug can call and be called with $number. The owner is rung first.");

    return 0;
})->purpose('Give a shop the number that was registered for it');

Artisan::command('calls:look', function (): int {
    $rows = DB::connection('owner')->table('calls as c')->join('shops as s', 's.id', '=', 'c.shop_id')->where('c.state', 'unsure')->where('c.created_at', '>', now()->subDays(60))
        ->orderBy('c.id')->get(['c.id', 's.slug', 'c.key', 'c.way', 'c.created_at']);
    $this->table(['call', 'shop', 'our key', 'way', 'when'], $rows->map(fn (stdClass $row) => array_values((array) $row))->all());

    return 0;
})->purpose('Calls whose end was never told. The shop has its money back. Look for them on the bill of the telephone company');

Schedule::command('queue:prune-failed --hours=720')->dailyAt('04:30')->onOneServer();
Schedule::call(fn () => DB::select('select forget_old_photos()'))->name('forget-old-photos')->dailyAt('04:15')->onOneServer();

// What six tries did not close.
Schedule::call(function (): void {
    foreach (DB::table('names_to_close')->where('since', '<', now()->subDay())->limit(100)->get() as $one) {
        CloseOutside::dispatch($one->outside_id, $one->host);
    }
})->name('close-names')->dailyAt('04:25')->onOneServer();

// In the background, because it reads every table.
Schedule::command('files:sweep --delete')->weeklyOn(6, '02:10')->timezone('Asia/Dhaka')->runInBackground()->onOneServer();

Artisan::command('files:sweep {--delete : not only count} {--sure : also when it is a great part of all}', function (Sweep $sweep): int {
    $rows = array_map(fn (string $disk) => [$disk, ...array_values(array_map(fn (int|bool $one) => is_bool($one) ? ($one ? 'yes' : 'no') : $one, $sweep->disk($disk, (bool) $this->option('delete'), (bool) $this->option('sure'))))], Sweep::DISKS);
    $this->table(['where', 'older than a week', 'of no use', 'files deleted', 'stopped'], $rows);

    return in_array('yes', array_column($rows, 4), true) ? 1 : 0;
})->purpose('Photos and sounds that no row speaks of. Only counts them without --delete');

Artisan::command('watch:look', function (Look $look): int {
    $this->table(['what', 'text', 'also at night'], array_map(fn ($one) => [$one->name, $one->text, $one->urgent ? 'yes' : 'no'], $look->all()));
    Watch::isOn() || $this->warn('The watch is off here (WATCH), so nobody is told.');

    return 0;
})->purpose('What is wrong just now, or waits for one of us');

// After each change of a phone or a server: an alarm that was never heard is only a hope.
// The release asks this before it switches over.
Artisan::command('live:check', function (): int {
    array_map(fn (string $note) => $this->line("To know: $note."), Live::notes());
    array_map(fn (string $fault) => $this->error("Put right: $fault."), $faults = Live::faults());
    $faults === [] && $this->info('The settings are fit for a live server.');

    return $faults === [] ? 0 : 1;
})->purpose('Look at the settings of a live server');

Artisan::command('watch:try', function (Alarm $alarm): int {
    $done = $alarm->send('This is only a try of the alarm.');
    $this->line($done ? 'Sent. Look whether it came to every phone and to the mail.' : 'It could not be sent to anybody. See WATCH_PHONES, WATCH_MAIL and the log.');

    return $done ? 0 : 1;
})->purpose('Send a try alarm to all of our people');
