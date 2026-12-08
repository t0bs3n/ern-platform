<?php

namespace App\Mail;

use App\Members\ActivationLink;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The invitation to a member of the old list (R1-19): the first name and the link to set a password, nothing else.
 * Fixed subject, one recipient, no copy. The link is the same as in the welcome e-mail.
 */
class MemberInvitation extends Mailable
{
    use Queueable, SerializesModels;

    public string $url;

    public int $days;

    public function __construct(public User $member)
    {
        $this->url = ActivationLink::for($member);
        $this->days = (int) config('ern.activation_days', 7);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your account on the new ERN platform');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.member-invitation', text: 'mail.member-invitation-text');
    }
}
