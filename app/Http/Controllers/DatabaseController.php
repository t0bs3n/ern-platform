<?php

namespace App\Http\Controllers;

use App\Models\Publication;
use App\Search\PublicationQuery;
use App\Search\PublicationSearch;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The public research database (release 2). */
class DatabaseController extends Controller
{
    public const FIRST_PAGE = 20;

    public const MORE_STEP = 30;

    public const MOST = 320;

    /**
     * The "Show 30 more" step and the number of rows it shows: 20, 50, ... at most 320.
     *
     * @return array{0: int, 1: int}
     */
    public static function page(mixed $more): array
    {
        $step = min(max(is_numeric($more) ? (int) $more : 0, 0), intdiv(self::MOST - self::FIRST_PAGE, self::MORE_STEP));

        return [$step, min(self::MOST, self::FIRST_PAGE + $step * self::MORE_STEP)];
    }

    /** The search page (R2-03): one GET form, every result opens in place. */
    public function index(Request $request, PublicationSearch $search): View
    {
        // "New" is for members only; for everyone else the filter does not exist.
        $member = (bool) $request->user()?->can('use-member-area');
        $query = PublicationQuery::fromRequest($request, $member);
        [$more, $limit] = self::page($request->query('more'));

        $total = Publication::published()->count();
        $found = $query->isEmpty() ? $total : $search->count($query);

        return view('database.index', [
            'query' => $query,
            'results' => $search->search($query, $limit),
            'found' => $found,
            'total' => $total,
            'more' => $more,
            'nextMore' => $found > $limit && $limit < self::MOST ? $more + 1 : null,
            'nextCount' => min(self::MORE_STEP, $found - $limit),
            'member' => $member,
            'newSince' => now()->subDays(PublicationQuery::NEW_DAYS),
            'topics' => Publication::published()->whereNotNull('topic')->selectRaw('topic, count(*) as n')->groupBy('topic')->orderBy('topic')->pluck('n', 'topic'),
            'languages' => Publication::published()->selectRaw('language, count(*) as n')->groupBy('language')->orderBy('language')->pluck('n', 'language'),
            'lastUpdated' => Publication::published()->max('checked_at'),
        ]);
    }
}
