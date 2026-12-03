<?php

namespace App\Support;

use App\Models\Install;
use App\Models\Session;
use App\Models\Signal;

/**
 * Totals for the top bar.
 */
class Estate
{
    /**
     * @return array{installs: int, reporting: int, open: int, active: int, alerts: int}
     */
    public static function totals(Scope $scope): array
    {
        $installs = $scope->applyToInstalls(Install::query()->active()->getQuery());
        $total = (clone $installs)->count();
        $reporting = (clone $installs)->where('last_ping_at', '>=', now()->subMinutes(Value::int(config('rollcall.silence_minutes'))))->count();

        $open = $scope->applyToSessions(Session::query()->open()->getQuery());
        $active = (clone $open)->where('last_seen_at', '>=', now()->subMinutes(Value::int(config('rollcall.active_minutes'))));

        return [
            'installs' => $total,
            'reporting' => $reporting,
            'open' => $open->count(),
            'active' => $active->distinct()->count('sessions.account_id'),
            'alerts' => $scope->applyToSignals(Signal::query()->open()->recent()->alertable()->getQuery())->count(),
        ];
    }
}
