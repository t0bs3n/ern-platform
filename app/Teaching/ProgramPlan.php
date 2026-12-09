<?php

namespace App\Teaching;

use App\Http\Controllers\Admin\SeriesRefused;
use App\Models\LectureProposal;
use App\Models\LectureSeries;
use App\Models\SeriesLecture;
use App\Models\TeachingLog;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The draft program against the public program of one series (R3-21).
 *
 * Draft: `series_lectures.proposal_id`, counted only while that proposal is at "Scheduled" or later without an outcome.
 * Public: `public_proposal_id` and the four `public_*` values. Both are compared for the lectures that lie ahead only:
 * a past lecture keeps its public copy, also after its proposal was deleted by rule (R3-26). "Publish the program"
 * copies the draft into the public copy of those lectures, in one transaction, and says who is newly listed so that
 * the caller can send the fixed e-mail after the commit. Nothing typed by a person is logged.
 *
 * A proposal added by hand without the speaker's recorded agreement to publish (R3-34) is never copied into the public
 * copy. It stays in the draft, and the preview and the date page say that the agreement is missing.
 */
final class ProgramPlan
{
    public const DONE = 'Published. The Teaching page and the events calendar show the new program.';

    public const NOTHING = 'Nothing changed: the public program matches this plan.';

    public const NOT_PUBLISHED = 'Publish the series first.';

    public const AGREEMENT_MISSING = "The speaker's agreement to publish is missing.";

    public const STALE = 'The draft changed in the meantime. Check the preview again, then publish.';

    /**
     * One row per lecture of the series, in the order of their numbers.
     *
     * @return list<array{lecture: SeriesLecture, proposal: ?LectureProposal, publishable: ?LectureProposal, missing: bool, ahead: bool, differs: bool, public: bool}>
     *                                                                                                                                                                 `proposal` is the draft speaker, `publishable` the same proposal unless the agreement is missing (`missing`).
     */
    public static function rows(LectureSeries $series, CarbonInterface $now): array
    {
        $lectures = $series->relationLoaded('lectures') ? $series->lectures : $series->lectures()->get();
        $lectures->loadMissing('proposal.owner');
        $rows = [];
        foreach ($lectures as $lecture) {
            $ahead = ! $lecture->hasStarted($now);
            $proposal = self::listed($lecture->proposal);
            $missing = $proposal?->publishAgreementMissing() === true;
            $publishable = $missing ? null : $proposal;
            $differs = $ahead && self::values($publishable) !== self::publicValues($lecture);
            $rows[] = ['lecture' => $lecture, 'proposal' => $proposal, 'publishable' => $publishable, 'missing' => $missing, 'ahead' => $ahead, 'differs' => $differs, 'public' => $lecture->public_proposal_id !== null];
        }

        return $rows;
    }

    /** Whether the draft differs from the public program in a lecture that lies ahead. */
    public static function differs(LectureSeries $series, CarbonInterface $now): bool
    {
        return collect(self::rows($series, $now))->contains(fn (array $row) => $row['differs']);
    }

