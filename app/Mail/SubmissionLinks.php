<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The new private links of an author's submissions and drafts (R5-06), to the address that asked for them. A fixed text. It
 * takes the list of links (conference, reference number or null, address) and nothing else, so no title, name or typed text
 * can get into it. It is sent at once inside the deferred callback and never through the queue: the links must not be written
 * into the jobs table.
 */
class SubmissionLinks extends Mailable
{
    /** @param  list<array{conference: string, reference: string|null, url: string}>  $links  Newest first. */
    public function __construct(#[\SensitiveParameter] public array $links) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: count($this->links) > 1 ? 'Your new links to My submission' : 'Your new link to My submission');
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.submission-links',
            text: 'mail.submission-links-text',
            with: ['team' => (string) config('ern.conference_email')],
        );
    }
}
