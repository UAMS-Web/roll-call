<?php

namespace App\Http\Middleware;

use App\Models\DashboardAudit;
use App\Support\Value;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Records each Livewire round trip: which component, which methods, which properties changed.
 */
class AuditLivewireUpdate
{
    // A constant has no line the coverage driver records; SecurityRegressionTest asserts the value.
    // @pest-mutate-ignore: DecrementInteger, IncrementInteger
    public const POLL_SECONDS = 600;

    /**
     * The components whose view polls (`wire:poll`). A pure poll from one of them is recorded once every
     * POLL_SECONDS per user and page, to keep the log readable; a refresh of any other component is
     * not a poll, so it is recorded every time.
     *
     * @return list<string>
     */
    public static function polling(): array
    {
        return ['active-now', 'alerts', 'currently-logged-in', 'failed-logins', 'multiple-ips', 'site-health', 'site-page'];
    }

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
            // A default that is not JSON is no snapshot, as an empty string is not.
            // @pest-mutate-ignore: EmptyStringToNotEmpty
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

            // A refresh with nothing changed shows the record again, so it is logged: a saved snapshot sent
            // back later shows current data. Only a polling component's polls are thinned out.
            $poll = $updates === [] && ($calls === [] || $calls === ['$refresh']) && in_array($name, self::polling(), true);
            // The page the component belongs to (people/7, sites/3): the request path is always /livewire/update,
            // so without it a row could not say whose record was shown. Livewire refuses a snapshot whose path
            // was changed, so a stored path is the one rendered, or the request showed nothing.
            $memoPath = data_get($snapshot, 'memo.path');
            $path = is_string($memoPath) ? mb_substr($memoPath, 0, 255) : '';
            // Hashed, so a long path cannot overflow a cache key column.
            if ($poll && ! Cache::add('rollcall:poll-audit:'.Value::string($user?->getKey()).':'.$name.':'.sha1($path), true, self::POLL_SECONDS)) {
                continue;
            }

            DashboardAudit::record('livewire', Value::string($name), array_filter(['calls' => $calls, 'params' => array_filter($params), 'updates' => $updates, 'path' => $path]), $user === null ? null : Value::int($user->getKey()), $request);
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
