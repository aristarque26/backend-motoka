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

Artisan::command('motoka:mail-check {--to= : Destination facultative du message de test}', function () {
    $issues = \App\Services\CodeMail::smtpIssues();
    if ($issues) {
        foreach ($issues as $issue) $this->error($issue);
        return 1;
    }
    $to = $this->option('to');
    if (!$to) {
        $this->info('Paramètres SMTP cohérents. Aucun envoi effectué.');
        return 0;
    }
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        $this->error('Adresse de test invalide.');
        return 1;
    }
    try {
        $sent = \Illuminate\Support\Facades\Mail::raw(
            'Test de livraison SMTP Motoka. Aucune action requise.',
            fn ($message) => $message->to($to)->subject('Motoka · Test SMTP')
        );
    } catch (\Throwable $exception) {
        $this->error('Échec SMTP. Vérifiez le réseau, le chiffrement, les identifiants et l’expéditeur.');
        return 1;
    }
    if (!$sent) {
        $this->error('Envoi interrompu.');
        return 1;
    }
    $this->info('Message accepté par le relais. Vérifiez sa réception.');
    return 0;
})->purpose('Contrôler la configuration SMTP sans afficher les identifiants');
