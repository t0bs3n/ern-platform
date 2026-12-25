<?php

namespace App\Mail;

use App\Support\Markdown;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\HtmlString;

/**
 * An e-mail to all members (R8-05): the board's message and the fixed footer. Nothing personal in it:
 * no greeting with a name, no link with a token. Sent at once and never queued, so that the text is stored
 * nowhere (not `ShouldQueue`, no `SerializesModels`). The HTML version is the same partial the admin
 * preview shows, so the preview is exactly the e-mail. In this task the only recipient is the admin's own
 * address (a test); R8-06 sends it to the members, one e-mail each.
 */
class MemberMailingMail extends Mailable
{
    public const FOOTER = 'You receive this e-mail because you are a member of the Esports Research Network. Questions: board@esportsresearch.net.';

    public function __construct(public string $mailSubject, public string $body, public bool $test = false) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: ($this->test ? '[Test] ' : '').$this->mailSubject);
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.member-mailing',
            text: 'mail.member-mailing-text',
            with: ['html' => self::htmlBody($this->body), 'plain' => new HtmlString(self::plainBody($this->body))],
        );
    }

    /** The body as HTML: Markdown, raw HTML shown as text, unsafe links removed, outside images become their text. */
    public static function htmlBody(string $body): HtmlString
    {
        return Markdown::toHtml($body, keepLineBreaks: true);
    }

    /** The plain-text version as a string: the typed text as it is, a blank line, the footer. */
    public static function plainBody(string $body): string
    {
        return rtrim($body)."\n\n".self::FOOTER."\n";
    }
}
