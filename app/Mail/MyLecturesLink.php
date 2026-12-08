<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The new private links of "My lectures" (R3-16), to the address that asked for them. A fixed text. It takes the list
 * of links and their dates and nothing else, so no title, name or typed text can get into it. It is sent at once
 * inside the deferred callback and never through the queue: the links must not be written into the jobs table.
 */
class MyLecturesLink extends Mailable
{
    /** @param  list<array{sent_on: string, url: string}>  $links Newest proposal first. */
    public function __construct(#[\SensitiveParameter] public array $links) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your new link to My lectures');
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.my-lectures-link',
            text: 'mail.my-lectures-link-text',
            with: ['team' => (string) config('ern.lecture_team_email')],
        );
    }
}
