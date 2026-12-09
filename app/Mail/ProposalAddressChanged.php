<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The notice to the OLD address of a lecture proposal when the lecture team changed it (R3-18). A fixed text. The
 * constructor takes nothing, so the new address, a name, a title or a link cannot get into it. Sent at once, never queued.
 */
class ProposalAddressChanged extends Mailable
{
    public function envelope(): Envelope
    {
        return new Envelope(subject: 'The e-mail address of your lecture proposal was changed');
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.proposal-address-changed',
            text: 'mail.proposal-address-changed-text',
            with: ['team' => (string) config('ern.lecture_team_email')],
        );
    }
}
