<?php

namespace App\Http\Middleware;

use App\Models\DashboardAudit;
use App\Support\Value;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Records each Livewire round trip: which component, which methods, which properties changed.
 */
class AuditLivewireUpdate
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && ($user->disabled_at !== null || AuditDashboardAccess::tooOld($request))) {
            auth()->logout();
            abort(401);
        }

        foreach ((array) $request->input('components', []) as $component) {
            // The client sends this. A component that is not an array reads as one with none of these keys.
            // As above, reading a key of anything else also gives nothing.
            // @pest-mutate-ignore: RemoveArrayCast
            $component = (array) $component;
            // The name reads the same from an object as from an array, and a default that is not JSON is no snapshot.
            // @pest-mutate-ignore: TrueToFalse, EmptyStringToNotEmpty
            $snapshot = json_decode(Value::string($component['snapshot'] ?? ''), true);
            $name = data_get($snapshot, 'memo.name') ?? 'unknown';
            $called = array_map(Value::array(...), (array) ($component['calls'] ?? []));
            $calls = array_map(fn (array $c): string => Value::string($c['method'] ?? ''), $called);
            $params = array_map(fn (array $c): string => self::brief($c['params'] ?? []), $called);
            $updates = [];
            foreach ((array) ($component['updates'] ?? []) as $property => $value) {
                // The array key is the same with or without the cast.
                // @pest-mutate-ignore: RemoveStringCast
                $key = (string) $property;
                // mb_substr reads any scalar as that string; the cast is for the type.
                // @pest-mutate-ignore: RemoveStringCast
                $updates[$key] = is_scalar($value) ? mb_substr((string) $value, 0, 100) : '[complex]';
            }

            // Only a pure poll (a refresh with nothing changed) is skipped, to keep the log readable.
            // A refresh that also changes a property is logged like any other action.
            if ($updates === [] && ($calls === [] || $calls === ['$refresh'])) {
                continue;
            }

            DashboardAudit::record('livewire', Value::string($name), array_filter(['calls' => $calls, 'params' => array_filter($params), 'updates' => $updates]), $user === null ? null : Value::int($user->getKey()), $request);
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
