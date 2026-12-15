<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The confirmation of a revised abstract, to the stored address only (R5-12). A fixed text with the conference and the reference
 * number. It takes two strings, never the submission, so nothing typed (title, names, text, feedback) can get into it, and it holds
 * no link at all: the author keeps the link of the e-mail with the decision. It is sent at once, never through the queue.
 */
class RevisionReceived extends Mailable
{
    public function __construct(public string $conference, public string $reference) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->conference.': your revised abstract '.$this->reference.' is received');
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.revision-received',
            text: 'mail.revision-received-text',
            with: ['team' => (string) config('ern.conference_email')],
        );
    }
}
