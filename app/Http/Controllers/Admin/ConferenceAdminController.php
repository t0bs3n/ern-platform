<?php

namespace App\Http\Controllers\Admin;

use App\Conference\ProgramTimeMissing;
use App\Conference\ProgramTimes;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ConferenceCreateRequest;
use App\Http\Requests\Admin\ConferenceRequest;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceAbstractClaim;
use App\Models\ContentLog;
use App\Models\Submission;
use App\Support\SeenStamp;
use DateTimeZone;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** The Conference tab (R1-06): the conference team changes dates and details. */
class ConferenceAdminController extends Controller
{
    /** The columns the form shows and saves (R4-40). */
    public const FORM_COLUMNS = [
        'theme', 'place', 'mode', 'host', 'start_date', 'end_date', 'status', 'timezone', 'time_label', 'hero_note', 'program_note',
        'registration_host', 'registration_button', 'registration_url', 'registration_opens_on', 'registration_facts', 'key_dates',
        'submissions_on_platform', 'submission_deadline_at', 'decisions_on', 'revisions_due_on', 'register_by_on',
        'submission_strands', 'submission_word_limit',
    ];

    public function index(): View
    {
        abort_unless(Gate::any(AdminAreaController::TABS['conference'][1]), 403);

        return view('admin.conference.index', [
            // The link "My reviews" (R5-09) for everyone who holds the role Reviewer, the team and the final editor included.
            'reviewer' => auth()->user()->hasRole(Role::Reviewer),
            // Open author claims by conference (R4-35), for ", K author claims waiting".
            'openClaims' => Gate::allows('manage-conference')
                ? ConferenceAbstractClaim::query()->where('conference_abstract_claims.status', ConferenceAbstractClaim::OPEN)
                    ->join('conference_abstracts', 'conference_abstracts.id', '=', 'conference_abstract_claims.conference_abstract_id')
                    ->selectRaw('conference_abstracts.conference_id as conference_key, count(*) as total')
                    ->groupBy('conference_abstracts.conference_id')
                    ->pluck('total', 'conference_key')
                : collect(),
            'conferences' => Gate::allows('manage-conference')
                ? Conference::withCount(['abstracts', 'abstracts as drafts_count' => fn ($q) => $q->where('status', ConferenceAbstract::DRAFT), 'submissions as submitted_count' => fn ($q) => $q->where('status', '!=', Submission::DRAFT)])->orderByDesc('start_date')->get()
                : collect(),
            // The conferences with submissions (R5-07), for whoever may see them, the final editor included. A conference whose
            // switch was turned off after the call stays in the list while it holds submissions.
            'submissionConferences' => Gate::allows('see-submissions')
                ? Conference::withCount(['submissions as submitted_count' => fn ($q) => $q->where('status', '!=', Submission::DRAFT)])
                    ->orderByDesc('start_date')->get()
                    ->filter(fn (Conference $conference) => $conference->submissions_on_platform || $conference->submitted_count > 0)->values()
                : collect(),
        ]);
    }

    public function create(): View
    {
        return view('admin.conference.new', ['zones' => $this->zones()]);
    }

    /** The conference starts as a draft that nobody else sees. */
    public function store(ConferenceCreateRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $conference = new Conference;
        $conference->slug = strtolower($data['name']);
        $conference->name = $data['name'];
        $conference->fill([
            'theme' => $data['theme'], 'place' => $data['place'], 'mode' => $data['mode'],
            'start_date' => $data['start_date'], 'end_date' => $data['end_date'],
            'timezone' => $data['timezone'], 'time_label' => $data['time_label'],
            'status' => Conference::DRAFT,
        ]);

        try {
            DB::transaction(function () use ($conference, $request) {
                $conference->save();
                ContentLog::write(ContentLog::KIND_CONFERENCE, ContentLog::CREATED, $request->user()->id, $conference->id);
            });
        } catch (UniqueConstraintViolationException) {
            // Two people added the same short name at the same moment.
            return back()->withInput()->withErrors(['name' => 'A conference with this short name exists already.']);
        }

        return redirect()->route('admin.conference.edit', $conference)
            ->with('status', 'Created as a draft: '.$conference->name.'. Nobody else sees it until you publish it.');
    }

    public function edit(Conference $conference): View
    {
        return view('admin.conference.form', ['conference' => $conference, 'zones' => $this->zones()]);
    }

    /** "Publish the conference": a draft becomes the upcoming conference and shows on the public pages. */
    public function publish(Request $request, Conference $conference): RedirectResponse
    {
        if (! $conference->isDraft()) {
            return redirect()->route('admin.conference.edit', $conference)->with('status', $conference->name.' is public already.');
        }

        DB::transaction(function () use ($conference, $request) {
            $conference->status = Conference::UPCOMING;
            $conference->save();
            ContentLog::write(ContentLog::KIND_CONFERENCE, ContentLog::PUBLISHED, $request->user()->id, $conference->id);
        });

        return redirect()->route('admin.conference.index')->with('status', 'Published: '.$conference->name);
    }

    /** @return list<string> */
    private function zones(): array
    {
        return DateTimeZone::listIdentifiers();
    }

    public function update(ConferenceRequest $request, Conference $conference): RedirectResponse
    {
        $conference->fill($request->safe()->except($conference->isDraft() ? ['key_dates', 'registration_facts', 'status'] : ['key_dates', 'registration_facts']));
        $conference->key_dates = $request->keyDates();
        if ($request->has('registration_facts')) {
            $conference->registration_facts = $request->registrationFacts() ?: null;
        }
        if ($request->hasSubmissionFieldset()) {
            $strands = $request->strands();
            $conference->submissions_on_platform = $request->input('submissions_on_platform') === '1';
            $conference->submission_deadline_at = $request->deadlineUtc();
            $conference->submission_strands = $strands === [] ? null : $strands;
        }
        $loaded = $conference->getOriginal('timezone');
        $kept = 0;
        DB::transaction(function () use ($conference, $request, $loaded, &$kept) {
            // Read under the lock: the zone the program's times were typed in.
            $stored = Conference::query()->whereKey($conference->id)->lockForUpdate()->firstOrFail();
            SeenStamp::check($request, $stored, self::FORM_COLUMNS);
            $from = (string) $stored->timezone;
            if ($from !== $loaded) {
                throw ValidationException::withMessages(['timezone' => ProgramTimes::ZONE_CHANGED]);
            }
            $conference->save();
            if ($from !== $conference->timezone) {
                try {
                    $kept = ProgramTimes::followZone($conference, $from, $conference->timezone);
                } catch (ProgramTimeMissing $e) {
                    throw ValidationException::withMessages(['timezone' => 'The program has a session or talk at '.$e->getMessage().', and this time does not exist in this time zone on that day because the clocks change. Change it in the program first.']);
                }
            }
            ContentLog::write(ContentLog::KIND_CONFERENCE, ContentLog::EDITED, $request->user()->id, $conference->id);
        });

        return redirect()->route('admin.conference.index')->with('status', 'Saved: '.$conference->name
            .($kept > 0 ? '. The time zone changed. The times in the program stay as they were typed. Check them.' : ''));
    }
}
