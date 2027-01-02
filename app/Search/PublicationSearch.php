<?php

namespace App\Search;

use App\Models\Publication;
use Carbon\CarbonInterface;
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

    /**
     * The published entries matching the search that were added after `$from` and up to and including `$to`, newest first (the
     * saved-search e-mail, R6-08). Entries without a date are never in it.
     *
     * @return Collection<int, Publication>
     */
    public function addedBetween(PublicationQuery $query, CarbonInterface $from, CarbonInterface $to, int $limit): Collection;

    /**
     * The ids of all entries that `addedBetween()` finds without its limit, in no order.
     *
     * @return list<int>
     */
    public function idsAddedBetween(PublicationQuery $query, CarbonInterface $from, CarbonInterface $to): array;
}
