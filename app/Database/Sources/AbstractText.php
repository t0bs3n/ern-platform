<?php

namespace App\Database\Sources;

use App\Support\PlainText;
use SimpleXMLElement;

/** Turns the abstracts and titles of the three sources into plain text (R2-15). */
final class AbstractText
{
    /** Crossref sends JATS markup: "<jats:title>Abstract</jats:title><jats:p>Text</jats:p>". */
    public static function fromJats(?string $text): ?string
    {
        if ($text === null || trim($text) === '') {
            return null;
        }
        $text = (string) preg_replace('#^\s*<jats:title>\s*Abstract\s*</jats:title>#i', '', $text);

        return self::finish(self::plain($text));
    }

    /** Tags out, entities decoded, and tags out again: "&lt;b&gt;" must not come back as "<b>". "p&lt;0.05" stays "p<0.05". */
    private static function plain(string $text): string
    {
        $text = PlainText::withoutTags((string) preg_replace('#</#', ' </', $text));
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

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

        return self::finish(self::plain(implode(' ', $words)));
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