    /** What the page showed of the draft: a hash of every lecture ahead with its draft speaker and the four values. */
    public static function fingerprint(LectureSeries $series, CarbonInterface $now): string
    {
        $parts = [];
        foreach (self::rows($series, $now) as $row) {
            if ($row['ahead']) {
                $parts[] = [$row['lecture']->id, self::values($row['publishable'])];
            }
        }

        return hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR));
    }

    /**
     * The public list as it will read after publishing: lectures ahead from the draft, past lectures as they are public.
     *
     * @return list<array{date: string, title: ?string, speaker: ?string, topic: string, missing: bool}>
     */
    public static function preview(LectureSeries $series, CarbonInterface $now): array
    {
        $list = [];
        foreach (self::rows($series, $now) as $row) {
            $lecture = $row['lecture'];
            if ($row['ahead']) {
                $title = $row['publishable']?->title;
                $speaker = $row['publishable']?->name;
            } else {
                $title = filled($lecture->public_title) ? (string) $lecture->public_title : null;
                $speaker = filled($lecture->public_speaker) ? (string) $lecture->public_speaker : null;
            }
            $list[] = ['date' => $lecture->startsLocal()->format('j F Y'), 'title' => $title, 'speaker' => $speaker, 'topic' => (string) $lecture->topic, 'missing' => $row['ahead'] && $row['missing']];
        }

        return $list;
    }

    /**
     * Publishes the draft of the lectures ahead. Lock order: the series, the listed proposals (by id), then the
     * lectures (by id), the same proposal-before-lectures order as every proposal change. A deadlock that still
     * happens (InnoDB picks a victim) is retried: three attempts. `$seenPlan` is the fingerprint the page showed.
     *
     * @return array{changed: int, listed: list<int>} The lectures written and the ids of the proposals that are newly listed. 0 changed: nothing was written.
     *
     * @throws SeriesRefused
     */
    public static function publish(int $seriesId, string $seenPlan, ?int $actorId, CarbonInterface $now): array
    {
        return DB::transaction(function () use ($seriesId, $seenPlan, $actorId, $now): array {
            $series = LectureSeries::query()->lockForUpdate()->findOrFail($seriesId);
            if (! $series->isPublished()) {
                throw new SeriesRefused('series', self::NOT_PUBLISHED);
            }
            // Lock order: series, the proposals the lectures list (by id), then the lectures (by id). The foreign key
            // `public_proposal_id` takes a shared lock on the proposal when a lecture is written, and a proposal change
            // locks the proposal first, so the proposals must come before the lectures here.
            $proposalIds = SeriesLecture::query()->where('lecture_series_id', $series->id)
                ->get(['proposal_id', 'public_proposal_id'])
                ->flatMap(fn (SeriesLecture $l) => [$l->proposal_id, $l->public_proposal_id])
                ->filter()->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
            $proposals = $proposalIds === [] ? collect() : LectureProposal::query()->whereIn('id', $proposalIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $lectures = SeriesLecture::query()->where('lecture_series_id', $series->id)
                ->orderBy('id')->lockForUpdate()->get()->sortBy('number')->values();
            $lectures->each(function (SeriesLecture $lecture) use ($proposals): void {
                // A proposal attached after the first read was not locked: refuse, so no proposal is ever locked after the lectures.
                $lecture->setRelation('proposal', $lecture->proposal_id === null ? null : ($proposals->get((int) $lecture->proposal_id) ?? throw new SeriesRefused('series', self::STALE)));
            });
            $series->setRelation('lectures', $lectures);
            $series->lectures->each(fn (SeriesLecture $lecture) => $lecture->setRelation('series', $series));
            if (! hash_equals(self::fingerprint($series, $now), $seenPlan)) {
                throw new SeriesRefused('series', self::STALE);
            }

            $changed = 0;
            $listed = [];
            foreach (self::rows($series, $now) as $row) {
                if (! $row['differs']) {
                    continue;
                }
                $proposal = $row['publishable'];
                $wasListed = (int) $row['lecture']->public_proposal_id;
                SeriesLecture::query()->whereKey($row['lecture']->id)->update([
                    'public_title' => $proposal?->title,
                    'public_speaker' => $proposal?->name,
                    'public_description' => $proposal?->description,
                    'public_level' => $proposal?->level,
                    'public_proposal_id' => $proposal?->id,
                    'updated_at' => now(),
                ]);
                $changed++;
                if ($proposal !== null && $wasListed !== (int) $proposal->id) {
                    $listed[(int) $proposal->id] = (int) $proposal->id;
                }
            }
            if ($changed > 0) {
                TeachingLog::write(TeachingLog::PROGRAM_PUBLISHED, $actorId, detail: $series->year.': '.$changed.' changed, '.count($listed).' newly listed');
            }

            return ['changed' => $changed, 'listed' => array_values($listed)];
        }, 3);
    }

    /** The proposal, if it counts as listed: "Scheduled" or later, no outcome. */
    private static function listed(?LectureProposal $proposal): ?LectureProposal
    {
        return $proposal !== null && $proposal->outcome === null && (int) $proposal->step >= 3 ? $proposal : null;
    }

    /** @return array{0: ?int, 1: ?string, 2: ?string, 3: ?string, 4: ?string} */
    private static function values(?LectureProposal $proposal): array
    {
        return [
            $proposal?->id === null ? null : (int) $proposal->id,
            self::text($proposal?->title), self::text($proposal?->name), self::text($proposal?->description), self::text($proposal?->level),
        ];
    }

    /** @return array{0: ?int, 1: ?string, 2: ?string, 3: ?string, 4: ?string} */
    private static function publicValues(SeriesLecture $lecture): array
    {
        return [
            $lecture->public_proposal_id === null ? null : (int) $lecture->public_proposal_id,
            self::text($lecture->public_title), self::text($lecture->public_speaker), self::text($lecture->public_description), self::text($lecture->public_level),
        ];
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
