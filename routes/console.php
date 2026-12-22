<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

\Illuminate\Support\Facades\Schedule::call(fn () =>
    \Illuminate\Support\Facades\DB::table('trip_positions')->where('created_at', '<', now()->subDay())->delete()
)->name('positions:purge')->hourly();

Artisan::command('vehicules:alertes', function () {
    \App\Services\VehicleAlerts::scan();
})->hourly()->withoutOverlapping();
