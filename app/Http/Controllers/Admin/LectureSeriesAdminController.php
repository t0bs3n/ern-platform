<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\LectureSeriesRequest;
use App\Models\LectureSeries;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use App\Support\SeenStamp;
use App\Teaching\ProgramPlan;
use App\Teaching\ProposalNews;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

/**
 * The autumn program in the Teaching tab (R3-11): choose a series by year, "New series", the series
 * settings, "Publish the series" and "Back to draft". Every route sits behind `can:manage-teaching`.
 * A series is never deleted here. Every change is one transaction with one `series_changed` log line
 * that holds the year and a fixed word, never a topic.
 */
class LectureSeriesAdminController extends Controller
{
    /** What the form shows and saves: an old page must not overwrite it (App\Support\SeenStamp, R1-78). */
    public const FORM_COLUMNS = ['year', 'timezone', 'schedule_note', 'takes_proposals', 'call_closes_on', 'selection_period', 'answer_by', 'dates_agreed_by', 'across_questions'];

    public function show(Request $request): View
    {
        $all = LectureSeries::query()->orderByDesc('year')->get(['id', 'year', 'status']);
        $year = $request->query('year');
        $selected = null;
        $now = now();
        $plan = [];
        if (! $request->has('new') && $all->isNotEmpty()) {
            // An unknown or forged year is ignored: the newest series is shown.
            $id = is_string($year) && ctype_digit($year) ? $all->firstWhere('year', (int) $year)?->id : null;
            $selected = LectureSeries::with(['lectures.teachingUnit', 'lectures.proposal.owner'])->find($id ?? $all->first()->id);
            foreach ($selected->lectures as $lecture) {
                $lecture->setRelation('series', $selected);
            }
            $differs = ProgramPlan::differs($selected, $now);
            $rows = ProgramPlan::rows($selected, $now);
            // A hand-added speaker without the recorded agreement to publish (R3-34) is left out of the public list.
            $missing = collect($rows)->contains(fn (array $row) => $row['ahead'] && $row['missing']);
            $previewing = ($differs || $missing) && $request->query('preview') === '1';
            $plan = [
                'rows' => $rows,
                'differs' => $differs,
                'missing' => $missing,
                'fingerprint' => ProgramPlan::fingerprint($selected, $now),
                'previewing' => $previewing,
                'preview' => $previewing ? ProgramPlan::preview($selected, $now) : [],
            ];
        }

        return view('admin.teaching.program', [
            'all' => $all,
            'series' => $selected,
            'plan' => $plan,
            'units' => $selected === null ? collect() : TeachingUnit::query()->orderBy('title')->orderBy('id')->pluck('title', 'id'),
            'nextNumber' => $selected === null ? 1 : min(20, ($selected->lectures->max('number') ?? 0) + 1),
        ]);
    }

    public function store(LectureSeriesRequest $request): RedirectResponse
    {
        try {
            $series = DB::transaction(function () use ($request): LectureSeries {
                $values = $request->settings();
                if ($values['takes_proposals'] && ($other = $this->otherTakingProposals(null)) !== null) {
                    throw new SeriesRefused('takes_proposals', 'Another series takes proposals: '.$other.'. Switch it off there first.');
                }
                $series = (new LectureSeries)->forceFill($values + ['status' => LectureSeries::DRAFT]);
                $series->save();
                TeachingLog::write(TeachingLog::SERIES_CHANGED, $request->user()->id, null, null, $series->year.' created');

                return $series;
            });
        } catch (SeriesRefused $e) {
            return back()->withInput()->withErrors([$e->field => $e->getMessage()]);
        } catch (UniqueConstraintViolationException) {
            return back()->withInput()->withErrors(['year' => 'This year already has a series.']);
        }

        return redirect()->route('admin.teaching.program', ['year' => $series->year])
            ->with('status', 'The series is created. Nothing is public until you publish it.');
    }

