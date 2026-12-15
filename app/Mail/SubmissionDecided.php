<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The decision of the final editor, to the author's address (R5-10 builds it and its preview; R5-11 sends it). A fixed text: the
 * conference, the reference number, the decision word (and the due date for "Revisions requested"), a sentence about the
 * feedback and a fresh private link. It takes strings and a flag, never the submission or the decision, so that nothing typed
 * (title, name, feedback, reviewer text) can get into it. Sent at once, never through the queue: the link must not be stored.
 * The preview in the decision form uses the same partial (`mail._submission-decided-body`), with the link left out.
 */
class SubmissionDecided extends Mailable
{
    /**
     * @param  string  $result  the word the author reads ("Accepted", "Revisions requested", "Not accepted")
     * @param  string|null  $due  the due date of the revision as text, for "Revisions requested"
     */
    public function __construct(
        public string $conference,
        public string $reference,
        public string $result,
        public ?string $due,
        public bool $hasFeedback,
        public ?string $link,
    ) {}

    public static function subjectFor(string $conference, string $reference): string
    {
        return $conference.': decision on your abstract '.$reference;
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: self::subjectFor($this->conference, $this->reference));
    }

    public function content(): Content
    {
        return new Content(view: 'mail.submission-decided', text: 'mail.submission-decided-text');
    }
}
