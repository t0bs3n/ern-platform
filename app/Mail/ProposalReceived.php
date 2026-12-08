<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The confirmation of a lecture proposal, to the address given (R3-14). A fixed text with the private link to
 * "My lectures". It takes the link only, not the proposal, so nothing typed into the form can get into it.
 * It is sent at once, never through the queue: the link must not be written into the jobs table.
 */
class ProposalReceived extends Mailable
{
    public function __construct(public string $link) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your lecture proposal to the Esports Research Network');
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.proposal-received',
            text: 'mail.proposal-received-text',
            with: ['team' => (string) config('ern.lecture_team_email')],
        );
    }
}
