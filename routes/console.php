<?php

use App\Modules\Ads\Jobs\SendAdEvent;
use App\Modules\Couriers\Jobs\AskParcel;
use App\Modules\Domains\Jobs\CheckOneDomain;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Schedule::call(fn () => DB::select('select wake_imports()'))->name('wake-imports')->everyFiveMinutes()->onOneServer();

Schedule::call(fn () => DB::select('select forget_imports()'))->name('forget-imports')->dailyAt('04:00')->onOneServer();

// A checkout that was left is kept for two weeks, as the page promises.
Schedule::call(fn () => DB::select('select forget_unfinished_orders()'))->name('forget-unfinished-orders')->dailyAt('03:30')->onOneServer();

Schedule::call(fn () => DB::select('select forget_courier_messages()'))->name('forget-courier-messages')->dailyAt('03:40')->onOneServer();

Schedule::call(fn () => DB::select('select give_up_messages()'))->name('give-up-messages')->everyFiveMinutes()->onOneServer();

Schedule::call(fn () => DB::select('select forget_messages()'))->name('forget-messages')->dailyAt('03:50')->onOneServer();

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

Schedule::call(fn () => DB::select('select forget_ad_events()'))->name('forget-ad-events')->hourlyAt(20)->onOneServer();

Schedule::call(function (): void {
    foreach (DB::select('select * from domains_due(100)') as $row) {
        CheckOneDomain::dispatch((int) $row->shop_id, (int) $row->id);
    }
})->name('check-domains')->everyMinute()->withoutOverlapping(5)->onOneServer();