    public function update(LectureSeriesRequest $request, LectureSeries $series): RedirectResponse
    {
        try {
            $series = DB::transaction(function () use ($request, $series): LectureSeries {
                $locked = $this->lock($series);
                SeenStamp::check($request, $locked, self::FORM_COLUMNS);
                $values = $request->settings();
                if ($values['takes_proposals'] && ($other = $this->otherTakingProposals($locked->id)) !== null) {
                    throw new SeriesRefused('takes_proposals', 'Another series takes proposals: '.$other.'. Switch it off there first.');
                }
                // The year and the zone were checked against the stored series. Check again under the lock.
                if ((isset($values['year']) || isset($values['timezone'])) && ($locked->isPublished() || $locked->lectures()->exists())) {
                    throw new SeriesRefused('year', LectureSeriesRequest::LOCKED);
                }
                $locked->forceFill($values)->save();
                TeachingLog::write(TeachingLog::SERIES_CHANGED, $request->user()->id, null, null, $locked->year.' saved');

                return $locked;
            });
        } catch (SeriesRefused $e) {
            return back()->withInput()->withErrors([$e->field => $e->getMessage()]);
        } catch (UniqueConstraintViolationException) {
            return back()->withInput()->withErrors(['year' => 'This year already has a series.']);
        }

        return redirect()->route('admin.teaching.program', ['year' => $series->year])->with('status', 'The series is saved.');
    }

    public function publish(Request $request, LectureSeries $series): RedirectResponse
    {
        $error = DB::transaction(function () use ($request, $series): ?string {
            $locked = $this->lock($series);
            if ($locked->isPublished()) {
                return 'Nothing changed: the series is published already.';
            }
            if (! $locked->lectures()->exists()) {
                return 'Add a lecture first.';
            }
            $locked->forceFill(['status' => LectureSeries::PUBLISHED, 'published_at' => now()])->save();
            TeachingLog::write(TeachingLog::SERIES_CHANGED, $request->user()->id, null, null, $locked->year.' published');

            return null;
        });

        return $this->back($series, $error, 'The series is published. Its dates and topics are public. Speakers stay hidden until the program is published.');
    }

    /**
     * "Publish the program" (R3-21): copies the draft speakers of the lectures ahead into the public copy. The page sends
     * the fingerprint of the draft it showed; another draft is refused. The e-mails to newly listed speakers go out
     * after the commit; a failed one does not undo the publication.
     */
    public function publishProgram(Request $request, LectureSeries $series): RedirectResponse
    {
        $input = Validator::make($request->all(), ['plan' => ['required', 'string', 'size:64']]);
        if ($input->fails()) {
            return $this->back($series, ProgramPlan::STALE, '');
        }

        try {
            $result = ProgramPlan::publish($series->id, (string) $input->validated()['plan'], $request->user()->id, now());
        } catch (SeriesRefused $e) {
            return $this->back($series, $e->getMessage(), '');
        }
        if ($result['changed'] === 0) {
            return $this->back($series, null, ProgramPlan::NOTHING);
        }
        $failed = false;
        foreach ($result['listed'] as $proposalId) {
            $failed = ! ProposalNews::send($proposalId, 'listed') || $failed;
        }

        return $this->back($series, null, ProgramPlan::DONE)->with('mail_failed', $failed);
    }

    public function draft(Request $request, LectureSeries $series): RedirectResponse
    {
        $error = DB::transaction(function () use ($request, $series): ?string {
            $locked = $this->lock($series);
            if (! $locked->isPublished()) {
                return 'Nothing changed: the series is a draft already.';
            }
            if ($locked->lectures()->whereNotNull('public_speaker')->where('public_speaker', '!=', '')->exists()) {
                return 'A lecture of this series has a public speaker, so the series stays published.';
            }
            $locked->forceFill(['status' => LectureSeries::DRAFT, 'published_at' => null])->save();
            TeachingLog::write(TeachingLog::SERIES_CHANGED, $request->user()->id, null, null, $locked->year.' back to draft');

            return null;
        });

        return $this->back($series, $error, 'The series is back to draft.');
    }

    private function back(LectureSeries $series, ?string $error, string $done): RedirectResponse
    {
        $to = redirect()->route('admin.teaching.program', ['year' => $series->year]);

        return $error === null ? $to->with('status', $done) : $to->withErrors(['series' => $error]);
    }

    /** The series row, locked for the length of the transaction (MySQL; SQLite has one writer anyway). */
    private function lock(LectureSeries $series): LectureSeries
    {
        return LectureSeries::query()->lockForUpdate()->findOrFail($series->id);
    }

    /** The year of another series that takes proposals, or null. All series rows are locked first, so two saves cannot both win. */
    private function otherTakingProposals(?int $exceptId): ?int
    {
        $other = LectureSeries::query()->lockForUpdate()->get(['id', 'year', 'takes_proposals'])
            ->first(fn (LectureSeries $s) => $s->takes_proposals && $s->id !== $exceptId);

        return $other?->year;
    }
}
