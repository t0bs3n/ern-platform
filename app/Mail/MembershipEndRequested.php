<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** A member has left with "End my membership" (statutes § 6), told to each admin (R1-12, R1-53). Name, address, member since: nothing more. */
class MembershipEndRequested extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public User $member) {}

    public function envelope(): Envelope
    {
        // The text asks the admin to confirm by replying to the member, so a reply must go to the member.
        return new Envelope(subject: 'A member has left ERN', replyTo: [new Address($this->member->email, $this->member->full_name)]);
    }

    public function content(): Content
    {
        return new Content(view: 'mail.membership-end-requested', text: 'mail.membership-end-requested-text');
    }
}
