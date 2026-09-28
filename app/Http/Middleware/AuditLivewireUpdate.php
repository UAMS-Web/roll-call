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

        if ($user !== null && $user->disabled_at !== null) {
            abort(403);
        }

        foreach ((array) $request->input('components', []) as $component) {
            $snapshot = json_decode((string) ($component['snapshot'] ?? ''), true);
            $name = is_array($snapshot) ? ($snapshot['memo']['name'] ?? 'unknown') : 'unknown';
            $calls = array_map(fn ($c) => (string) ($c['method'] ?? ''), (array) ($component['calls'] ?? []));
            $updates = [];
            foreach ((array) ($component['updates'] ?? []) as $property => $value) {
                $updates[(string) $property] = is_scalar($value) ? mb_substr((string) $value, 0, 100) : '[complex]';
            }

            // Polling refreshes carry no calls and no updates; skip them to keep the log readable.
            if ($calls === ['$refresh'] || ($calls === [] && $updates === [])) {
                continue;
            }

            DashboardAudit::record('livewire', (string) $name, array_filter(['calls' => $calls, 'updates' => $updates]), $user?->getKey(), $request);
        }

        return $next($request);
    }
}
