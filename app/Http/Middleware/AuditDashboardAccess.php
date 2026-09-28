<?php

namespace App\Http\Middleware;

use App\Models\DashboardAudit;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Records every signed-in page view in dashboard_audit. Also refuses disabled users.
 */
class AuditDashboardAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && $user->disabled_at !== null) {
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
}
