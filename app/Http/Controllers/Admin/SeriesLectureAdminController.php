<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SeriesLectureRequest;
use App\Models\LectureSeries;
use App\Models\SeriesLecture;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use App\Support\SeenStamp;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * The lectures of a series in the Teaching tab (R3-11): add, edit, save and remove. Every route sits
 * behind `can:manage-teaching`. The log line holds the year, the number and a fixed word, never a topic.
 */
class SeriesLectureAdminController extends Controller
{
    /** What the form shows and saves: an old page must not overwrite it (App\Support\SeenStamp, R1-78). */
    public const FORM_COLUMNS = ['number', 'starts_at', 'minutes', 'topic', 'topic_description', 'questions', 'teaching_unit_id'];

    public function store(SeriesLectureRequest $request, LectureSeries $series): RedirectResponse
    {
        try {
            DB::transaction(function () use ($request, $series): void {
                $locked = LectureSeries::query()->lockForUpdate()->findOrFail($series->id);
                $this->refuseIfChanged($locked, $series);
                $values = $request->lectureValues();
                $lecture = (new SeriesLecture)->forceFill($values + ['lecture_series_id' => $locked->id]);
                $lecture->save();
                TeachingLog::write(TeachingLog::SERIES_CHANGED, $request->user()->id, null, null, $locked->year.' lecture '.$values['number'].' added');
            });
        } catch (SeriesRefused $e) {
            return back()->withInput()->withErrors([$e->field => $e->getMessage()]);
        } catch (UniqueConstraintViolationException) {
            return back()->withInput()->withErrors(['number' => SeriesLectureRequest::NUMBER_TAKEN]);
        }

        return redirect()->route('admin.teaching.program', ['year' => $series->year])->with('status', 'The lecture is added.');
    }

    public function edit(SeriesLecture $lecture): View
    {
        $lecture->load('series');

        return view('admin.teaching.lecture', [
            'lecture' => $lecture,
            'series' => $lecture->series,
            'units' => TeachingUnit::query()->orderBy('title')->orderBy('id')->pluck('title', 'id'),
        ]);
    }

    public function update(SeriesLectureRequest $request, SeriesLecture $lecture): RedirectResponse
    {
        $series = $lecture->series;
        try {
            DB::transaction(function () use ($request, $lecture, $series): void {
                $lockedSeries = LectureSeries::query()->lockForUpdate()->findOrFail($series->id);
                $this->refuseIfChanged($lockedSeries, $series);
                $locked = SeriesLecture::query()->lockForUpdate()->findOrFail($lecture->id);
                SeenStamp::check($request, $locked, self::FORM_COLUMNS);
                $values = $request->lectureValues();
                if ($lockedSeries->isPublished() && $values['number'] !== $locked->number) {
                    throw new SeriesRefused('number', SeriesLectureRequest::NUMBER_FIXED);
                }
                $locked->forceFill($values)->save();
                TeachingLog::write(TeachingLog::SERIES_CHANGED, $request->user()->id, null, null, $series->year.' lecture '.$values['number'].' saved');
            });
        } catch (SeriesRefused $e) {
            return back()->withInput()->withErrors([$e->field => $e->getMessage()]);
        } catch (UniqueConstraintViolationException) {
            return back()->withInput()->withErrors(['number' => SeriesLectureRequest::NUMBER_TAKEN]);
        }

        return redirect()->route('admin.teaching.program', ['year' => $series->year])->with('status', 'The lecture is saved.');
    }

    public function destroy(Request $request, SeriesLecture $lecture): RedirectResponse
    {
        $series = $lecture->series;
        $error = DB::transaction(function () use ($request, $lecture, $series): ?string {
            $locked = SeriesLecture::query()->lockForUpdate()->find($lecture->id);
            if ($locked === null) {
                return 'Nothing changed: the lecture is gone already.';
            }
            if ($locked->proposal_id !== null) {
                return 'Unschedule the proposal first.';
            }
            if ($locked->hasPublicSpeaker()) {
                return 'This lecture has a public speaker. It cannot be removed.';
            }
            $locked->delete();
            TeachingLog::write(TeachingLog::SERIES_CHANGED, $request->user()->id, null, null, $series->year.' lecture '.$locked->number.' removed');

            return null;
        });
        $to = redirect()->route('admin.teaching.program', ['year' => $series->year]);

        return $error === null ? $to->with('status', 'The lecture is removed.') : $to->withErrors(['series' => $error]);
    }

    /** The request checked the date and the time against the series as loaded before the lock. */
    private function refuseIfChanged(LectureSeries $locked, LectureSeries $loaded): void
    {
        if ($locked->timezone !== $loaded->timezone || $locked->year !== $loaded->year) {
            throw new SeriesRefused('series', 'The series changed in the meantime. Reload the page.');
        }
    }
}
