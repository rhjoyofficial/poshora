<?php

use App\Modules\Ads\Jobs\ReadSpend;
use App\Modules\Ads\Jobs\SendAdEvent;
use App\Modules\Catalogue\PhotoStore;
use App\Modules\Couriers\Jobs\AskParcel;
use App\Modules\Domains\Jobs\CheckOneDomain;
use App\Modules\Payments\Jobs\AskBack;
use App\Modules\Payments\Jobs\AskTry;
use App\Modules\Returns\PrivatePhotos;
use App\Support\Phone;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Schedule::call(fn () => DB::select('select wake_imports()'))->name('wake-imports')->everyFiveMinutes()->onOneServer();

Schedule::call(fn () => DB::select('select forget_imports()'))->name('forget-imports')->dailyAt('04:00')->onOneServer();

// A checkout that was left is kept for two weeks, as the page promises.
Schedule::call(fn () => DB::select('select forget_unfinished_orders()'))->name('forget-unfinished-orders')->dailyAt('03:30')->onOneServer();

Schedule::call(fn () => DB::select('select forget_courier_messages()'))->name('forget-courier-messages')->dailyAt('03:40')->onOneServer();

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

Schedule::call(fn () => DB::select('select forget_ad_events()'))->name('forget-ad-events')->hourlyAt(20)->onOneServer();

Schedule::call(function (): void {
    foreach (DB::select('select * from domains_due(100)') as $row) {
        CheckOneDomain::dispatch((int) $row->shop_id, (int) $row->id);
    }
})->name('check-domains')->everyMinute()->withoutOverlapping(5)->onOneServer();

// A payment without a clear answer is asked about until it has one.
Schedule::call(function (): void {
    foreach (DB::select('select * from payments_due(200)') as $row) {
        $row->try_id !== null ? AskTry::dispatch((int) $row->shop_id, (int) $row->try_id) : AskBack::dispatch((int) $row->shop_id, (int) $row->back_id);
    }
})->name('ask-payments')->everyMinute()->withoutOverlapping(5)->onOneServer();

Schedule::call(fn () => DB::select('select forget_old_pay_keys()'))->name('forget-old-pay-keys')->dailyAt('04:20')->onOneServer();

// Chats that were silent for half a year. Their pictures follow, also those of a chat that somebody cleared.
Schedule::call(fn () => DB::select('select forget_chats()'))->name('forget-chats')->dailyAt('04:10')->onOneServer();

Schedule::call(fn (PrivatePhotos $photos) => $photos->dropLost())->name('drop-lost-photos')->everyTenMinutes()->withoutOverlapping(10)->onOneServer();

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
    $this->line($this->option('off') ? 'This person no longer answers sellers.' : 'This person can answer sellers at /help-desk.');

    return 0;
})->purpose('Let a person answer sellers in the help chat, or stop it');
