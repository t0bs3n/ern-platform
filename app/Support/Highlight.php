<?php

namespace App\Support;

use Illuminate\Support\HtmlString;

/**
 * Marks the search words in a text with <mark> (R2-03). Everything else is escaped, so the
 * result is safe to print with {{ }} as it is an HtmlString.
 */
final class Highlight
{
    /** @param list<string> $words */
    public static function mark(string $text, array $words): HtmlString
    {
        // Like the mockup's hl(): words shorter than three letters are not marked.
        $words = array_values(array_filter($words, fn ($w) => mb_strlen($w) >= 3));
        if ($words === []) {
            return new HtmlString(e($text));
        }

        $pattern = '/('.implode('|', array_map(fn ($w) => preg_quote($w, '/'), $words)).')/iu';
        $parts = preg_split($pattern, $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];

        $html = '';
        foreach ($parts as $i => $part) {
            $html .= $i % 2 === 1 ? '<mark>'.e($part).'</mark>' : e($part);
        }

        return new HtmlString($html);
    }
}
