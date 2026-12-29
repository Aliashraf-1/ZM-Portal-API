<?php

use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\ForceJsonApiResponse;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'admin' => EnsureAdmin::class,
        ]);
        $middleware->prepend(ForceJsonApiResponse::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Browser fetches and third-party clients do not always send Accept: application/json.
        // Keep every /api response machine-readable, including validation and auth errors.
        $exceptions->shouldRenderJsonWhen(function (Request $request, Throwable $exception): bool {
            return $request->is('api/*') || $request->expectsJson();
        });
    })
    ->create();

// The production environment file lives outside the web root (in the site directory
// above public_html) so APP_KEY and database credentials are never served to visitors.
// Keep the existing Hostinger location when present, while allowing a normal
// project-local .env for development. Tests override this path before booting.
if (is_file(dirname(__DIR__, 2).'/.env')) {
    $app->useEnvironmentPath(dirname(__DIR__, 2));
}

return $app;
