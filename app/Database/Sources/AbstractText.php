<?php

namespace App\Database\Sources;

use App\Support\PlainText;
use SimpleXMLElement;

/** Turns the abstracts and titles of the three sources into plain text (R2-15). */
final class AbstractText
{
    /** Crossref sends JATS markup, also in titles: "<jats:p>Text</jats:p>". For an abstract use abstractFromJats(). */
    public static function fromJats(?string $text): ?string
    {
        if ($text === null || trim($text) === '') {
            return null;
        }

        return self::finish(self::plain($text));
    }

    public static function abstractFromJats(?string $text): ?string
    {
        $heading = '#^\s*(?:<(?:jats:)?sec\b[^>]*>\s*)?<(?:jats:)?title\b[^>]*>\s*Abstract\s*[:.]?\s*</(?:jats:)?title>#i';

        $rest = (string) preg_replace($heading, '', $text ?? '', 1, $marked);

        // Marked as a heading and taken out: what follows is the text, whatever word it begins with.
        return $marked > 0 ? self::fromJats($rest) : self::withoutHeading(self::fromJats($rest));
    }

    /** Words an abstract begins with. Only before one of these is a bare "Abstract" surely a heading. */
    private const OPENINGS = 'a|aims?|although|among|an|as|at|background|based|because|by|context|despite|digital|due|during|e-?sports?|electronic|every|for|from|given|how|however|i|if|in|introduction|is|it|many|methods?|most|objectives?|on|one|our|over|previous|purpose|recent|recently|research|several|since|some|the|there|these|this|through|to|today|under|using|video|we|what|when|whereas|whether|while|why|with|within';

    /**
     * The heading "Abstract" in front of an abstract goes: "Abstract This paper ...", "ABSTRACT: ...". "Abstract Reasoning in
     * players ..." and "Abstract games are ..." stay: in doubt a heading is left rather than a word lost. Never used for a title.
     */
    public static function withoutHeading(?string $text): ?string
    {
        $heading = '/^\s*(?i:abstract)(?:\s*[:.]\s*|\s*[\x{2013}\x{2014}]\s+|\s+-\s+|\s*[\x{2013}\x{2014}-]?\s*(?=\p{Lu}|eS|e-)(?=(?i:'.self::OPENINGS.')\b)|\s*$)/u';
        $text = preg_replace($heading, '', $text ?? '') ?? $text;

        return $text === null || $text === '' ? null : $text;
    }

    /** An abstract that was stored before withoutHeading() and the second decoding were there (R1-95). */
    public static function tidyStored(string $text): string
    {
        $tidy = preg_match('/&(?:[a-z][a-z0-9]{1,30}|#\d{1,7}|#x[0-9a-f]{1,6});/i', $text) === 1 ? (string) self::finish(self::plain($text)) : $text;

        return self::withoutHeading($tidy) ?? $text;
    }

    /**
     * Tags out, entities decoded, and tags out again: "&lt;b&gt;" must not come back as "<b>". "p&lt;0.05" stays "p<0.05".
     * Decoded twice, because some publishers send "&amp;amp;".
     */
    private static function plain(string $text): string
    {
        $text = PlainText::withoutTags((string) preg_replace('#</#', ' </', $text));
        $text = html_entity_decode(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return PlainText::withoutTags((string) preg_replace('#</#', ' </', $text));
    }

    /**
     * OpenAlex sends each word with its positions: {"Esports": [0], "is": [1, 4]}.
     *
     * @param  array<string, mixed>|null  $index
     */
    public static function fromInvertedIndex(?array $index): ?string
    {
        if (! $index) {
            return null;
        }
        $words = [];
        foreach ($index as $word => $positions) {
            foreach ((array) $positions as $position) {
                if (is_int($position) && $position >= 0 && $position < 20000) {
                    $words[$position] = (string) $word;
                }
            }
        }
        ksort($words);

        return self::withoutHeading(self::finish(self::plain(implode(' ', $words))));
    }

    /** PubMed: one AbstractText per section, with an optional Label ("Background: ..."). */
    public static function fromPubMed(?SimpleXMLElement $abstract): ?string
    {
        if ($abstract === null) {
            return null;
        }
        $parts = [];
        foreach ($abstract->AbstractText as $section) {
            $text = self::text($section);
            $label = trim((string) $section['Label']);
            if ($text !== '') {
                $parts[] = $label !== '' ? $label.': '.$text : $text;
            }
        }

        return self::finish(implode(' ', $parts));
    }

    /** The whole text of an element, including the text of elements inside it (<i>, <sup>). */
    public static function text(?SimpleXMLElement $element): string
    {
        // A missing child (such as an author without CollectiveName) is an empty element without a name.
        if ($element === null || $element->getName() === '') {
            return '';
        }
        $node = dom_import_simplexml($element);

        return trim((string) preg_replace('/\s+/u', ' ', $node->textContent));
    }

    private static function finish(string $text): ?string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return $text === '' ? null : mb_substr($text, 0, FoundWork::ABSTRACT_MAX);
    }
}
