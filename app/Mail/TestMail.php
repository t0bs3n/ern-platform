<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** The test e-mail an admin sends to themselves from the System page (R0-11). */
class TestMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public string $environment) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Test e-mail from the ERN platform');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.test-mail', text: 'mail.test-mail-text');
    }
}
