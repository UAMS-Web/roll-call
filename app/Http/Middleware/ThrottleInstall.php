<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

/**
 * The per-install ingest limit, run after the signature check.
 *
 * Laravel sorts ThrottleRequests ahead of other route middleware, so `throttle:rollcall-ingest` named after
 * VerifyInstallSignature still ran before it, keyed by address. This class is not in the priority list, so it
 * stays where the route puts it, and only signed requests spend an install's allowance.
 */
class ThrottleInstall
{
    public function __construct(private readonly ThrottleRequests $throttle) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        return $this->throttle->handle($request, $next, 'rollcall-ingest');
    }
}
