<?php

namespace App\Http\Middleware;

use App\Models\DashboardAudit;
use App\Support\Value;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Records every signed-in page view in dashboard_audit. Also refuses disabled users.
 */
class AuditDashboardAccess
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && ($user->disabled_at !== null || self::tooOld($request))) {
            auth()->logout();
            $request->session()->invalidate();

            return redirect()->route('login');
        }

        $response = $next($request);

        if ($user !== null && $request->isMethod('GET')) {
            DashboardAudit::record('view', '/'.ltrim($request->path(), '/'), $request->query() === [] ? [] : ['query' => $request->query()], $user->id, $request);
        }

        return $response;
    }

    /**
     * True when this sign-in is older than the absolute limit. A session without a start time
     * (signed in before the limit existed) is stamped now.
     */
    public static function tooOld(Request $request): bool
    {
        $started = $request->session()->get('rollcall.authenticated_at');
        if (! is_int($started)) {
            $request->session()->put('rollcall.authenticated_at', now()->getTimestamp());

            return false;
        }

        return now()->getTimestamp() - $started > Value::int(config('rollcall.absolute_session_hours')) * 3600;
    }
}
