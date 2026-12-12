<?php

namespace App\Conference;

use App\Database\Citation;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\Publication;
use Illuminate\Support\Collection;

/**
 * What the abstract page (R4-06) works out: the citation in APA 7, the references with their DOI links,
 * the search surname of an author and the related talks. Pure helpers; nothing is stored.
 */
final class AbstractReading
{
    public const RELATED_MAX = 3;

    /** A DOI inside a reference, with or without "https://doi.org/" or "doi:" in front. */
    private const DOI_PATTERN = '~(?:https?://(?:dx\.)?doi\.org/|doi:\s*)?(10\.\d{4,9}/[^\s<>"\']+)~iu';

    /** "Anna Maria van der Berg" becomes "van der Berg": the last word, with lower-case particles before it. */
    public static function surname(string $name): string
    {
        $words = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return '';
        }
        $surname = [array_pop($words)];
        while ($words !== [] && count($words) > 1 && preg_match('/^\p{Ll}/u', end($words))) {
            array_unshift($surname, array_pop($words));
        }

        return implode(' ', $surname);
    }

    /** "Anna Maria Berg" becomes "Berg, A. M."; a single word stays as it is. */
    public static function apaName(string $name): string
    {
        $words = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($words) < 2) {
            return trim($name);
        }
        $surname = self::surname($name);
        $given = array_slice($words, 0, count($words) - count(explode(' ', $surname)));
        $initials = [];
        foreach ($given as $word) {
            $parts = array_filter(explode('-', $word), fn ($p) => $p !== '');
            $initials[] = implode('-', array_map(fn ($p) => mb_strtoupper(mb_substr($p, 0, 1)).'.', $parts));
        }

        return $surname.', '.implode(' ', $initials);
    }

    /**
     * The authors as APA 7 joins them: "A", "A, & B", "A, B, & C"; from 21 names the first 19, ". . ." and the last.
     *
     * @param  list<string>  $names
     */
    public static function apaAuthors(array $names): string
    {
        $names = array_values(array_map(self::apaName(...), array_filter(array_map('trim', array_map('strval', $names)), fn ($n) => $n !== '')));
        $count = count($names);
        if ($count <= 1) {
            return $names[0] ?? '';
        }
        if ($count > 20) {
            return implode(', ', array_slice($names, 0, 19)).', . . . '.$names[$count - 1];
        }

        return implode(', ', array_slice($names, 0, -1)).', & '.$names[$count - 1];
    }

    /** "<authors> (<year>). <title> [Abstract]. In <name> Book of Abstracts (p. <page>). Esports Research Network." */
    public static function citation(Conference $conference, ConferenceAbstract $abstract): string
    {
        $year = $conference->start_date?->format('Y') ?? '';
        $authors = self::apaAuthors($abstract->authors ?? []);
        $title = trim((string) $abstract->title).' [Abstract].';
        $book = 'In '.$conference->name.' Book of Abstracts'.($abstract->book_page ? ' (p. '.$abstract->book_page.')' : '').'. Esports Research Network.';
        $date = $year !== '' ? '('.$year.').' : '(n.d.).';

        // Without author names APA starts with the title.
        return ($authors !== '' ? $authors.' '.$date.' '.$title : $title.' '.$date).' '.$book;
    }

    /**
     * The references as rows of pieces: plain text, or a DOI (with the address it leads to), and the published
     * database entry the DOI belongs to, if any. Matched on the DOI only, never on words.
     *
     * @param  list<string>  $references
     * @return list<list<array{text: string, doi?: string, url?: string, entry?: string}>>
     */
    public static function references(array $references): array
    {
        $rows = [];
        $all = [];
        foreach ($references as $reference) {
            $pieces = [];
            $offset = 0;
            $reference = (string) $reference;
            preg_match_all(self::DOI_PATTERN, $reference, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($found as $match) {
                $whole = $match[0][0];
                $start = $match[0][1];
                // Closing punctuation after the DOI belongs to the sentence, not to the DOI.
                $trimmed = rtrim($whole, '.,;:)]}');
                $doi = Publication::normalizeDoi(rtrim($match[1][0], '.,;:)]}'));
                if ($doi === null) {
                    continue;
                }
                if ($start > $offset) {
                    $pieces[] = ['text' => substr($reference, $offset, $start - $offset)];
                }
                $pieces[] = [
                    'text' => $trimmed,
                    'doi' => $doi,
                    'url' => 'https://doi.org/'.implode('/', array_map('rawurlencode', explode('/', $doi))),
                ];
                $offset = $start + strlen($trimmed);
                $all[$doi] = true;
            }
            if ($offset < strlen($reference)) {
                $pieces[] = ['text' => substr($reference, $offset)];
            }
            $rows[] = $pieces;
        }

        $entries = $all === [] ? collect() : Publication::published()->whereIn('doi', array_keys($all))->pluck('slug', 'doi');
        foreach ($rows as &$pieces) {
            foreach ($pieces as &$piece) {
                if (isset($piece['doi']) && isset($entries[$piece['doi']])) {
                    $piece['entry'] = (string) $entries[$piece['doi']];
                }
            }
            unset($piece);
        }
        unset($pieces);

        return $rows;
    }

    /**
     * Up to three other abstracts, by shared keyword words (more than 3 letters, not "esports") in their
     * keywords and title, and by shared authors (each counts 2), as the mockup's related().
     *
     * @param  Collection<int, ConferenceAbstract>  $all  the public abstracts of the conference, in book order
     * @return Collection<int, ConferenceAbstract>
     */
    public static function related(ConferenceAbstract $abstract, Collection $all): Collection
    {
        $words = array_flip(array_filter(self::words(implode(' ', array_map('strval', $abstract->keywords ?? []))), fn ($w) => mb_strlen($w) > 3 && $w !== 'esports'));
        $mine = array_map(fn ($n) => Citation::fold(trim((string) $n)), $abstract->authors ?? []);
        $rows = [];
        foreach ($all->values() as $index => $other) {
            if ($other->id === $abstract->id) {
                continue;
            }
            $score = 0;
            foreach (self::words(implode(' ', array_map('strval', $other->keywords ?? [])).' '.$other->title) as $word) {
                if (isset($words[$word])) {
                    $score++;
                }
            }
            foreach ($mine as $name) {
                if ($name !== '' && in_array($name, array_map(fn ($n) => Citation::fold(trim((string) $n)), $other->authors ?? []), true)) {
                    $score += 2;
                }
            }
            if ($score > 0) {
                $rows[] = [$other, $score, $index];
            }
        }
        usort($rows, fn (array $a, array $b) => [$b[1], $a[2]] <=> [$a[1], $b[2]]);

        return collect(array_slice(array_column($rows, 0), 0, self::RELATED_MAX));
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        return preg_split('/[^a-z0-9]+/', Citation::fold($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
