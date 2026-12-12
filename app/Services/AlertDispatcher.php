<?php

namespace App\Services;

use App\Mail\AlertMail;
use App\Models\AlertNotification;
use App\Models\Identity;
use App\Models\Signal;
use App\Support\Value;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Sends the immediate alerts in SPEC section 9, each once: email to ROLLCALL_ALERT_EMAILS and, when
 * set, a Microsoft Teams webhook. An alert is stored before it is sent, and a channel that fails is
 * tried again on every run until it has the alert or AlertNotification::RETRY_DAYS pass.
 */
class AlertDispatcher
{
    public const LOCK = 'rollcall-alerts';

    public const IMMEDIATE = ['impossible_travel', 'privilege_escalation', 'platform_change', 'install_silent', 'failed_login_burst'];

    /**
     * @param  list<Signal>  $created
     * @param  Carbon|null  $since  findings from before this are recorded but never sent: two hours ago
     *                              unless given, so a backfill of old history sends nothing
     * @return int Alerts sent.
     */
    public function dispatch(array $created, ?Carbon $since = null): int
    {
        $since ??= now()->subHours(2);

        foreach ($created as $signal) {
            if (in_array($signal->kind, self::IMMEDIATE, true)) {
                $this->queueFinding($signal, $signal->last_seen_at->gte($since));
            }
        }

        // A person whose score crossed the alert threshold: at most once a day per person, and only when
        // a fresh, non-inventory finding pushed it there.
        $identityIds = collect($created)
            ->filter(fn (Signal $s): bool => $s->kind !== 'broad_admin' && $s->last_seen_at->gte($since))
            ->pluck('identity_id')->filter()->unique()->values()->all();
        $threshold = Value::int(config('rollcall.signals.alert_score'));
        foreach (SignalEngine::scores($identityIds) as $identityId => $score) {
            if ($score < $threshold) {
                continue;
            }

            $identity = Identity::query()->find($identityId);
            if ($identity === null) {
                // Scores come from signals, which go when their person does; only a delete between the two reads lands here.
                // @pest-mutate-ignore: ContinueToBreak
                continue;
            }

            $reasons = $identity->signals()->open()->recent()->orderByDesc('weight')->get()
                ->map(fn (Signal $s): string => '- '.$s->label().' (weight '.$s->weight.'): '.$s->evidence)->implode("\n");
            $this->queue('score:'.$identityId.':'.now()->toDateString(), 'score', null,
                'Score '.$score.' for '.$identity->label(), "Open signals in the last 7 days:\n".$reasons, true);
        }

        return $this->deliver();
    }

    /**
     * Marks findings as not to be sent, so that no later run takes them for ones it missed.
     *
     * @param  list<Signal>  $created
     */
    public function suppress(array $created): void
    {
        foreach ($created as $signal) {
            if (in_array($signal->kind, self::IMMEDIATE, true)) {
                $this->queueFinding($signal, false);
            }
        }
    }

    /**
     * Findings recorded since a time that call for an alert and have none: what a run that was killed
     * before it got that far leaves behind. The same 7 days as a run that lives; a backfill's findings
     * are left to the backfill, which decides by itself what to send.
     *
     * @return list<Signal>
     */
    public function missed(Carbon $since): array
    {
        // The query already counts from zero; this says so for the type.
        // @pest-mutate-ignore: UnwrapArrayValues
        return array_values(Signal::query()->whereIn('kind', self::IMMEDIATE)
            // The column holds whole seconds.
            ->where('created_at', '>=', $since->copy()->startOfSecond())
            ->where('backfill', false)
            ->where('last_seen_at', '>=', now()->subDays(7))
            ->whereNotExists(fn (Builder $q): Builder => $q->selectRaw('1')->from('alert_notifications')->whereColumn('alert_notifications.signal_id', 'signals.id'))
            ->orderBy('id')->get()->all());
    }

    /**
     * Stores an alert about the hub itself, for the next delivery. The same key is sent once.
     */
    public function warn(string $key, string $subject, string $body): void
    {
        // The log keeps it after the banner has gone, and when no channel is set up.
        if (AlertNotification::query()->where('dedupe_key', $key)->doesntExist()) {
            Log::warning('Roll Call: '.$subject, ['detail' => $body]);
        }

        $this->queue($key, 'hub', null, $subject, $body, true);
    }

