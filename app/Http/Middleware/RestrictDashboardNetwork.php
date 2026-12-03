<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps the dashboard and sign-in pages to the networks in ROLLCALL_DASHBOARD_ALLOWED_CIDRS (for
 * example campus and VPN). Applied to the web middleware group only, so agents can still reach
 * /api/v1 from anywhere. An empty list allows every address.
 */
class RestrictDashboardNetwork
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $allowed = (array) config('rollcall.dashboard_allowed_cidrs');

        if ($allowed !== [] && ! IpUtils::checkIp((string) $request->ip(), $allowed)) {
            abort(403, 'Roll Call is only available from the UAMS network.');
        }

        return $next($request);
    }
}
