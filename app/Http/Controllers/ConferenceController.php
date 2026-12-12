<?php

namespace App\Http\Controllers;

use App\Conference\AbstractSearch;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\Page;
use App\Support\Markdown;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/** Conferences (R1-06): the overview, each past conference's summary, and the ERNC27 call. */
class ConferenceController extends Controller
{
    public function index(): View
    {
        $past = Conference::past()->get();
        // Which past conferences have abstracts as pages, and whether any talk has a video to show (R4-05).
        $pages = [];
        foreach (self::publicAbstracts($past->pluck('id')->all())->groupBy('conference_id') as $id => $rows) {
            $pages[$id] = ['count' => $rows->count(), 'videos' => $rows->filter(fn (ConferenceAbstract $a) => $a->showsRecording())->count()];
        }

        return view('conferences.index', [
            'featured' => Conference::featured(),
            'past' => $past,
            'pages' => $pages,
        ]);
    }

    /**
     * The public abstracts of the given conferences in the order of the book, with only the columns a list needs
     * (never the transcript).
     *
     * @param  list<int>  $conferenceIds
     * @return Collection<int, ConferenceAbstract>
     */
    private static function publicAbstracts(array $conferenceIds): Collection
    {
        return ConferenceAbstract::public()
            ->whereIn('conference_id', $conferenceIds)
            ->select(['id', 'conference_id', 'position', 'title', 'byline', 'authors', 'sections', 'keywords', 'format', 'status',
                'recording_provider', 'recording_id', 'recording_agreed', 'recording_soon'])
            ->inBookOrder()
            ->get();
    }

    public function show(Request $request, Conference $conference, ?string $tab = null): View
    {
        // A draft is answered exactly like an unknown address (R4-01).
        abort_if($conference->isDraft(), 404);

        if ($conference->status === Conference::UPCOMING) {
            // The call and, when a host is named, the registration tab. Program and sponsors come in release 4.
            if ($tab === 'registration') {
                abort_unless($conference->hasRegistration(), 404);

                return view('conferences.registration', ['conference' => $conference, 'facts' => $conference->registrationFacts()]);
            }
            abort_unless(in_array($tab, [null, 'call'], true), 404);
            $call = Page::where('slug', $conference->slug.'-call-for-abstracts')->first();

            return view('conferences.upcoming', ['conference' => $conference] + Markdown::withSections($call?->body));
        }

        // A past conference: the abstracts as pages (R4-05) when it has published ones, and the summary.
        $abstracts = self::publicAbstracts([$conference->id]);
        abort_unless(in_array($tab, [null, 'summary', 'abstracts'], true), 404);
        abort_if($tab === 'abstracts' && $abstracts->isEmpty(), 404);
        $common = ['conference' => $conference, 'abstractCount' => $abstracts->count()];

        if ($tab === 'abstracts' || ($tab === null && $abstracts->isNotEmpty())) {
            $filters = AbstractSearch::filters($request->query());
            $videos = $abstracts->filter(fn (ConferenceAbstract $a) => $a->showsRecording())->count();

            return view('conferences.abstracts', $common + [
                'filters' => $filters,
                'active' => AbstractSearch::isActive($filters),
                'list' => AbstractSearch::apply($abstracts, $filters),
                'videoCount' => $videos,
                'onlineCount' => $abstracts->filter(fn (ConferenceAbstract $a) => $a->format === 'online')->count(),
            ]);
        }

        return view('conferences.past', $common);
    }

    /** "Submit an abstract": the submission form on the current website, until release 5. */
    public function submit(Conference $conference): RedirectResponse
    {
        abort_unless($conference->status === Conference::UPCOMING, 404);

        return redirect()->away((string) config('ern.submission_url'));
    }
}
