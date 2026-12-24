<?php

namespace App\Atlas;

use App\Models\ConferenceAbstract;
use App\Models\Publication;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Which works are in the atlas (R9-15). The one rule for the generated files, the people and every count: published
 * publications that are reviewed or "Not reviewed yet", and public ERN abstracts.
 */
final class PublicWorks
{
    /** @return Builder<Publication> */
    public static function publications(): Builder
    {
        // An unclear work or one that does not belong is hidden already. The list of the allowed is a second lock.
        return Publication::published()->whereIn('publications.review', [Publication::REVIEWED, Publication::OPEN]);
    }

    /** @return Builder<ConferenceAbstract> */
    public static function abstracts(): Builder
    {
        return ConferenceAbstract::public();
    }

    /** The rows of `work_topics`, `work_themes`, `work_countries` or `work_researchers` that belong to a public work. */
    public static function rows(string $table): QueryBuilder
    {
        return DB::table($table)->where(fn (QueryBuilder $works) => $works
            ->where(fn (QueryBuilder $part) => $part->where('work_type', 'publication')->whereIn('work_id', self::publications()->select('publications.id')))
            ->orWhere(fn (QueryBuilder $part) => $part->where('work_type', 'abstract')->whereIn('work_id', self::abstracts()->select('conference_abstracts.id'))));
    }
}
