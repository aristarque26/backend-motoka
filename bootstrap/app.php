<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use App\Http\Middleware\CheckRole;

use Illuminate\Foundation\Bootstrap\RegisterProviders;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'role' => CheckRole::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();

// shipping-tracker emits a newline while merging its config. Keep provider
// whitespace out of HTTP bodies (notably PDF and ZIP) without buffering responses.
$app->beforeBootstrapping(RegisterProviders::class, static function () {
    ob_start();
});
$app->afterBootstrapping(RegisterProviders::class, static function () {
    $output = ob_get_clean();
    if (trim($output) !== '') {
        echo $output;
    }
});

return $app;
