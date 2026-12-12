<?php

namespace App\Http\Middleware;

use App\Models\DashboardAudit;
use App\Models\User;
use App\Support\Value;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Records every signed-in page view in dashboard_audit. Also ends a sign-in whose user is disabled, that is
 * too old or idle, or that began before the user's authenticator was replaced.
 */
class AuditDashboardAccess
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && self::ends($request, $user, true)) {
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
     * True when this sign-in has to end before the request runs: the user is disabled, the sign-in is
     * past its absolute limit, the authenticator it used was replaced, or the person has been idle.
     * $active says whether the request is a real action (see idle()).
     */
    public static function ends(Request $request, User $user, bool $active): bool
    {
        return $user->disabled_at !== null || self::tooOld($request) || self::replaced($request, $user) || self::idle($request, $active);
    }

    /**
     * True when the user's authenticator was set after this sign-in began: `rollcall:user-totp`
     * issued a new secret, so every sign-in made before it ends, a Microsoft sign-in included. Read after tooOld(),
     * which stamps a sign-in that has no start time.
     */
    private static function replaced(Request $request, User $user): bool
    {
        $started = $request->session()->get('rollcall.authenticated_at');

        return is_int($started) && $user->totp_confirmed_at !== null && $started < $user->totp_confirmed_at->getTimestamp();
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

    /**
     * True when the person has done nothing for longer than the session lifetime. A dashboard poll
     * keeps the session itself alive, so the last real action is kept apart: a page view or a
     * Livewire request that is more than polls ($active) moves it, and a poll does not. A session
     * without one is stamped now.
     */
    public static function idle(Request $request, bool $active): bool
    {
        $now = now()->getTimestamp();
        $last = $request->session()->get('rollcall.active_at');
        if (is_int($last) && $now - $last > Value::int(config('session.lifetime')) * 60) {
            return true;
        }

        if ($active || ! is_int($last)) {
            $request->session()->put('rollcall.active_at', $now);
        }

        return false;
    }
}
