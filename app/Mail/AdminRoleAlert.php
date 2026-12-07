<?php

namespace App\Mail;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * A fixed alert when the admin role is given or removed (R1-38). It names the account and the time.
 * No address, no link, no other roles, nothing that was typed.
 */
class AdminRoleAlert extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public User $member, public bool $given, public CarbonImmutable $at) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->given
            ? 'The admin role was given to an account'
            : 'The admin role was removed from an account');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.admin-role-alert', text: 'mail.admin-role-alert-text');
    }
}
