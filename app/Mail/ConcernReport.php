<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Symfony\Component\Mime\Email;

/**
 * A concern report for the Ombudsperson (R1-17). Plain text only. Sent at once, never queued
 * (it is deliberately not a ShouldQueue): the text is stored nowhere. The subject holds no content.
 * The reporter's address, if given, is the Reply-To, never the sender. The Return-Path is the Ombudsperson's address. The e-mail holds nothing
 * about the visit: no internet address, no browser, no account.
 */
class ConcernReport extends Mailable
{
    /**
     * The envelope sender (Return-Path) is the Ombudsperson's address, so that a bounce, which holds the full report,
     * goes back to the one mailbox that may read it and not to the platform's sender mailbox.
     *
     * @param  array{events: list<string>, event_other: string, type: string, type_other: string, description: string, more: string, first: string, last: string, email: string}  $report
     */
    public function __construct(public array $report)
    {
        $this->withSymfonyMessage(function (Email $message) {
            $message->returnPath(new \Symfony\Component\Mime\Address((string) config('ern.concern.address')));
        });
    }

    public function envelope(): Envelope
    {
        $email = $this->report['email'];

        return new Envelope(
            // The staging site uses the real address: a tester's report must not look real (R1-95).
            subject: (app()->environment('staging') ? '[Test, staging] ' : '').'A concern was reported through the ERN website',
            replyTo: $email !== '' ? [new Address($email)] : [],
        );
    }

    public function content(): Content
    {
        return new Content(text: 'mail.concern-report-text');
    }
}
