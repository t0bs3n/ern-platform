<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The link to a saved draft, to the address given (R5-04). A fixed text with the conference, the deadline and the private link.
 * It takes three strings, never the submission, so nothing typed into the form (title, names, text) can get into it, and no
 * reference number exists yet. It is sent at once, never through the queue: the link must not be written into the jobs table.
 */
class SubmissionDraftSaved extends Mailable
{
    public function __construct(public string $conference, public string $deadline, public string $link) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->conference.': your draft is saved');
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.submission-draft-saved',
            text: 'mail.submission-draft-saved-text',
            with: ['team' => (string) config('ern.conference_email')],
        );
    }
}
