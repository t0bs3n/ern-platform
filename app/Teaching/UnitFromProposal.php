<?php

namespace App\Teaching;

use App\Models\LectureProposal;
use App\Models\SeriesLecture;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * "Create the teaching unit" from a proposal (R3-24). Every decision is made on the locked rows. Lock order: the
 * proposal, then its lecture, then the unit (the same as R3-21 and R3-22). The unit starts as a draft: the published
 * columns stay empty except the title, so nothing is public until the lecture team publishes.
 *
 * What is copied: the title, the speaker line (the name only, no institution), the level and the outcomes into the
 * draft; the three permissions with their source (R3-36), time, text version and the withdrawal time. The proposal's
 * description is not copied. Nothing is written to the log but ids and fixed words.
 */
final class UnitFromProposal
{
    public const CREATED = 'The teaching unit is created from the proposal. Nothing is public until you publish.';

    public const HAS_UNIT = 'This proposal has a teaching unit already.';

    public const TOO_EARLY = 'A teaching unit can be created from “Materials in preparation” onward.';

    public const HAS_OUTCOME = 'This proposal has an outcome. Reopen it first.';

    public const LECTURE_LINKED = 'The lecture of this proposal is linked to another teaching unit. Change that in the Autumn program first.';

    /** The first step that may get a unit: "Materials in preparation". */
    public const FIRST_STEP = 4;

    /**
     * @throws ProposalRefused
     * @throws WithheldTalkException when the title is one of the two withheld talks
     */
    public static function create(int $proposalId, int $actorId): TeachingUnit
    {
        try {
            return DB::transaction(function () use ($proposalId, $actorId): TeachingUnit {
                $proposal = LectureProposal::query()->whereKey($proposalId)->lockForUpdate()->firstOrFail();
                if (ProposalStatus::outcome($proposal) !== null) {
                    throw new ProposalRefused('unit', self::HAS_OUTCOME);
                }
                if ((int) $proposal->step < self::FIRST_STEP) {
                    throw new ProposalRefused('unit', self::TOO_EARLY);
                }
                if (TeachingUnit::query()->where('lecture_proposal_id', $proposal->id)->exists()) {
                    throw new ProposalRefused('unit', self::HAS_UNIT);
                }
                // The second lock, after the proposal; the unit comes last.
                $lecture = SeriesLecture::query()->where('proposal_id', $proposal->id)->lockForUpdate()->first();
                if ($lecture !== null && $lecture->teaching_unit_id !== null) {
                    throw new ProposalRefused('unit', self::LECTURE_LINKED);
                }

                $forced = [
                    'status' => TeachingUnit::DRAFT,
                    'lecture_proposal_id' => $proposal->id,
                    'permission_recording' => (bool) $proposal->perm_recording,
                    'permission_slides_share' => (bool) $proposal->perm_slides_share,
                    'permission_slides_adapt' => (bool) $proposal->perm_slides_adapt,
                    'permission_withdrawn_at' => $proposal->permission_withdrawn_at,
                ];
                $held = $proposal->permissions_at !== null;
                if ($held) {
                    $forced += [
                        'permissions_source' => $proposal->permissions_source ?? TeachingUnit::SOURCE_ONLINE,
                        'permissions_at' => $proposal->permissions_at,
                        'permissions_text_version' => $proposal->permissions_text_version,
                    ];
                }

                // The three text columns have no default in the table, so they are set to empty on purpose (as the editor's own "New teaching unit").
                $unit = TeachingUnit::createWithUniqueSlug(['title' => $proposal->title, 'speaker_line' => '', 'topic' => '', 'level' => ''], $forced);
                TeachingLog::write(TeachingLog::UNIT_CREATED, $actorId, $unit->id, $proposal->id, 'from proposal');

                $draft = UnitDraft::merge($unit, [
                    'title' => $proposal->title,
                    'speaker_line' => $proposal->name,
                    'level' => $proposal->level,
                    'outcomes' => $proposal->outcomes,
                ]);
                DraftSaver::write($unit, $draft, $actorId);

                if ($held) {
                    TeachingLog::write(TeachingLog::PERMISSIONS, $actorId, $unit->id, $proposal->id, UnitPermissions::detail($unit));
                }
                if ($lecture !== null) {
                    $lecture->forceFill(['teaching_unit_id' => $unit->id])->save();
                }

                return $unit;
            });
        } catch (UniqueConstraintViolationException) {
            // A second press at the same moment: the unique index on the proposal is the last guard.
            throw new ProposalRefused('unit', self::HAS_UNIT);
        }
    }
}
