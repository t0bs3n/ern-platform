<?php

namespace App\Http\Controllers;

use App\Calendar\IcsWriter;
use App\Models\LectureSeries;
use App\Models\SeriesLecture;
use App\Models\TeachingUnit;
use App\Teaching\Chapters;
use App\Teaching\LectureStage;
use App\Teaching\Recording;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * The permanent page of one lecture of the autumn series (R3-12). Public: no gate, no form, nothing is written
 * or cached. Only a published series answers, everything else is a 404 (also for the lecture team: a preview of
 * a draft belongs to the admin area). Only the published copies `public_*` are read, never a proposal. A linked
 * unit is used only if it passes `TeachingUnit::public()` and `isPublic()`.
 */
class TeachingSeriesController extends Controller
{
    /** The columns of the linked unit the page may read. */
    private const UNIT_COLUMNS = ['id', 'slug', 'title', 'status', 'recording_provider', 'recording_id', 'recording_minutes', 'chapters', 'permission_recording'];

    /**
     * The calendar file of one lecture (R3-13): one entry, no calendar name, no session and no cookie. It is not
     * cached on purpose, like the events feed, so a moved date or a series set back to draft shows at once.
     */
    public function calendar(string $year, string $n, IcsWriter $writer): Response
    {
        $lecture = $this->findLecture($year, $n);
        $ics = $writer->write(collect([$lecture->calendarEntry()]), null, IcsWriter::host());

        return response($ics, 200, [
            'Content-Type' => 'text/calendar; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="ern-lecture-'.(int) $year.'-'.(int) $n.'.ics"',
        ]);
    }

    /** A lecture of a published series, or a 404 (also for a draft series and for the lecture team). */
    private function findLecture(string $year, string $n): SeriesLecture
    {
        $series = LectureSeries::published()->where('year', (int) $year)->firstOrFail();
        $lecture = $series->lectures()->where('number', (int) $n)->firstOrFail();
        $lecture->setRelation('series', $series);

        return $lecture;
    }

    public function lecture(string $year, string $n): View
    {
        $lecture = $this->findLecture($year, $n);
        $series = $lecture->series;

        $unit = null;
        if ($lecture->teaching_unit_id !== null) {
            $unit = TeachingUnit::public()->whereKey($lecture->teaching_unit_id)->first(self::UNIT_COLUMNS);
            if ($unit !== null && ! $unit->isPublic()) {
                $unit = null;
            }
        }

        $now = now();
        $stage = LectureStage::of($lecture, $unit, $now);

        $recording = null;
        $chapters = [];
        if ($stage === LectureStage::RECORDING && $unit !== null) {
            $recording = Recording::fromStored($unit->recording_provider, $unit->recording_id);
            $minutes = $unit->recording_minutes === null ? null : (int) $unit->recording_minutes;
            $chapters = Chapters::isValidStored($unit->chapters, $minutes) && is_array($unit->chapters) ? $unit->chapters : [];
        }

        return view('teaching.series-lecture', [
            'series' => $series,
            'lecture' => $lecture,
            'count' => $series->lectures()->count(),
            'stage' => $stage,
            'unit' => $unit,
            'recording' => $recording,
            'chapters' => $chapters,
            'inSection' => LectureSeries::shownOnSite($now)?->is($series) === true,
        ]);
    }
}
