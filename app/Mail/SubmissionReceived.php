<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The confirmation of a submitted abstract, to the address given (R5-03). A fixed text with the conference, the reference
 * number and the private link to the submission page. It takes three strings, never the submission, so nothing typed into
 * the form (title, names, text) can get into it. It is sent at once, never through the queue: the link must not be written
 * into the jobs table.
 */
class SubmissionReceived extends Mailable
{
    /** R5-16: sent from the member page. The link is then the address of that page, and the text says so. */
    public bool $memberPage = false;

    public function __construct(public string $conference, public string $reference, public string $link) {}

    /** The version for a submission sent from the member page: the address of that page instead of a private link. */
    public function forMemberPage(): static
    {
        $this->memberPage = true;

        return $this;
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->conference.': your abstract '.$this->reference.' is submitted');
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.submission-received',
            text: 'mail.submission-received-text',
            with: ['team' => (string) config('ern.conference_email'), 'memberPage' => $this->memberPage],
        );
    }
}
