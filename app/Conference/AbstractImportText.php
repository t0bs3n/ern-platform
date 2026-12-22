<?php

namespace App\Conference;

/**
 * The two text rules of the abstract import (R4-08): the byline of an author line and the sections of an
 * abstract cell. Pure functions; they read nothing and write nothing. The limits are checked by
 * AbstractImportFile with AbstractLists.
 */
final class AbstractImportText
{
    /**
     * The printed line and the list of names behind "More by".
     *
     * With a semicolon, every piece is one author ("Name, Institution, Country"): the name is the text before
     * the first comma of the piece, and the printed line is written in the book style (", " between authors,
     * " and " before the last). Without a semicolon the line is kept exactly. Its names are every third piece
     * when cutting at commas and " and " gives a multiple of three pieces; otherwise the names stay empty and
     * `found` is false (a note, not a refusal).
     *
     * `problem` is set only for a semicolon line with an author without a name.
     *
     * @return array{byline: string, authors: list<string>, found: bool, problem: ?string}
     */
    public static function byline(string $cell): array
    {
        $cell = trim($cell);

        if (str_contains($cell, ';')) {
            $pieces = [];
            foreach (explode(';', $cell) as $piece) {
                $piece = trim($piece);
                if ($piece !== '') {
                    $pieces[] = $piece;
                }
            }
            $names = [];
            foreach ($pieces as $piece) {
                $names[] = trim(explode(',', $piece, 2)[0]);
            }

            return [
                'byline' => self::join($pieces),
                'authors' => $names,
                'found' => ! in_array('', $names, true),
                'problem' => in_array('', $names, true) ? 'author name missing' : null,
            ];
        }

        $parts = array_values(array_filter(
            preg_split('/\s*,\s*|\s+and\s+/', $cell) ?: [],
            fn (string $part) => trim($part) !== '',
        ));
        $names = [];
        if ($parts !== [] && count($parts) % 3 === 0) {
            for ($i = 0; $i < count($parts); $i += 3) {
                $names[] = trim($parts[$i]);
            }
        }
        $found = $names !== [] && AbstractLists::namesFit($names);

        return ['byline' => $cell, 'authors' => $found ? $names : [], 'found' => $found, 'problem' => null];
    }

    /**
     * Rows of heading and text, before AbstractLists::sections() tidies them. A line that starts with a short
     * heading and a colon ("Introduction: ...") starts a section; other lines are new paragraphs of the
     * current section. Lines before the first heading make a section without a heading.
     *
     * @return list<array{heading: string, text: string}>
     */
    public static function sections(string $abstract): array
    {
        $lines = preg_split('/\n/', self::unbold(str_replace(["\r\n", "\r"], "\n", $abstract))) ?: [];
        $rows = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $start = self::headingOf($line);
            if ($start !== null) {
                $rows[] = $start;

                continue;
            }
            if ($rows === []) {
                $rows[] = ['heading' => '', 'text' => $line];
            } else {
                $last = count($rows) - 1;
                $rows[$last]['text'] = $rows[$last]['text'] === '' ? $line : $rows[$last]['text']."\n\n".$line;
            }
        }

        return $rows;
    }

    /** The heading and the rest of a trimmed line that starts a section, or null for any other line. @return array{heading: string, text: string}|null */
    public static function headingOf(string $line): ?array
    {
        if (preg_match('/^(\p{Lu}[\p{L}\p{N} &,\-\/\'’]{0,59}):\s*(.*)$/su', $line, $m) !== 1) {
            return null;
        }
        $heading = trim($m[1]);

        return $heading !== '' && count(preg_split('/\s+/', $heading) ?: []) <= 4 ? ['heading' => $heading, 'text' => trim($m[2])] : null;
    }

    /** Removes bold marks: ** and the tags b and strong, in any case. */
    public static function unbold(string $text): string
    {
        return preg_replace('#\*\*|</?(?:b|strong)>#i', '', $text) ?? $text;
    }

    /** @param  list<string>  $pieces */
    private static function join(array $pieces): string
    {
        if (count($pieces) <= 1) {
            return $pieces[0] ?? '';
        }
        $last = array_pop($pieces);

        return implode(', ', $pieces).' and '.$last;
    }
}
