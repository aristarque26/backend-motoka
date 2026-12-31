<?php

namespace App\Services;

final class CodeMail
{
    public static function ensureAvailable(): void
    {
        if (!app()->isProduction()) {
            return;
        }

        abort_unless(self::canDeliver(config('mail.default')), 503, 'Envoi des e-mails indisponible.');
    }

    private static function canDeliver(?string $name, array $seen = []): bool
    {
        if (!$name || isset($seen[$name])) return false;
        $seen[$name] = true;
        $mailer = config("mail.mailers.$name");
        $transport = $mailer['transport'] ?? null;
        if (!$transport || in_array($transport, ['log', 'array'], true)) return false;
        if (in_array($transport, ['failover','roundrobin'], true)) {
            if (empty($mailer['mailers'])) return false;
            foreach ($mailer['mailers'] as $child) {
                if (!self::canDeliver($child, $seen)) return false;
            }
        }
        return true;
    }

    /** Check the explicit SMTP configuration without revealing credentials. */
    public static function smtpIssues(): array
    {
        $smtp = config('mail.mailers.smtp');
        $issues = [];
        if (config('mail.default') !== 'smtp') {
            $issues[] = 'Sélectionnez MAIL_MAILER=smtp.';
        }
        if (!empty($smtp['url'])) {
            $issues[] = 'MAIL_URL est définie. Ce contrôle ne vérifie que les paramètres SMTP séparés.';
        }
        if (!filled($smtp['host'] ?? null)) {
            $issues[] = 'Renseignez MAIL_HOST.';
        }
        $port = filter_var($smtp['port'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>65535]]);
        if (!$port) {
            $issues[] = 'Vérifiez MAIL_PORT.';
        }
        $scheme = $smtp['scheme'] ?? ($port === 465 ? 'smtps' : 'smtp');
        if (!in_array($scheme, ['smtp','smtps'], true) || ($port === 465 && $scheme !== 'smtps')) {
            $issues[] = 'Vérifiez MAIL_SCHEME (smtp pour STARTTLS, smtps pour TLS implicite).';
        }
        if ($scheme === 'smtp' && !filter_var($smtp['require_tls'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $issues[] = 'Activez MAIL_REQUIRE_TLS pour le relais SMTP.';
        }
        if (filled($smtp['username'] ?? null) !== filled($smtp['password'] ?? null)) {
            $issues[] = 'Vérifiez la paire MAIL_USERNAME et MAIL_PASSWORD.';
        }
        $from = config('mail.from.address');
        if (!filter_var($from, FILTER_VALIDATE_EMAIL) || str_ends_with(strtolower($from), '@example.com')) {
            $issues[] = 'Renseignez une adresse MAIL_FROM_ADDRESS autorisée.';
        }
        if (($smtp['timeout'] ?? 0) < 1) {
            $issues[] = 'MAIL_TIMEOUT doit être positif.';
        }
        return $issues;
    }
}
