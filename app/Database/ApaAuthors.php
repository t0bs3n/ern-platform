<?php

namespace App\Database;

/**
 * Checks the author cell of the database import (R2-06): either APA persons ("Example, A., Sample, S. B., & Test, C.")
 * or one organization name. It repairs nothing and says only whether the cell is in the form. The layout is written
 * in docs/DEPLOY.md ("Importing the old database").
 */
final class ApaAuthors
{
    public const MAX_AUTHORS = 200;

    private const ORGANIZATION_MAX = 200;

    private const SUFFIXES = ['Jr.', 'Sr.', 'II', 'III', 'IV'];

    /** One person: "van der Example, J." or "Sample, J., Jr.". Initials after the comma, never a first name. */
    private const PERSON = '/^[\p{L}][\p{L}\p{M}\'’ .\-]*[\p{L}\p{M}], \p{Lu}\p{M}*\p{Ll}?\.(?:[ \-]?\p{Lu}\p{M}*\p{Ll}?\.)*(?:, (?:Jr\.|Sr\.|II|III|IV))?$/u';

    /** The APA ellipsis before the last of 21 or more authors. */
    private const ELLIPSIS = '/,\s(?:\.\s\.\s\.|\.\.\.|…)\s/u';

    /** Null when the cell is in the form, else a short fixed reason (never part of the cell). */
    public static function problem(string $cell): ?string
    {
        $cell = trim($cell);
        if ($cell === '') {
            return 'empty';
        }

        // One organization name: no comma, no semicolon, no ampersand, at least one letter. Persons joined by "and" with
        // initials ("Example A. and Sample B.") are not an organization; an organization may hold "and" ("Sport and Health").
        $personsWithAnd = preg_match('/\p{Lu}\./u', $cell) === 1
            && preg_match('/(?<![\p{L}\p{M}])(?:and|und)(?![\p{L}\p{M}])/iu', $cell) === 1;
        if (! $personsWithAnd && ! preg_match('/[,;&]/u', $cell) && preg_match('/\p{L}/u', $cell) === 1 && mb_strlen($cell) <= self::ORGANIZATION_MAX) {
            return null;
        }

        if (str_contains($cell, ';') || preg_match('/\d/u', $cell) === 1
            || preg_match('/(?<![\p{L}\p{M}])(?:and|und)(?![\p{L}\p{M}])/iu', $cell) === 1
            || substr_count($cell, '&') > 1) {
            return 'not in APA form';
        }

        $etAl = false;
        if (str_ends_with($cell, ', et al.')) {
            $etAl = true;
            $cell = substr($cell, 0, -strlen(', et al.'));
        }

        $last = null;
        if (str_contains($cell, '&')) {
            $pieces = explode(', & ', $cell);
            if (count($pieces) !== 2) {
                return 'not in APA form';
            }
            [$cell, $last] = $pieces;
        } elseif (preg_match(self::ELLIPSIS, $cell) === 1) {
            $pieces = preg_split(self::ELLIPSIS, $cell, 2);
            if ($pieces === false || count($pieces) !== 2) {
                return 'not in APA form';
            }
            [$cell, $last] = $pieces;
        }

        $authors = self::split($cell);
        if ($last !== null) {
            $authors = array_merge($authors, self::split($last));
        } elseif (count($authors) !== 1 && ! $etAl) {
            return 'not in APA form';
        }

        if ($authors === [] || count($authors) > self::MAX_AUTHORS) {
            return 'not in APA form';
        }
        foreach ($authors as $author) {
            if (preg_match(self::PERSON, $author) !== 1) {
                return 'not in APA form';
            }
        }

        return null;
    }

    /**
     * The authors of a line that problem() accepts, and whether it leaves some out ("et al." or an ellipsis).
     *
     * @return array{names: list<string>, more: bool}
     */
    public static function names(string $line): array
    {
        $line = trim($line);
        $more = str_ends_with($line, ', et al.');
        $line = $more ? substr($line, 0, -strlen(', et al.')) : $line;
        $names = [];
        foreach (preg_split(self::ELLIPSIS, $line, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $index => $part) {
            $more = $more || $index > 0;
            foreach (explode(', & ', $part) as $piece) {
                array_push($names, ...self::split($piece));
            }
        }

        return ['names' => $names, 'more' => $more];
    }

    /**
     * The authors of a list: cut after "A., " and let Jr., Sr., II, III and IV join the author before them.
     *
     * @return list<string>
     */
    private static function split(string $text): array
    {
        $parts = preg_split('/(?<=\.),\s/u', $text) ?: [];
        $authors = [];
        foreach ($parts as $part) {
            if (in_array($part, self::SUFFIXES, true) && $authors !== []) {
                $authors[count($authors) - 1] .= ', '.$part;

                continue;
            }
            $authors[] = $part;
        }

        return $authors;
    }
}
