<?php

namespace App\Services;

use App\Mail\AlertMail;
use App\Models\AlertNotification;
use App\Models\Identity;
use App\Models\Signal;
use App\Support\Value;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Sends the immediate alerts in SPEC section 9, each at most once: email to ROLLCALL_ALERT_EMAILS and,
 * when set, a Microsoft Teams webhook. Findings that happened more than two hours ago (for example
 * during a backfill) are recorded but not sent.
 */
class AlertDispatcher
{
    public const IMMEDIATE = ['impossible_travel', 'privilege_escalation', 'platform_change', 'install_silent', 'failed_login_burst'];

    /**
     * @param  list<Signal>  $created
     * @return int Alerts sent.
     */
    public function dispatch(array $created): int
    {
        $sent = 0;
        $fresh = now()->subHours(2);

        foreach ($created as $signal) {
            if (in_array($signal->kind, self::IMMEDIATE, true) && $signal->last_seen_at->gte($fresh)) {
                // A boolean adds as 0 or 1 either way; the cast says so.
                // @pest-mutate-ignore: RemoveIntegerCast
                $sent += (int) $this->send('signal:'.$signal->id, $signal->kind, $signal, $signal->label().': '.$this->who($signal), $signal->evidence);
            }
        }

        // A person whose score crossed the alert threshold: at most once a day per person, and only when
        // a fresh, non-inventory finding pushed it there (a backfill of old history sends nothing).
        $identityIds = collect($created)
            ->filter(fn (Signal $s): bool => $s->kind !== 'broad_admin' && $s->last_seen_at->gte($fresh))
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
            // As above.
            // @pest-mutate-ignore: RemoveIntegerCast
            $sent += (int) $this->send('score:'.$identityId.':'.now()->toDateString(), 'score', null,
                'Score '.$score.' for '.$identity->label(), "Open signals in the last 7 days:\n".$reasons);
        }

        return $sent;
    }

    private function send(string $key, string $kind, ?Signal $signal, string $subject, string $body): bool
    {
        if (AlertNotification::query()->where('dedupe_key', $key)->exists()) {
            return false;
        }

        $channels = [];
        $emails = (array) config('rollcall.alerts.emails');
        $url = $signal?->identity_id ? route('person', $signal->identity_id) : route('alerts');

        if ($emails !== []) {
            try {
                Mail::to($emails)->send(new AlertMail('[Roll Call] '.$subject, $body, $url));
                $channels[] = 'email';
            } catch (Throwable $e) {
                Log::error('Roll Call alert email failed', ['key' => $key, 'error' => $e->getMessage()]);
            }
        }

        $webhook = Value::string(config('rollcall.alerts.teams_webhook'));
        if ($webhook !== '') {
            try {
                Http::timeout(10)->post($webhook, ['text' => '**Roll Call: '.$subject."**\n\n".$body."\n\n".$url])->throw();
                $channels[] = 'teams';
            } catch (Throwable $e) {
                Log::error('Roll Call alert webhook failed', ['key' => $key, 'error' => $e->getMessage()]);
            }
        }

        AlertNotification::create([
            'dedupe_key' => $key,
            'kind' => $kind,
            'signal_id' => $signal?->id,
            'subject' => mb_substr($subject, 0, 255),
            'channels' => $channels,
            'sent_at' => now(),
        ]);

        return $channels !== [];
    }

    private function who(Signal $signal): string
    {
        return $signal->identity?->label() ?? $signal->install->name ?? 'the estate';
    }
}
