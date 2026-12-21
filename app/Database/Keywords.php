<?php

namespace App\Database;

/**
 * The keywords of a publication (R2-27): plain words or short phrases, kept as one text "a; b; c".
 * The import and the editor both go through here, so both store the same form. A comma is refused, not
 * repaired: a phrase such as "Smith, J." or a list pasted with commas must not be cut apart by guesswork.
 */
final class Keywords
{
    public const MAX = 12;

    public const MAX_LENGTH = 60;

    /** The problem words, as the import reports them (a row number and these words, never the cell). */
    public const IMPORT_WORDS = [
        'comma' => 'comma in keywords (use semicolons)',
        'too_many' => 'more than 12 keywords',
        'too_long' => 'keyword longer than 60 characters',
        'no_letters' => 'keyword without letters or digits',
    ];

    /** The same problems, as the editor says them. */
    public const MESSAGES = [
        'comma' => 'Separate keywords with semicolons, not commas.',
        'too_many' => 'Enter at most 12 keywords.',
        'too_long' => 'Keep each keyword to 60 characters.',
        'no_letters' => 'Each keyword needs letters or digits.',
    ];

    /**
     * Splits on semicolons, folds runs of white space, drops empty parts and repeats (capitals do not count,
     * the first spelling stays), keeps the order.
     *
     * @return list<string>
     */
    public static function split(?string $text): array
    {
        $words = [];
        $seen = [];
        foreach (explode(';', (string) $text) as $part) {
            $word = trim((string) preg_replace('/\s+/u', ' ', $part));
            $key = mb_strtolower($word);
            if ($word === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $words[] = $word;
        }

        return $words;
    }

    /**
     * @return array{0: ?string, 1: ?string} the value to store (null when nothing is left) and the problem key
     *                                       (comma, too_many, too_long or no_letters), or null
     */
    public static function parse(?string $text): array
    {
        $words = self::split($text);
        foreach ($words as $word) {
            if (str_contains($word, ',')) {
                return [null, 'comma'];
            }
        }
        if (count($words) > self::MAX) {
            return [null, 'too_many'];
        }
        foreach ($words as $word) {
            if (mb_strlen($word) > self::MAX_LENGTH) {
                return [null, 'too_long'];
            }
            if (preg_match('/[\p{L}\p{N}]/u', $word) !== 1) {
                return [null, 'no_letters'];
            }
        }

        return [$words === [] ? null : implode('; ', $words), null];
    }
}
