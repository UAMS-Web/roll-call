<?php

declare(strict_types=1);

namespace App\Mail;

use App\Support\Value;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class DigestMail extends Mailable
{
    /**
     * @param  array<string, mixed>  $digest
     */
    public function __construct(public array $digest) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: '[Roll Call] '.Value::string($this->digest['title']));
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.digest', with: ['d' => $this->digest]);
    }
}
