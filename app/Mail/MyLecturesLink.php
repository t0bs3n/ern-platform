<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The new private links of "My lectures" (R3-16), to the address that asked for them. A fixed text. It takes the list
 * of links and their dates and nothing else, so no title, name or typed text can get into it. It is sent at once
 * inside the deferred callback and never through the queue: the links must not be written into the jobs table.
 */
class MyLecturesLink extends Mailable
{
    public const REQUESTED = 'requested';

    public const RENEWED = 'renewed';

    public const ADDRESS = 'address';

    /**
     * @param  list<array{sent_on: string, url: string}>  $links  Newest proposal first.
     * @param  string  $reason  `requested` (the speaker asked, R3-16), `renewed` or `address` (the lecture team, R3-18). Only
     *                          the first paragraph and the last line change. No other input.
     */
    public function __construct(#[\SensitiveParameter] public array $links, public string $reason = self::REQUESTED) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your new link to My lectures');
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.my-lectures-link',
            text: 'mail.my-lectures-link-text',
            with: ['team' => (string) config('ern.lecture_team_email'), 'reason' => $this->reason],
        );
    }
}
