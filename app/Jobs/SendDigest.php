<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Mail\DigestMail;
use App\Support\Digest;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;

/**
 * Daily digest at 07:00 Central, weekly on Mondays at 07:00 Central, to ROLLCALL_ALERT_EMAILS.
 */
class SendDigest implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $type = 'daily') {}

    public function handle(): void
    {
        $emails = (array) config('rollcall.alerts.emails');
        if ($emails === []) {
            return;
        }

        Mail::to($emails)->send(new DigestMail(Digest::build($this->type)));
    }
}
