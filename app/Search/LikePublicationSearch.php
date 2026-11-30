<?php

namespace App\Search;

use Illuminate\Database\Eloquent\Builder;

/** The simple search for SQLite: tests and local copies (DECISIONS: "Search"). */
final class LikePublicationSearch extends BasePublicationSearch
{
    protected function matchWords(Builder $builder, array $words): bool
    {
        $this->likeWords($builder, $words);

        return false;
    }
}
