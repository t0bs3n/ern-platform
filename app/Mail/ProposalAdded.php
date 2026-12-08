<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The first e-mail to a speaker whose proposal the lecture team added by hand (R3-20). A fixed text with the private
 * link. It takes the link only: nothing typed into the form (title, name, notes) can get into it. It is sent at once,
 * never through the queue, so that the link is not written into the jobs table.
 */
class ProposalAdded extends Mailable
{
    public function __construct(#[\SensitiveParameter] public string $link) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your lecture on the ERN platform');
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.proposal-added',
            text: 'mail.proposal-added-text',
            with: ['link' => $this->link, 'team' => (string) config('ern.lecture_team_email')],
        );
    }
}
