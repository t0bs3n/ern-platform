<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The notice to the OLD address of a submission when the conference team changed it (R5-13). A fixed text. It takes the
 * conference and the reference number as strings and nothing else, so the new address, a name, a title or a link cannot get
 * into it. Sent at once after the commit, never queued.
 */
class SubmissionAddressChanged extends Mailable
{
    public function __construct(public string $conference, public string $reference) {}

    public static function subjectFor(string $conference, string $reference): string
    {
        return $conference.': the e-mail address of your submission '.$reference.' was changed';
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: self::subjectFor($this->conference, $this->reference));
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.submission-address-changed',
            text: 'mail.submission-address-changed-text',
            with: ['team' => (string) config('ern.conference_email')],
        );
    }
}
