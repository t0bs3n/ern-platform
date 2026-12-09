<?php

namespace App\Mail;

use App\Teaching\ProposalNews as News;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use InvalidArgumentException;

/**
 * "News about your lecture proposal" (R3-19). A fixed sentence chosen by `$kind` (see App\Teaching\ProposalNews::KINDS)
 * and nothing else: no model, no title, no name, no feedback, no link with a token. Sent at once, never queued.
 */
class ProposalNews extends Mailable
{
    public function __construct(public string $kind)
    {
        if (! News::isKind($kind)) {
            throw new InvalidArgumentException('Unknown kind of news.');
        }
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'News about your lecture proposal');
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.proposal-news',
            text: 'mail.proposal-news-text',
            with: [
                'sentence' => News::sentence($this->kind),
                'status' => News::status($this->kind),
                'page' => News::pageUrl(),
                'team' => (string) config('ern.lecture_team_email'),
            ],
        );
    }
}
