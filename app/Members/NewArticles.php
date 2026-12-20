<?php

namespace App\Members;

use App\Models\Publication;
use App\Search\PublicationQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * The tab "New articles" of the member area (R6-01): public publications that the database took in from
 * Crossref, OpenAlex or PubMed within the last 60 days. Entries added by hand, from the first import,
 * hidden or merged are never part of it.
 */
final class NewArticles
{
    public const SOURCES = ['crossref', 'openalex', 'pubmed'];

    public const PER_PAGE = 50;

    /** The day the window starts (60 days before now). */
    public static function since(): Carbon
    {
        return now()->subDays(PublicationQuery::NEW_DAYS);
    }

    /** @return Builder<Publication> */
    public static function query(): Builder
    {
        return Publication::query()->published()
            ->whereIn('source', self::SOURCES)
            ->where('added_at', '>=', self::since())
            ->orderByDesc('added_at')->orderByDesc('id');
    }

    public static function count(): int
    {
        return self::query()->toBase()->reorder()->count();
    }
}
