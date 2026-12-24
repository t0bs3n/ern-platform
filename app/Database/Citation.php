<?php

namespace App\Database;

use App\Models\Publication;
use Normalizer;

/**
 * The citations of a publication, exactly as the mockup writes them (js/30-db.js: apa, bibtex,
 * surnames), so that what people copy matches the specification character for character.
 */
final class Citation
{
    /** Kinds that APA 7 names in square brackets after the title (R2-06, R9-03). */
    private const BRACKETS = ['working_paper' => 'Working paper', 'preprint' => 'Preprint', 'abstract' => 'Conference abstract'];

    /** "Author, A., & Author, B. (2026). Title. Venue. https://doi.org/..." An empty venue is left out with its point (R9-03). */
    public static function apa(Publication $p): string
    {
        $venue = trim((string) $p->venue);
        $start = $p->authors.' ('.$p->year.'). '.$p->title;
        $place = $venue === '' ? '' : ' '.$venue.'.';

        if ($p->type === 'thesis') {
            return $start.' ['.($venue === '' ? 'Thesis' : $venue).'].'.self::link($p);
        }
        if (isset(self::BRACKETS[$p->type])) {
            return $start.' ['.self::BRACKETS[$p->type].'].'.$place.self::link($p);
        }

        return $start.(preg_match('/[?!.]\z/u', $p->title) ? '' : '.').$place
            .($p->type === 'other' || $p->doi ? self::link($p) : '');
    }

    /** The DOI as an address, or else the https address, with a space in front; empty when there is neither. */
    private static function link(Publication $p): string
    {
        if ($p->doi) {
            return ' https://doi.org/'.$p->doi;
        }

        return $p->url ? ' '.$p->url : '';
    }

    public static function bibtex(Publication $p): string
    {
        $venue = trim((string) $p->venue);
        [$kind, $field, $place] = match ($p->type) {
            'article' => ['article', 'journal', $venue],
            'book' => ['book', 'publisher', $venue],
            'chapter' => ['incollection', 'booktitle', $venue],
            'proceedings' => ['inproceedings', 'booktitle', $venue],
            'report', 'working_paper' => ['techreport', 'institution', $venue],
            'thesis' => self::thesis($venue),
            'abstract' => [$venue === '' ? 'misc' : 'inproceedings', 'booktitle', $venue],
            default => ['misc', 'howpublished', $venue],
        };
        $note = match (true) {
            $p->type === 'preprint' => 'Preprint',
            $p->type === 'abstract' => 'Conference abstract',
            $p->type === 'thesis' && $kind === 'misc' => 'Thesis',
            default => null,
        };
        $key = preg_replace('/[^a-z]/', '', self::fold(explode(',', $p->authors)[0])).$p->year;
        $authors = preg_replace('/\s*&\s*/u', ' and ', (string) preg_replace('/\.,\s*(&\s*)?/u', '. and ', $p->authors));

        return '@'.$kind.'{'.$key.",\n  author = {".$authors."},\n  title = {".$p->title.'},'
            .($place !== '' ? "\n  ".$field.' = {'.$place.'},' : '')."\n  year = {".$p->year.'}'
            .($p->type === 'working_paper' ? ",\n  type = {Working paper}" : '')
            .($note !== null ? ",\n  note = {".$note.'}' : '')
            .($p->doi ? ",\n  doi = {".$p->doi.'}' : '')
            .(! $p->doi && $p->url && in_array($p->type, ['preprint', 'abstract', 'other'], true) ? ",\n  url = {".$p->url.'}' : '')."\n}";
    }

    /**
     * "Doctoral dissertation, University of X" becomes a phdthesis of that school. A venue that names no degree
     * ("Thesis, University of X", or none) is not called a master's thesis.
     *
     * @return array{string, string, string}
     */
    private static function thesis(string $venue): array
    {
        $kind = match (true) {
            str_starts_with($venue, 'Doctoral dissertation') => 'phdthesis',
            preg_match("/\A(Master|Bachelor)['’]s thesis/u", $venue) === 1 => 'mastersthesis',
            default => null,
        };

        return $kind === null ? ['misc', 'howpublished', $venue] : [$kind, 'school', str_contains($venue, ', ') ? explode(', ', $venue, 2)[1] : $venue];
    }

    /**
     * The surnames in the author line, at most six ("More by").
     *
     * @return list<string>
     */
    public static function surnames(Publication $p): array
    {
        $parts = explode('|', (string) preg_replace('/\s*&\s*/u', '|', (string) preg_replace('/\.,\s*(&\s*)?/u', '.|', $p->authors)));
        $names = array_map(fn ($n) => trim(explode(',', $n)[0]), $parts);

        return array_slice(array_values(array_filter($names, fn ($n) => $n !== '' && mb_strlen($n) < 30)), 0, 6);
    }

    /** Small letters without accents, like the mockup's fold(). */
    public static function fold(string $text): string
    {
        // Needs PHP's intl extension (composer.json requires it), so keys never change silently.
        $decomposed = (string) Normalizer::normalize(mb_strtolower($text), Normalizer::FORM_KD);

        return (string) preg_replace('/[\x{0300}-\x{036f}]/u', '', $decomposed);
    }
}
