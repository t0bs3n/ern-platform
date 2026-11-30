<?php

namespace App\Search;

use App\Models\Publication;
use Illuminate\Support\Collection;

/**
 * Finds publications (DECISIONS: "Search"). On MySQL through FULLTEXT, on SQLite (tests and
 * local copies) through LIKE. Only published entries are ever found.
 */
interface PublicationSearch
{
    /** @return Collection<int, Publication> */
    public function search(PublicationQuery $query, int $limit): Collection;

    public function count(PublicationQuery $query): int;

    /**
     * The newest dated entries matching the search, newest first (feeds, R2-13).
     *
     * @return Collection<int, Publication>
     */
    public function newest(PublicationQuery $query, int $limit): Collection;
}
