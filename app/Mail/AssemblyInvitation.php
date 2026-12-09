<?php

namespace App\Mail;

use App\Models\Assembly;
use App\Support\Markdown;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\HtmlString;

/**
 * The invitation to a General Assembly (R8-08, statutes § 13 (4), (5)). The same e-mail for every member: no greeting,
 * no name, no kind of membership, no other member's address, no token, no password link, no candidates or counts.
 * One recipient per e-mail, sent at once and never queued: not `ShouldQueue`, no `SerializesModels`, and the
 * constructor copies what it needs of the assembly into plain values, so that no model travels with the e-mail.
 * The subject and the board's words are the ones fixed when the invitation was started (`member_mailings.subject`
 * and `body`); the rest comes from the assembly, whose fields are locked from then on. The HTML version is the
 * partial the admin preview shows, so the preview is exactly the e-mail.
 */
class AssemblyInvitation extends Mailable
{
    public string $when;

    public string $format;

    public ?string $place;

    public ?string $videoLink;

    /** @var list<string> */
    public array $agenda;

    /** The topics of § 13 (5) that the agenda names, as one phrase, or null. */
    public ?string $topics;

    public string $memberUrl;

    public function __construct(public string $mailSubject, public string $body, Assembly $assembly)
    {
        $this->when = $assembly->whenText();
        $this->format = (string) $assembly->format;
        $inPerson = in_array($assembly->format, [Assembly::IN_PERSON, Assembly::HYBRID], true);
        $online = in_array($assembly->format, [Assembly::ONLINE, Assembly::HYBRID], true);
        $this->place = $inPerson && filled($assembly->place) ? (string) $assembly->place : null;
        $this->videoLink = $online && filled($assembly->video_link) ? (string) $assembly->video_link : null;
        $this->agenda = $assembly->agendaItems();
        $this->topics = self::topicPhrase($assembly);
        $this->memberUrl = $assembly->memberPageUrl();
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->mailSubject);
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.assembly-invitation',
            text: 'mail.assembly-invitation-text',
            with: ['board' => $this->boardHtml(), 'plain' => new HtmlString($this->plainText())],
        );
    }

    /** The board's words as HTML: Markdown, raw HTML shown as text, unsafe links removed, every image becomes its text. Null when empty. */
    public function boardHtml(): ?HtmlString
    {
        return trim($this->body) === '' ? null : Markdown::forEmail($this->body);
    }

    /** The plain-text version as a string. */
    public function plainText(): string
    {
        $lines = ['The board of the Esports Research Network invites you to this General Assembly.', '', 'When: '.$this->when];
        $first = true;
        foreach ($this->whereLines() as $line) {
            $lines[] = ($first ? 'Where: ' : '').$line;
            $first = false;
        }
        $lines[] = '';
        $lines[] = 'Agenda';
        foreach ($this->agenda as $n => $item) {
            $lines[] = ($n + 1).'. '.$item;
        }
        $lines[] = '';
        if ($this->topics !== null) {
            $lines[] = 'The agenda includes '.$this->topics.' (statutes § 13 (5)).';
            $lines[] = '';
        }
        if (trim($this->body) !== '') {
            $lines[] = trim($this->body);
            $lines[] = '';
        }
        $lines[] = 'Only ordinary members vote (statutes § 15). All members may attend and speak.';
        $lines[] = '';
        $lines[] = 'To vote, sign in to the member area at '.$this->memberUrl.'. If you have not set a password yet, use "Forgot your password?" on the sign-in page.';
        $lines[] = '';
        $lines[] = MemberMailingMail::FOOTER;

        return implode("\n", $lines)."\n";
    }

    /**
     * The plain values the HTML partial prints (the e-mail and the admin preview both use them). The mailable itself is never
     * handed to a view: it would hold itself in its own view data.
     *
     * @return array<string, mixed>
     */
    public function partialData(): array
    {
        return [
            'when' => $this->when, 'place' => $this->place, 'videoLink' => $this->videoLink, 'agenda' => $this->agenda,
            'topics' => $this->topics, 'memberUrl' => $this->memberUrl, 'board' => $this->boardHtml(),
        ];
    }

    /** @return list<string> "In person at <place>" and/or "Online: <link>". */
    private function whereLines(): array
    {
        $lines = [];
        if ($this->place !== null) {
            $lines[] = 'In person at '.$this->place;
        }
        if ($this->videoLink !== null) {
            $lines[] = 'Online: '.$this->videoLink;
        }

        return $lines;
    }

    private static function topicPhrase(Assembly $assembly): ?string
    {
        $labels = [];
        foreach (Assembly::TOPIC_BOXES as $column => $label) {
            if ($assembly->{$column}) {
                $labels[] = $label;
            }
        }
        if ($labels === []) {
            return null;
        }
        $last = array_pop($labels);

        return $labels === [] ? $last : implode(', ', $labels).' and '.$last;
    }
}
