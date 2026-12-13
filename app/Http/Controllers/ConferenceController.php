<?php

namespace App\Http\Controllers;

use App\Conference\AbstractReading;
use App\Conference\AbstractSearch;
use App\Conference\AuthorClaims;
use App\Conference\MemberAgenda;
use App\Conference\PdfJs;
use App\Conference\ProgramPage;
use App\Http\Middleware\SecurityHeaders;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceSession;
use App\Models\Page;
use App\Support\Input;
use App\Support\Markdown;
use App\Teaching\AbstractLink;
use App\Teaching\Transcript;
use App\Teaching\TranscriptSearch;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/** Conferences (R1-06): the overview, each past conference's summary, and the ERNC27 call. */
class ConferenceController extends Controller
{
    public function index(): View
    {
        $past = Conference::past()->get();
        // The link of the badge "Abstracts (PDF)" (R4-19): the Book tab, for a conference with a file or an old link.
        $books = $past->mapWithKeys(fn (Conference $c) => [$c->id => $c->bookLink() !== null]);
        // Which past conferences have abstracts as pages, and whether any talk has a video to show (R4-05).
        $pages = [];
        foreach (self::publicAbstracts($past->pluck('id')->all())->groupBy('conference_id') as $id => $rows) {
            $pages[$id] = ['count' => $rows->count(), 'videos' => $rows->filter(fn (ConferenceAbstract $a) => $a->showsRecording())->count()];
        }

        return view('conferences.index', [
            'featured' => Conference::featured(),
            'past' => $past,
            'pages' => $pages,
            'books' => $books,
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

    public function show(Request $request, Conference $conference, ?string $tab = null): View|Response
    {
        // A draft is answered exactly like an unknown address (R4-01).
        abort_if($conference->isDraft(), 404);

        if ($conference->status === Conference::UPCOMING) {
            // The call, the Program tab (R4-13), the registration tab when a host is named, and the Sponsors tab when a sponsor is shown (R4-20).
            if ($tab === 'sponsors') {
                abort_if($conference->shownSponsors()->isEmpty(), 404);

                return view('conferences.sponsors', ['conference' => $conference, 'programTab' => true]);
            }
            if ($tab === 'program') {
                return $this->program($request, $conference, ['programTab' => true]);
            }
            if ($tab === 'registration') {
                abort_unless($conference->hasRegistration(), 404);

                return view('conferences.registration', ['conference' => $conference, 'facts' => $conference->registrationFacts()]);
            }
            abort_unless(in_array($tab, [null, 'call'], true), 404);
            $call = Page::where('slug', $conference->slug.'-call-for-abstracts')->first();

            return view('conferences.upcoming', ['conference' => $conference, 'programTab' => true] + Markdown::withSections($call?->body));
        }

        // A past conference: the abstracts as pages (R4-05) when it has published ones, and the summary.
        $abstracts = self::publicAbstracts([$conference->id]);
        // The Book of Abstracts as a file or, until it is uploaded, as the link to the current website (R4-19).
        $book = $conference->bookLink();
        abort_unless(in_array($tab, [null, 'summary', 'abstracts', 'book', 'program', 'sponsors'], true), 404);
        // Past conferences keep their sponsors as a record (R4-20); without a shown sponsor there is no tab.
        abort_if($tab === 'sponsors' && $conference->shownSponsors()->isEmpty(), 404);
        abort_if($tab === 'abstracts' && $abstracts->isEmpty(), 404);
        abort_if($tab === 'book' && $book === null, 404);
        // The Program tab of a past conference exists only for a published program with something in it (R4-13).
        $sessions = ProgramPage::sessions($conference);
        $hasProgram = $sessions->contains(fn ($session) => $session->slots->isNotEmpty());
        abort_if($tab === 'program' && ! $hasProgram, 404);
        $common = ['conference' => $conference, 'abstractCount' => $abstracts->count(), 'book' => $book, 'programTab' => $hasProgram];

        if ($tab === 'program') {
            return $this->program($request, $conference, $common, $sessions);
        }

        if ($tab === 'sponsors') {
            return view('conferences.sponsors', $common);
        }

        if ($tab === 'book') {
            // The viewer only for a stored file: with just the old link there is nothing of ours to fetch (R4-32). Its page also gets
            // the policy with `worker-src 'self'`; any other tab or answer keeps the site policy.
            $viewer = $book['own'] ? ['module' => PdfJs::moduleUrl(), 'worker' => PdfJs::workerUrl(), 'src' => route('conferences.book-pdf', $conference->slug, false)] : null;
            $response = response()->view('conferences.book', $common + ['viewer' => $viewer]);
            if ($viewer !== null) {
                $response->headers->set('Content-Security-Policy', SecurityHeaders::BOOK_VIEWER_CSP);
            }

            return $response;
        }

        if ($tab === 'abstracts' || ($tab === null && $abstracts->isNotEmpty())) {
            // The days of the published program join the filters (R4-13); the session line comes from the slot.
            $placements = ProgramPage::placements($conference, $abstracts);
            $dayCounts = array_count_values(array_column($placements, 'day'));
            ksort($dayCounts);
            $filters = AbstractSearch::filters($request->query(), array_keys($dayCounts));
            $videos = $abstracts->filter(fn (ConferenceAbstract $a) => $a->showsRecording())->count();

            return view('conferences.abstracts', $common + [
                'filters' => $filters,
                'active' => AbstractSearch::isActive($filters),
                'list' => AbstractSearch::apply($abstracts, $filters, $placements),
                'lines' => array_map(fn (array $p) => $p['short'], $placements),
                'dayCounts' => $dayCounts,
                'videoCount' => $videos,
                'onlineCount' => $abstracts->filter(fn (ConferenceAbstract $a) => $a->format === 'online')->count(),
            ]);
        }

        return view('conferences.past', $common);
    }

    /**
     * The Program tab (R4-13) of an upcoming or a past conference: by day, session and room. Before the program is
     * published an upcoming conference shows the frame text instead. The agenda buttons come in R4-14.
     *
     * @param  array<string, mixed>  $common
     * @param  Collection<int, ConferenceSession>|null  $sessions
     */
    private function program(Request $request, Conference $conference, array $common, ?Collection $sessions = null): View
    {
        $title = $conference->name.': Program';
        if (! $conference->programIsPublished()) {
            // Only an upcoming conference reaches this point: a past one without a program has no tab.
            return view('conferences.program', $common + [
                'conference' => $conference, 'published' => false, 'title' => $title, 'agenda' => null,
                'example' => ProgramPage::newestPastWithProgram(),
            ]);
        }
        $sessions ??= ProgramPage::sessions($conference);
        $days = ProgramPage::days($conference, $sessions);
        $day = ProgramPage::chooseDay($days, $request->query('day'));

        // The personal agenda (R4-14): only for a member, and only while the agenda is open. Everyone else sees the plain program.
        $member = $request->user();
        $agenda = null;
        if ($member !== null && $member->can('use-member-area') && MemberAgenda::isOpen($conference)) {
            $mine = $request->query('mine') === '1';
            $own = MemberAgenda::slots($member, $conference);
            if ($mine) {
                // Only the agenda talks, copied so that the day chips (worked out from the whole program) stay.
                $sessions = $sessions->map(function (ConferenceSession $session) use ($own) {
                    $copy = clone $session;
                    $copy->setRelation('slots', $session->slots->filter(fn ($slot) => $own->contains('id', $slot->id))->values());

                    return $copy;
                })->filter(fn (ConferenceSession $session) => $session->slots->isNotEmpty())->values();
            }
            $pairs = $day === '' ? [] : MemberAgenda::clashes($own, $conference, $day);
            $agenda = [
                'ids' => $own->mapWithKeys(fn ($slot) => [$slot->id => true])->all(),
                'count' => $own->count(),
                'mine' => $mine,
                'clashes' => array_slice($pairs, 0, ConferenceAgendaController::MAX_NOTICES),
                'moreClashes' => max(0, count($pairs) - ConferenceAgendaController::MAX_NOTICES),
            ];
        }

        // The agenda of a guest (R4-15) lives in the browser: the page only names the public slots of this conference.
        // An account without the member area gets neither the member's nor the guest's controls.
        $guestAgenda = null;
        if ($member === null && MemberAgenda::isOpen($conference)) {
            $guestAgenda = [
                'slots' => MemberAgenda::publicSlots($conference)->orderBy('conference_slots.id')->pluck('conference_slots.id')->map(fn ($id) => (int) $id)->all(),
                'mine' => $request->query('mine') === '1',
            ];
        }

        return view('conferences.program', $common + [
            'conference' => $conference, 'published' => true, 'title' => $title,
            'days' => $days, 'day' => $day, 'cards' => ProgramPage::cardsFor($conference, $sessions, $day),
            'agenda' => $agenda, 'guestAgenda' => $guestAgenda,
        ]);
    }

    /**
     * One abstract (R4-06). Looked up inside its conference; a draft conference, a draft or hidden abstract
     * and an abstract of another conference answer 404 exactly like an unknown address.
     */
    public function abstract(Request $request, string $slug, string $id): View
    {
        $conference = Conference::where('slug', $slug)->first();
        abort_if($conference === null || $conference->isDraft(), 404);

        // The whole book in order, without the transcript: previous, next and related come from it.
        $book = self::publicAbstracts([$conference->id]);
        $abstract = $book->firstWhere('id', (int) $id);
        abort_if($abstract === null, 404);
        // The one row, without the transcript (R4-10 loads it when it needs it). Its conference is known to be public, so the relation is not read again.
        $abstract = ConferenceAbstract::public()->where('conference_id', $conference->id)->whereKey($abstract->id)
            ->select(['id', 'conference_id', 'ref', 'position', 'title', 'byline', 'authors', 'sections', 'keywords', 'references', 'format', 'book_page', 'status',
                'recording_provider', 'recording_id', 'recording_minutes', 'recording_soon', 'recording_agreed', 'recording_agreed_source', 'recording_agreed_on',
                'transcript_checked', 'created_at', 'updated_at'])
            ->firstOrFail();
        $abstract->setRelation('conference', $conference);

        $position = $book->search(fn (ConferenceAbstract $a) => $a->id === $abstract->id);

        // The transcript is read only when the recording is shown (R4-10): a withheld, unagreed or "in preparation" row never loads it.
        $query = '';
        $passages = [];
        if ($abstract->showsRecording()) {
            $stored = ConferenceAbstract::public()->where('conference_id', $conference->id)->whereKey($abstract->id)->value('transcript');
            $query = mb_substr(trim(Input::text($request->query('tq'))), 0, TranscriptSearch::QUERY_MAX);
            $passages = Transcript::passages(is_string($stored) ? $stored : null);
        }
        $words = TranscriptSearch::words($query);
        $matches = TranscriptSearch::filter($passages, $words);

        // Author claims (R4-35): the card and the links show to signed-in members only. A guest sees plain names.
        $member = $request->user();
        $isMember = $member !== null && $member->can('use-member-area');

        return view('conferences.abstract', [
            'authorLinks' => $isMember ? AuthorClaims::links($abstract) : [],
            'claimOffered' => $isMember ? AuthorClaims::offered($abstract) : [],
            'ownClaim' => $isMember ? $member->abstractClaims()->where('conference_abstract_id', $abstract->id)->first() : null,
            'conference' => $conference,
            'abstract' => $abstract,
            'previous' => $position > 0 ? $book[$position - 1] : null,
            'next' => $book[$position + 1] ?? null,
            'related' => AbstractReading::related($abstract, $book),
            'references' => AbstractReading::references($abstract->references ?? []),
            'citation' => AbstractReading::citation($conference, $abstract),
            // The list tab exists for past conferences only.
            'hasList' => $conference->status === Conference::PAST,
            // The slot's line when the abstract is in a published program, else "Pre-recorded talk" for an online talk (R4-13).
            'sessionLine' => ProgramPage::placements($conference, collect([$abstract]))[$abstract->id]['line'] ?? ($abstract->format === 'online' ? 'Pre-recorded talk' : null),
            'recording' => $abstract->recording(),
            'teachingUnit' => AbstractLink::unitOf($abstract),
            'passages' => $passages,
            'matches' => $matches,
            'matchCount' => count(array_filter($matches)),
            'words' => $words,
            'query' => $query,
        ]);
    }

    /**
     * "Submit an abstract": the form on the current website while the conference does not take submissions on this site
     * (R5-01). R5-03 fills the other case; until then it leads to the current website too.
     */
    public function submit(Conference $conference): RedirectResponse
    {
        abort_unless($conference->status === Conference::UPCOMING, 404);

        return redirect()->away((string) config('ern.submission_url'));
    }
}
