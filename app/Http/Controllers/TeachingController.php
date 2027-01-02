<?php

namespace App\Http\Controllers;

use App\Models\LectureSeries;
use App\Models\TeachingUnit;
use App\Support\Input;
use App\Teaching\AbstractLink;
use App\Teaching\Chapters;
use App\Teaching\ClassPlan;
use App\Teaching\LectureStage;
use App\Teaching\Package;
use App\Teaching\Recording;
use App\Teaching\Transcript;
use App\Teaching\TranscriptSearch;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The teaching library for every visitor (R3-06). Every read starts from `TeachingUnit::public()`, and only the
 * columns the cards need are loaded: a draft or a transcript can never reach the page. Filters run in PHP on
 * that small list. Nothing is cached, so a withdrawn permission acts on the next request.
 */
class TeachingController extends Controller
{
    public const LEVEL_FILTERS = ['Bachelor', 'Master'];

    public function index(Request $request): View
    {
        $units = TeachingUnit::public()
            ->orderByDesc('published_at')->orderBy('title')->orderBy('id')
            ->get(['id', 'slug', 'title', 'speaker_line', 'topic', 'level', 'status', 'recording_minutes']);

        $topics = $units->pluck('topic')->filter(fn ($t) => is_string($t) && $t !== '')->unique()->sort()->values()->all();

        $topic = $request->query('topic');
        $topic = is_string($topic) && in_array($topic, $topics, true) ? $topic : '';
        $level = $request->query('level');
        $level = is_string($level) && in_array($level, self::LEVEL_FILTERS, true) ? $level : '';
        $ready = $request->query('ready') === '1';

        $shown = $units->filter(fn (TeachingUnit $u) => ($topic === '' || $u->topic === $topic)
            && ($level === '' || str_contains((string) $u->level, $level))
            && (! $ready || $u->status === TeachingUnit::READY))->values();

        // The autumn series (R3-12): only published copies of the lectures, and only public units for the tag.
        $series = LectureSeries::shownOnSite(now());
        $lectures = collect();
        $stages = [];
        if ($series !== null) {
            $lectures = $series->lectures()->get();
            $linked = TeachingUnit::public()->whereIn('id', $lectures->pluck('teaching_unit_id')->filter()->all())
                ->get(['id', 'title', 'status', 'permission_recording'])
                ->filter(fn (TeachingUnit $u) => $u->isPublic())->keyBy('id');
            foreach ($lectures as $lecture) {
                $lecture->setRelation('series', $series);
                $stages[$lecture->number] = LectureStage::of($lecture, $linked->get($lecture->teaching_unit_id), now());
            }
        }

        return view('teaching.index', [
            'series' => $series,
            'lectures' => $lectures,
            'stages' => $stages,
            'units' => $shown,
            'anyUnit' => $units->isNotEmpty(),
            'topics' => $topics,
            'topic' => $topic,
            'level' => $level,
            'ready' => $ready,
        ]);
    }

    /**
     * The course guide (R3-10): fixed texts in the view. Only the "See one lecture" card reads data: the newest
     * public unit with status ready, with just the columns the link needs.
     */
    public function guide(): View
    {
        $example = TeachingUnit::public()
            ->where('status', TeachingUnit::READY)
            ->orderByDesc('published_at')->orderBy('title')->orderBy('id')
            ->first(['id', 'slug', 'title']);

        return view('teaching.guide', ['example' => $example, 'series' => LectureSeries::shownOnSite(now())]);
    }

    /** The columns the unit page may read. Never the draft, the slides path, the permission source or the dates of the permissions. */
    private const UNIT_COLUMNS = [
        'id', 'slug', 'title', 'speaker_line', 'topic', 'level', 'prerequisites', 'brief_start', 'brief_purpose',
        'brief_conclusion', 'outcomes', 'questions_before', 'questions_seminar', 'recording_provider', 'recording_id',
        'recording_minutes', 'chapters', 'recorded_on', 'recorded_where', 'transcript', 'transcript_checked', 'status',
        'version_minor', 'published_at', 'permission_recording', 'activity', 'permission_slides_share', 'permission_slides_adapt', 'slides_ext',
        'conference_abstract_id',
    ];

    /**
     * The unit page for students (R3-07). Only public units: everything else answers 404, so nobody learns that a
     * withheld, withdrawn or draft unit exists. Nothing is cached. The search words come from `?q=`.
     */
    public function show(Request $request, string $slug): View
    {
        $unit = TeachingUnit::public()->where('slug', $slug)->firstOrFail(self::UNIT_COLUMNS);
        abort_unless($unit->isPublic(), 404);

        $recording = Recording::fromStored($unit->recording_provider, $unit->recording_id);
        $minutes = $unit->recording_minutes === null ? null : (int) $unit->recording_minutes;
        $chapters = Chapters::isValidStored($unit->chapters, $minutes) && is_array($unit->chapters) ? $unit->chapters : [];

        $query = mb_substr(trim(Input::text($request->query('q'))), 0, TranscriptSearch::QUERY_MAX);
        $words = TranscriptSearch::words($query);
        $passages = Transcript::passages($unit->transcript);
        $matches = TranscriptSearch::filter($passages, $words);

        $readings = $unit->publications()->published()
            ->get(['publications.id', 'publications.slug', 'publications.title', 'publications.authors', 'publications.year', 'publications.open_access', 'publications.review']);

        // The teaching materials (R3-09). Whether a real slides file exists is checked at download, never on this page.
        $package = Package::files($unit);

        return view('teaching.unit', [
            'unit' => $unit,
            'recording' => $recording,
            'chapters' => $chapters,
            'passages' => $passages,
            'matches' => $matches,
            'matchCount' => count(array_filter($matches)),
            'words' => $words,
            'query' => $query,
            'readings' => $readings,
            'package' => $package,
            'packageSummary' => Package::summary($unit, $package),
            'questionsText' => Package::questionsText($unit),
            'abstract' => AbstractLink::abstractOf($unit),
        ]);
    }

    /** The columns the teacher guide may read. Never the draft, the slides path or the dates and source of the permissions. */
    private const GUIDE_COLUMNS = [
        'id', 'slug', 'title', 'speaker_line', 'topic', 'level', 'activity', 'recording_minutes', 'status',
        'permission_recording', 'permission_slides_share', 'permission_slides_adapt', 'slides_ext', 'conference_abstract_id',
    ];

    /**
     * The teacher guide of a unit (R3-08). The same rule as the unit page: only public units, everything else is
     * a 404. Nothing is stored and nothing is cached. `?plan=45|60|90` picks the class length (60 if unknown).
     */
    public function teacherGuide(Request $request, string $slug): View
    {
        $unit = TeachingUnit::public()->where('slug', $slug)->firstOrFail(self::GUIDE_COLUMNS);
        abort_unless($unit->isPublic(), 404);

        $length = ClassPlan::length($request->query('plan'));
        $minutes = $unit->recording_minutes === null ? 0 : (int) $unit->recording_minutes;
        $readings = $unit->publications()->published()->count();

        return view('teaching.teacher-guide', [
            'unit' => $unit,
            'length' => $length,
            'plan' => ClassPlan::for($length, $minutes),
            'minutes' => $minutes,
            'readings' => $readings,
            'hasTranscript' => $unit->status !== TeachingUnit::READY && TeachingUnit::whereKey($unit->id)->whereNotNull('transcript')->where('transcript', '!=', '')->exists(),
            'slideText' => Package::slidesText($unit),
            'abstract' => AbstractLink::abstractOf($unit),
        ]);
    }
}
