<?php

namespace App\Search;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The search on the server: MySQL's full-text index over title, authors, venue, summary, abstract and keywords,
 * every word required, best match first. Words the index cannot hold (shorter than three
 * letters, or what the server sets, or on MySQL's list of stop words) are searched with LIKE
 * instead. Only the start of a word matches ("sport" does not find "esports"); the LIKE search
 * of SQLite finds parts of words.
 */
final class FulltextPublicationSearch extends BasePublicationSearch
{
    /** InnoDB's default stop words: the full-text index ignores them. */
    private const STOPWORDS = ['a', 'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'de', 'en', 'for', 'from', 'how', 'i', 'in', 'is', 'it', 'la', 'of', 'on', 'or', 'that', 'the', 'this', 'to', 'was', 'what', 'when', 'where', 'who', 'will', 'with', 'und', 'www'];

    private static ?int $minLength = null;

    /** The shortest word the server's index holds (InnoDB's innodb_ft_min_token_size, usually 3). */
    public static function minimumWordLength(): int
    {
        if (self::$minLength === null) {
            try {
                self::$minLength = max(1, (int) (DB::selectOne('SELECT @@innodb_ft_min_token_size AS n')->n ?? 3));
            } catch (\Throwable) {
                self::$minLength = 3;
            }
        }

        return self::$minLength;
    }

    protected function matchWords(Builder $builder, array $words): bool
    {
        $min = self::minimumWordLength();
        $indexed = array_values(array_filter($words, fn ($w) => mb_strlen($w) >= $min && mb_strlen($w) <= 84 && ! in_array($w, self::STOPWORDS, true)));
        $this->likeWords($builder, array_values(array_diff($words, $indexed)));

        if ($indexed === []) {
            return false;
        }

        // Words are letters and digits only (PublicationQuery::words), so no operator can slip in.
        $against = implode(' ', array_map(fn ($w) => '+'.$w.'*', $indexed));
        $columns = implode(', ', self::SEARCHED);
        $builder->whereRaw('MATCH('.$columns.') AGAINST(? IN BOOLEAN MODE)', [$against])
            ->selectRaw('MATCH('.$columns.') AGAINST(? IN BOOLEAN MODE) AS relevance', [$against]);

        return true;
    }
}
