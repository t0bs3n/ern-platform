<?php

namespace App\Teaching;

use App\Database\Citation;

/**
 * The search words of the transcript box (R3-07), as the mockup's trHtml(): the query is folded (small letters,
 * no accents), split on everything that is not a letter or a digit, words of one character are dropped, and a
 * passage matches when it holds every word. An empty query matches every passage. At most 10 words count.
 */
final class TranscriptSearch
{
    public const QUERY_MAX = 100;

    public const WORDS_MAX = 10;

    /** @return list<string> */
    public static function words(string $query): array
    {
        $query = mb_substr(trim($query), 0, self::QUERY_MAX);
        $parts = preg_split('/[^\p{L}\p{N}]+/u', Citation::fold($query), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_slice(array_values(array_filter($parts, fn (string $w): bool => mb_strlen($w) > 1)), 0, self::WORDS_MAX);
    }

    /**
     * Which passages match.
     *
     * @param  list<array{0: int, 1: string}>  $passages
     * @param  list<string>  $words
     * @return list<bool>
     */
    public static function filter(array $passages, array $words): array
    {
        $out = [];
        foreach ($passages as [, $text]) {
            $folded = Citation::fold($text);
            $match = true;
            foreach ($words as $word) {
                if (! str_contains($folded, $word)) {
                    $match = false;
                    break;
                }
            }
            $out[] = $match;
        }

        return $out;
    }
}
