<?php

namespace App\Http\Controllers;

use App\Atlas\Topics;
use App\Models\Publication;
use App\Search\PublicationQuery;
use App\Search\PublicationSearch;
use App\Search\TopicCounts;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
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
        // "N entries, M of them reviewed" (R9-07): only while the database holds works nobody has checked.
        $unreviewed = Publication::published()->where('review', Publication::OPEN)->exists();
        $foundReviewed = $unreviewed && ! $query->reviewed && $found > 0
            ? $search->count(PublicationQuery::fromArray(['reviewed' => '1'] + $query->toParams(), $member))
            : null;

        return view('database.index', [
            'query' => $query,
            'results' => EloquentCollection::make($search->search($query, $limit))->load('workTopics'),
            'found' => $found,
            'total' => $total,
            'unreviewed' => $unreviewed,
            'foundReviewed' => $foundReviewed,
            'more' => $more,
            'nextMore' => $found > $limit && $limit < self::MOST ? $more + 1 : null,
            'nextCount' => min(self::MORE_STEP, $found - $limit),
            'member' => $member,
            'newSince' => now()->subDays(PublicationQuery::NEW_DAYS),
            'topics' => TopicCounts::topics(),
            'themes' => self::themeGroups($query),
            'languages' => Publication::published()->selectRaw('language, count(*) as n')->groupBy('language')->orderBy('language')->pluck('n', 'language'),
            'lastUpdated' => Publication::published()->max('checked_at'),
        ]);
    }

    /**
     * The choices of the "Theme" filter (R9-04): the themes that entries of the chosen topic have, under the name of their
     * topic; games and genres last. A chosen theme always stands in it. Empty without a topic and a theme.
     *
     * @return array<string, array<string, int>>
     */
    private static function themeGroups(PublicationQuery $query): array
    {
        $counts = $query->topic !== null ? TopicCounts::themes($query->topic) : [];
        if ($query->theme !== null && ! isset($counts[$query->theme])) {
            $counts[$query->theme] = $query->topic !== null ? 0 : Publication::published()->aboutTheme($query->theme)->count();
        }

        $groups = [];
        foreach ([...($query->topic !== null ? PublicationQuery::topicKeys($query->topic) : Topics::keys()), null] as $topic) {
            $themes = array_filter($counts, fn (string $key) => Topics::topicOfTheme($key) === $topic, ARRAY_FILTER_USE_KEY);
            if ($themes !== []) {
                $groups[$topic === null ? 'Games and genres' : (string) Topics::label($topic)] = $themes;
            }
        }

        return $groups;
    }

    /**
     * The feed of new entries (R2-13), of all or of one search: the same address parameters as
     * the search page. Public content only, never the members' "New" view.
     */
    public function feed(Request $request, PublicationSearch $search): Response
    {
        $query = PublicationQuery::fromRequest($request);

        return response()
            ->view('database.feed', ['query' => $query, 'entries' => EloquentCollection::make($search->newest($query, 30))->load('workTopics')], 200)
            ->header('Content-Type', 'application/rss+xml; charset=UTF-8')
            // The same for everyone and without cookies: feed readers may keep it for 15 minutes.
            ->header('Cache-Control', 'public, max-age=900');
    }

    /**
     * The page of one publication (R2-04). Hidden entries do not exist for the public; a merged
     * entry leads permanently to the one that was kept, so shared links keep working.
     */
    public function show(string $slug): View|RedirectResponse
    {
        $publication = Publication::where('slug', $slug)->firstOrFail();

        for ($hops = 0; $publication->status === Publication::MERGED && $publication->merged_into_id && $hops < 5; $hops++) {
            $publication = Publication::findOrFail($publication->merged_into_id);
        }
        if ($publication->slug !== $slug && $publication->isPublished()) {
            return redirect()->route('database.show', $publication->slug, 301);
        }
        abort_unless($publication->isPublished(), 404);

        return view('database.show', ['publication' => $publication]);
    }

    /** "Details from" in "About this entry", by source (R2-04). */
    public static function sourceLabel(string $source): string
    {
        return [
            'crossref' => 'The publisher, through Crossref',
            'openalex' => 'OpenAlex',
            'pubmed' => 'PubMed',
            'manual' => 'Entered by hand',
            'import' => 'The earlier ERN database',
            'literature' => 'The ERN literature database',
        ][$source] ?? 'Entered by hand';
    }
}
