<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * "You have been asked to review an abstract" (R5-08), to the reviewer's account address. A fixed text with the conference
 * and the link to "My reviews". It takes two strings, never the submission, so it cannot repeat a title, a reference number,
 * a name, an institution, a strand or the other reviewer: a person who later hands the review back (conflict of interest)
 * has learned nothing about the work from the inbox. The link needs a sign-in, so it holds no token.
 */
class ReviewRequested extends Mailable
{
    public function __construct(public string $conference, public string $link) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->conference.': please review an abstract');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.review-requested', text: 'mail.review-requested-text');
    }
}
