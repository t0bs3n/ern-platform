<?php

namespace App\Mail;

use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * A fixed e-mail to the admins when a backup fails (R1-39). It names the step by a fixed phrase.
 * Never an error text, a path, a file name, an address, a name or a link.
 */
class BackupFailed extends Mailable
{
    use Queueable;

    public string $host;

    public function __construct(public string $step, public CarbonImmutable $at)
    {
        $this->host = (string) parse_url((string) config('app.url'), PHP_URL_HOST);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'A backup of the ERN platform failed');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.backup-failed', text: 'mail.backup-failed-text');
    }
}
