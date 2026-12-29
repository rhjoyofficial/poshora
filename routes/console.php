<?php

use App\Modules\Domains\Jobs\CheckOneDomain;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Schedule::call(function (): void {
    foreach (DB::select('select * from domains_due(100)') as $row) {
        CheckOneDomain::dispatch((int) $row->shop_id, (int) $row->id);
    }
})->name('check-domains')->everyMinute()->withoutOverlapping(5)->onOneServer();
