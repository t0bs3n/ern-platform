<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Support\HtmlString;

/**
 * The saved-search e-mail (R6-08): the new entries for a member's saved searches that are due. Built from plain strings and arrays
 * only, never a model, so nothing else of the member can slip in. It names the member's own searches in its body (answer to question
 * 2 of release 6) and never in the subject. Sent at once to the member's account address, never queued (not `ShouldQueue`, no
 * `SerializesModels`), so its text is stored nowhere. The stop link is in the text and in the two List-Unsubscribe headers.
 *
 * Each section: `label` (the search as the database page words it), `searchUrl`, `entries` (list of `title`, `url`, `authors`, `year`,
 * `type`) and `more` (how many entries are not listed).
 */
class SavedSearchDigest extends Mailable
{
    /**
     * @param  list<array{label: string, searchUrl: string, entries: list<array{title: string, url: string, authors: string, year: int|string|null, type: string}>, more: int}>  $sections
     */
    public function __construct(public int $total, public array $sections, public string $stopUrl, public string $libraryUrl) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'New in the ERN database: '.$this->total.($this->total === 1 ? ' entry' : ' entries').' for your saved searches');
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.saved-search-digest',
            text: 'mail.saved-search-digest-text',
            with: ['plain' => new HtmlString($this->plain())],
        );
    }

    public function headers(): Headers
    {
        return new Headers(text: [
            'List-Unsubscribe' => '<'.$this->stopUrl.'>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ]);
    }

    /** The plain-text part as one string (not HTML-escaped: "&" in a title stays "&"). */
    public function plain(): string
    {
        $text = 'New entries in the ERN database match your saved searches.'."\n";
        foreach ($this->sections as $section) {
            $text .= "\n".$section['label']."\n";
            foreach ($section['entries'] as $entry) {
                $text .= "\n".$entry['title']."\n";
                if ($entry['authors'] !== '') {
                    $text .= $entry['authors']."\n";
                }
                $text .= self::detail($entry)."\n".$entry['url']."\n";
            }
            if ($section['more'] > 0) {
                $text .= "\nand ".$section['more'].' more. See them in the database: '.$section['searchUrl']."\n";
            }
        }

        return $text."\n".self::FOOTER_REASON."\n"
            .'Change how often in your saved library: '.$this->libraryUrl."\n"
            .'Stop all these e-mails: '.$this->stopUrl."\n\n"
            ."Esports Research Network\n";
    }

    public const FOOTER_REASON = 'You get this e-mail because you chose "Every week" or "Every month" for a saved search.';

    /** "2024 · Journal article" (the year is left out when an entry has none). */
    public static function detail(array $entry): string
    {
        return implode(' · ', array_filter([(string) ($entry['year'] ?? ''), $entry['type']], fn ($v) => $v !== ''));
    }
}
