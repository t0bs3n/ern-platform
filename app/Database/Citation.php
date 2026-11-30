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
    /** "Author, A., & Author, B. (2026). Title. Venue. https://doi.org/..." */
    public static function apa(Publication $p): string
    {
        return $p->authors.' ('.$p->year.'). '.$p->title.(preg_match('/[?!.]\z/u', $p->title) ? ' ' : '. ')
            .$p->venue.'.'.($p->doi ? ' https://doi.org/'.$p->doi : '');
    }

    public static function bibtex(Publication $p): string
    {
        $kind = ['article' => 'article', 'book' => 'book', 'chapter' => 'incollection', 'proceedings' => 'inproceedings', 'report' => 'techreport'][$p->type] ?? 'misc';
        $venue = ['article' => 'journal', 'book' => 'publisher', 'chapter' => 'booktitle', 'proceedings' => 'booktitle', 'report' => 'institution'][$p->type] ?? 'howpublished';
        $key = preg_replace('/[^a-z]/', '', self::fold(explode(',', $p->authors)[0])).$p->year;
        $authors = preg_replace('/\s*&\s*/u', ' and ', (string) preg_replace('/\.,\s*(&\s*)?/u', '. and ', $p->authors));

        return '@'.$kind.'{'.$key.",\n  author = {".$authors."},\n  title = {".$p->title."},\n  ".$venue.' = {'.$p->venue."},\n  year = {".$p->year.'}'
            .($p->doi ? ",\n  doi = {".$p->doi.'}' : '')."\n}";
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
