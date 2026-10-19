<?php

declare(strict_types=1);

use App\Http\Middleware\ApplyScope;
use App\Http\Middleware\AuditDashboardAccess;
use App\Http\Middleware\RestrictDashboardNetwork;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo('/login');
        // Dashboard and sign-in pages only from allowed networks; the agent API is not in this group.
        $middleware->web(prepend: [RestrictDashboardNetwork::class]);
        $middleware->alias([
            'audit' => AuditDashboardAccess::class,
            'scope' => ApplyScope::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Agents get JSON with a status word and nothing from their own request.
        $exceptions->shouldRenderJsonWhen(fn (Request $request): bool => $request->is('api/*') || $request->expectsJson());
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            $status = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500;
            $word = match ($status) {
                401 => 'unauthorized',
                404 => 'not_found',
                405 => 'method_not_allowed',
                413 => 'too_large',
                429 => 'rate_limited',
                default => $status >= 500 ? 'error' : 'rejected',
            };

            return response()->json(['status' => $word], $status);
        });
    })->create();
