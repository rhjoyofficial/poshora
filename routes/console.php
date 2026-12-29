<?php

use App\Modules\Domains\Jobs\CheckOneDomain;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

// A checkout that was left is kept for two weeks, as the page promises.
Schedule::call(fn () => DB::select('select forget_unfinished_orders()'))->name('forget-unfinished-orders')->dailyAt('03:30')->onOneServer();

Schedule::call(function (): void {
    foreach (DB::select('select * from domains_due(100)') as $row) {
        CheckOneDomain::dispatch((int) $row->shop_id, (int) $row->id);
    }
})->name('check-domains')->everyMinute()->withoutOverlapping(5)->onOneServer();
