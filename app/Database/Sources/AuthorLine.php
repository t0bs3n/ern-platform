<?php

namespace App\Database\Sources;

/**
 * Writes authors in the form of the database (R2-15): "Ayhan, S., & Gönültaş, S.". Each person is
 * [family name, given names] or [organization name, null].
 */
final class AuthorLine
{
    /** Surname particles of OpenAlex display names: "Ruben van der Berg" is "van der Berg, R.". */
    private const PARTICLES = ['de', 'da', 'dos', 'das', 'del', 'der', 'di', 'du', 'la', 'le', 'van', 'von', 'ten', 'ter'];

    /** @param  list<array{0: string, 1: ?string}>  $people */
    public static function format(array $people): string
    {
        $names = [];
        foreach ($people as [$family, $given]) {
            $family = trim((string) preg_replace('/\s+/u', ' ', $family));
            if ($family === '') {
                continue;
            }
            $initials = self::initials((string) $given);
            $names[] = $initials === '' ? $family : $family.', '.$initials;
        }

        $count = count($names);
        if ($count === 0) {
            return '';
        }
        if ($count === 1) {
            return $names[0];
        }
        // APA 7: more than 20 authors give the first 19, an ellipsis and the last one.
        if ($count > 20) {
            return implode(', ', array_slice($names, 0, 19)).', . . . '.$names[$count - 1];
        }

        return implode(', ', array_slice($names, 0, -1)).', & '.$names[$count - 1];
    }

    /** "Jean-Luc Marie" gives "J.-L. M."; "HC" (PubMed initials) gives "H. C.". */
    public static function initials(string $given): string
    {
        $given = trim($given);
        if ($given === '') {
            return '';
        }
        if (preg_match('/^\p{Lu}+$/u', $given)) {
            return implode(' ', array_map(fn ($letter) => $letter.'.', mb_str_split($given)));
        }

        $words = [];
        foreach (preg_split('/\s+/u', $given) ?: [] as $word) {
            $parts = [];
            foreach (explode('-', $word) as $part) {
                $part = trim($part, '.');
                if ($part !== '') {
                    $parts[] = mb_strtoupper(mb_substr($part, 0, 1)).'.';
                }
            }
            if ($parts) {
                $words[] = implode('-', $parts);
            }
        }

        return implode(' ', $words);
    }

    /**
     * OpenAlex gives only the whole name. The last word is the family name, with any lowercase
     * particles before it. Names like "Dos Santos Quaresma" may come out wrong; the Database Lead
     * corrects them before an entry is published.
     *
     * @return array{0: string, 1: ?string}
     */
    public static function splitDisplayName(string $name): array
    {
        $words = preg_split('/\s+/u', trim($name)) ?: [];
        if (count($words) < 2) {
            return [trim($name), null];
        }

        $family = [array_pop($words)];
        while (count($words) > 1 && in_array(end($words), self::PARTICLES, true)) {
            array_unshift($family, array_pop($words));
        }

        return [implode(' ', $family), implode(' ', $words)];
    }
}
