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

Artisan::command('motoka:push', function () {
    app(\App\Services\PushDelivery::class)->run();
})->everyMinute()->withoutOverlapping(10);

Artisan::command('abonnements:alertes', function () {
    \App\Services\Inbox::subscriptions();
})->dailyAt('08:00')->timezone('Africa/Lubumbashi')->withoutOverlapping();

Artisan::command('reservations:expirer', function () {
    $this->info(\App\Models\Passager::expireDue().' réservation(s) expirée(s).');
})->everyMinute()->withoutOverlapping(5);

Artisan::command('finances:retards', function () {
    \App\Services\DueLedger::reminders();
})->dailyAt('08:15')->timezone('Africa/Lubumbashi')->withoutOverlapping();
