<?php

namespace App\Mail;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** A fixed notice after a password reset (R1-36). It holds the first name and the time, nothing that was typed. */
class PasswordWasReset extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public User $member, public CarbonImmutable $at) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'A new password was set for your account');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.password-was-reset', text: 'mail.password-was-reset-text');
    }
}
