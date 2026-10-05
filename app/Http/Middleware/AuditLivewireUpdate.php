<?php

namespace App\Http\Middleware;

use App\Models\DashboardAudit;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Records each Livewire round trip: which component, which methods, which properties changed.
 */
class AuditLivewireUpdate
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && ($user->disabled_at !== null || AuditDashboardAccess::tooOld($request))) {
            auth()->logout();
            abort(401);
        }

        foreach ((array) $request->input('components', []) as $component) {
            $snapshot = json_decode((string) ($component['snapshot'] ?? ''), true);
            $name = is_array($snapshot) ? ($snapshot['memo']['name'] ?? 'unknown') : 'unknown';
            $calls = array_map(fn (array $c): string => (string) ($c['method'] ?? ''), (array) ($component['calls'] ?? []));
            $params = array_map(fn (array $c): string => self::brief($c['params'] ?? []), (array) ($component['calls'] ?? []));
            $updates = [];
            foreach ((array) ($component['updates'] ?? []) as $property => $value) {
                $updates[(string) $property] = is_scalar($value) ? mb_substr((string) $value, 0, 100) : '[complex]';
            }

            // Only a pure poll (a refresh with nothing changed) is skipped, to keep the log readable.
            // A refresh that also changes a property is logged like any other action.
            if ($updates === [] && ($calls === [] || $calls === ['$refresh'])) {
                continue;
            }

            DashboardAudit::record('livewire', (string) $name, array_filter(['calls' => $calls, 'params' => array_filter($params), 'updates' => $updates]), $user?->getKey(), $request);
        }

        return $next($request);
    }

    /**
     * Call arguments, shortened: scalars up to 100 characters, anything else summarized.
     */
    private static function brief(mixed $params): string
    {
        $parts = [];
        foreach (array_slice((array) $params, 0, 5) as $p) {
            $parts[] = is_scalar($p) || $p === null ? mb_substr(var_export($p, true), 0, 100) : '['.gettype($p).']';
        }

        return implode(', ', $parts);
    }
}
