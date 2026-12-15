<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * A new private link to a submission, made by the conference team (R5-13), to the stored address (`renewed`) or to the new
 * address after a change (`address`). A fixed text. It takes strings only: the conference, the reference number, the link and
 * the reason, never the submission, so no title, name or typed text can get into it. Sent at once, inside the transaction that
 * made the link, and never through the queue: the link must not be stored.
 */
class SubmissionLinkMoved extends Mailable
{
    public const RENEWED = 'renewed';

    public const ADDRESS = 'address';

    public function __construct(
        public string $conference,
        public string $reference,
        #[\SensitiveParameter] public string $url,
        public string $reason,
    ) {}

    public static function subjectFor(string $conference, string $reference): string
    {
        return $conference.': a new link to your submission '.$reference;
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: self::subjectFor($this->conference, $this->reference));
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.submission-link-moved',
            text: 'mail.submission-link-moved-text',
            with: ['team' => (string) config('ern.conference_email')],
        );
    }
}
