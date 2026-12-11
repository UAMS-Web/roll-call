<?php

namespace App\Support;

use App\Models\AlertNotification;
use App\Models\Batch;
use App\Models\Heartbeat;
use App\Services\AlertDispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * What is wrong with the hub itself, for the banner on every page. Email cannot report it all:
 * the email may be what is broken.
 */
class HubProblems
{
    /**
     * @return list<string>
     */
    public static function all(): array
    {
        $problems = [];

        if (! Heartbeat::last(Heartbeat::SIGNALS) instanceof Carbon) {
            $problems[] = 'The alert checks have not run yet, so nothing is being found or sent. Check the scheduler and Horizon.';
        } elseif (($stopped = Heartbeat::signalsStoppedAt()) instanceof Carbon) {
            $problems[] = 'The alert checks last finished '.Display::time($stopped).', so nothing new is being found. Check the scheduler and Horizon.';
        }

        if (app(AlertDispatcher::class)->channels() === []) {
            $problems[] = 'No alert email or Teams webhook is set up, so no alert is sent. Set ROLLCALL_ALERT_EMAILS or ROLLCALL_TEAMS_WEBHOOK, and read the Alerts page meanwhile.';
        }

        // Longer than it takes to try twice. Warnings about the hub are listed below, since the Alerts page shows only findings.
        $waiting = AlertNotification::query()->waiting()->where('kind', '!=', 'hub')->where('sent_at', '<', now()->subMinutes(10))->count();
        if ($waiting > 0) {
            $problems[] = $waiting.' '.Str::plural('alert', $waiting).' could not be sent and '.($waiting === 1 ? 'is' : 'are').' being retried. Check the mail settings, and read the Alerts page meanwhile.';
        }

        $unsent = AlertNotification::query()->where('kind', 'hub')->whereJsonLength('channels', 0)
            ->where('sent_at', '<', now()->subMinutes(10))->where('sent_at', '>=', now()->subDays(AlertNotification::RETRY_DAYS))
            ->orderBy('id')->pluck('subject');
        foreach ($unsent as $subject) {
            $problems[] = 'Not sent: "'.Value::string($subject).'". The details are in the hub\'s log.';
        }

        $stuck = Batch::query()->stuck()->count();
        if ($stuck > 0) {
            $problems[] = $stuck.' '.Str::plural('batch', $stuck).' of site data '.($stuck === 1 ? 'has' : 'have').' waited more than an hour to be processed. Roll Call keeps trying. Site health shows which installs.';
        }

        return $problems;
    }
}