    /**
     * Sends every alert still waiting for a channel.
     *
     * @return int Alerts sent.
     */
    public function deliver(): int
    {
        // The queue and the scheduler both deliver. Two at once would send the same alert twice.
        // The database holds the lock, since the cache may be down with the queue.
        if (data_get(DB::selectOne('select pg_try_advisory_lock(hashtext(?)) as locked', [self::LOCK]), 'locked') !== true) {
            return 0;
        }

        try {
            return $this->deliverWaiting();
        } finally {
            DB::statement('select pg_advisory_unlock(hashtext(?))', [self::LOCK]);
        }
    }

    private function deliverWaiting(): int
    {
        $sent = 0;
        $down = [];
        $available = $this->channels();

        // Least tried first, so one alert that cannot be sent does not hold back the rest.
        foreach (AlertNotification::query()->waiting()->with('signal')->orderBy('attempts')->orderBy('id')->get() as $alert) {
            // A channel that is not set up just now stays pending, so that it is sent once it is.
            $pending = array_intersect($alert->pending, $available);
            $reached = [];
            $tried = false;

            foreach (array_diff($pending, $down) as $channel) {
                $tried = true;
                try {
                    $this->send($channel, $alert);
                    $reached[] = $channel;
                } catch (Throwable $e) {
                    // The class only: a failed request's message can quote the Teams webhook address, which is a secret.
                    Log::error('Roll Call alert '.$channel.' failed', ['key' => $alert->dedupe_key, 'error' => $e::class]);
                    // Not tried again until the next run: each try can wait out a timeout.
                    $down[] = $channel;
                }
            }

            $left = array_values(array_diff($alert->pending, $reached));
            $alert->forceFill([
                'channels' => [...$alert->channels, ...$reached],
                'pending' => $left,
                'body' => $left === [] ? null : $alert->body,
                'attempts' => $alert->attempts + ($tried ? 1 : 0),
                'sent_at' => $reached === [] ? $alert->sent_at : now(),
            ])->save();
            $sent += $reached === [] ? 0 : 1;
        }

        return $sent;
    }

    private function send(string $channel, AlertNotification $alert): void
    {
        $identityId = $alert->signal?->identity_id;
        $url = $identityId !== null ? route('person', $identityId) : route('alerts');
        $body = ($alert->attempts > 0 ? "This alert is late: an earlier try to send it failed.\n\n" : '').$alert->body;

        if ($channel === 'email') {
            // Only a list of addresses reaches here; the cast is for the type.
            // @pest-mutate-ignore: RemoveArrayCast
            Mail::to((array) config('rollcall.alerts.emails'))->send(new AlertMail('[Roll Call] '.$alert->subject, $body, $url));

            return;
        }

        Http::timeout(10)->post(Value::string(config('rollcall.alerts.teams_webhook')), ['text' => '**Roll Call: '.self::teamsText($alert->subject)."**\n\n".self::teamsText($body)."\n\n".$url])->throw();
    }

    /**
     * Alert text made literal for a Teams message, which reads Markdown and some HTML. Logins, names
     * and network owners in the text come from installs and third-party data, so without this one
     * could show as a link, a heading or bold text that the hub did not write. Teams also turns a bare
     * web address into a link, so a zero-width space breaks each "://" and "www." in the text; the
     * hub's own link is added after this, untouched.
     */
    private static function teamsText(string $text): string
    {
        $escaped = (string) preg_replace('/[\\\\`*_\[\]#|~]/', '\\\\$0', htmlspecialchars($text, ENT_NOQUOTES));

        return (string) preg_replace(['~://~', '~\\bwww(?=\\.)~i'], [":\u{200B}//", "$0\u{200B}"], $escaped);
    }

    /**
     * @return list<string>
     */
    public function channels(): array
    {
        return array_values(array_filter([
            (array) config('rollcall.alerts.emails') !== [] ? 'email' : null,
            Value::string(config('rollcall.alerts.teams_webhook')) !== '' ? 'teams' : null,
        ]));
    }

    private function queueFinding(Signal $signal, bool $send): void
    {
        $this->queue('signal:'.$signal->id, $signal->kind, $signal, $signal->label().': '.$this->who($signal), $signal->evidence, $send);
    }

    private function queue(string $key, string $kind, ?Signal $signal, string $subject, string $body, bool $send): void
    {
        $pending = $send ? $this->channels() : [];

        AlertNotification::query()->firstOrCreate(['dedupe_key' => $key], [
            'kind' => $kind,
            'signal_id' => $signal?->id,
            'subject' => mb_substr($subject, 0, 255),
            'body' => $pending === [] ? null : $body,
            'channels' => [],
            'pending' => $pending,
            'sent_at' => now(),
        ]);
    }

    private function who(Signal $signal): string
    {
        return $signal->identity?->label() ?? $signal->install->name ?? 'the estate';
    }
}
