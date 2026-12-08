<?php

namespace App\Teaching;

use App\Models\LectureProposal;
use App\Models\ProposalFeedback;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use Illuminate\Support\Facades\DB;

/**
 * The eight steps, the outcomes, the ERN owner and the internal notes of a proposal (R3-17). The only place where
 * the admin side writes `step` and `outcome`, so later tasks (mail, dates, retention) hook in here once.
 *
 * Every change: one transaction, the row locked, the page's view of the proposal (`at_step`, `at_outcome`) checked
 * against the locked row, the rule checked on the locked row. A refusal throws ProposalRefused and changes nothing.
 * Log lines hold ids and fixed words, never a title, a name, an address or a note.
 */
final class ProposalWorkflow
{
    public const STALE = 'Someone else changed this proposal in the meantime.';

    public const NOT_POSSIBLE = 'This move is not possible.';

    private const LAST = 7;

    /** Outcomes the lecture team may set at a step (mockup `OUTS`, "Canceled" in US spelling). @return list<string> */
    public static function allowedOutcomes(int $step): array
    {
        return match (true) {
            $step <= 1 => ['needs_changes', 'declined', 'deferred', 'withdrawn'],
            $step === 2 => ['deferred', 'withdrawn'],
            default => ['deferred', 'withdrawn', 'canceled'],
        };
    }

    /** The to-do lines of a step (mockup `WFTODO`). Nothing is stored. @return list<string> */
    public static function todo(int $step): array
    {
        return [
            ['Confirm receipt to the speaker', 'Name an ERN owner'],
            ['Two members of the lecture team read the proposal', 'Check the fit with the theme and the level'],
            ['Send the decision with feedback', 'Agree a date and a time zone'],
            ['Put the date into the events calendar', 'Send the speaker template'],
            ['Slides received', 'Questions and reflection prompts written', 'Activity and worksheet drafted', 'Permissions for recording and slides signed'],
            ['Test the stream with the speaker', 'Announce the lecture to members and courses'],
            ['Recording checked', 'Chapters marked by time', 'Transcript corrected'],
            ['Teacher guide reviewed', 'Listed in the Teaching library'],
        ][$step] ?? [];
    }

    /**
     * One step forward. Moving to "Scheduled" takes the first free date of the proposal's series (R3-21).
     *
     * @return array{step: int, dated: bool} The new step and whether a date was taken.
     */
    public static function next(int $id, mixed $atStep, mixed $atOutcome, ?int $actorId): array
    {
        return DB::transaction(function () use ($id, $atStep, $atOutcome, $actorId): array {
            $row = self::lockSeen($id, $atStep, $atOutcome);
            $step = (int) $row->step;
            if ($row->outcome !== null || $step >= self::LAST) {
                throw new ProposalRefused('proposal', self::NOT_POSSIBLE);
            }
            if ($step + 1 === self::LAST) {
                $unit = $row->teachingUnit;
                if (! $unit instanceof TeachingUnit || ! $unit->isPublic() || $unit->status !== TeachingUnit::READY) {
                    throw new ProposalRefused('proposal', 'Publish the teaching unit first.');
                }
            }
            $row->forceFill(['step' => $step + 1])->save();
            TeachingLog::write(TeachingLog::STEP, $actorId, proposal: $row->id, detail: ($step + 1).' to '.($step + 2));
            $dated = $step + 1 === 3 && ProgramDates::takeFirstFree($row, $actorId, now());

            return ['step' => $step + 1, 'dated' => $dated];
        });
    }

    /**
     * One step back. Going below "Scheduled" frees the date (R3-21); the public copy stays until the next publication.
     *
     * @return array{step: int, freed: bool} The new step and whether a date was freed.
     */
    public static function back(int $id, mixed $atStep, mixed $atOutcome, ?int $actorId): array
    {
        return DB::transaction(function () use ($id, $atStep, $atOutcome, $actorId): array {
            $row = self::lockSeen($id, $atStep, $atOutcome);
            $step = (int) $row->step;
            if ($row->outcome !== null || $step <= 0) {
                throw new ProposalRefused('proposal', self::NOT_POSSIBLE);
            }
            $row->forceFill(['step' => $step - 1])->save();
            TeachingLog::write(TeachingLog::STEP, $actorId, proposal: $row->id, detail: ($step + 1).' to '.$step);
            $freed = $step === 3 && ProgramDates::free($row, $actorId, now());

            return ['step' => $step - 1, 'freed' => $freed];
        });
    }

    /**
     * Sets an outcome. Every outcome frees the draft date (R3-21). Withdrawn and Canceled also clear the public copy of
     * the lecture at once, in the same change (decided on 8 December 2026 in the safe direction, Tobi to confirm).
     *
     * @return array{outcome: string, freed: bool, cleared: bool} The key, whether a date was freed, whether a public copy was cleared.
     */
    public static function setOutcome(int $id, mixed $atStep, mixed $atOutcome, string $outcome, ?int $actorId): array
    {
        return DB::transaction(function () use ($id, $atStep, $atOutcome, $outcome, $actorId): array {
            $row = self::lockSeen($id, $atStep, $atOutcome);
            if ($row->outcome !== null || ! in_array($outcome, self::allowedOutcomes((int) $row->step), true)) {
                throw new ProposalRefused('outcome', 'This outcome is not possible at this step.');
            }
            $row->forceFill(['outcome' => $outcome, 'outcome_at' => now()])->save();
            TeachingLog::write(TeachingLog::OUTCOME, $actorId, proposal: $row->id, detail: $outcome);
            $now = now();
            ProgramDates::lockLecturesOf($row);
            $freed = ProgramDates::free($row, $actorId, $now);
            $cleared = in_array($outcome, ProgramDates::CLEARS_PUBLIC, true) && ProgramDates::clearPublic($row, $actorId, $now);

            return ['outcome' => $outcome, 'freed' => $freed, 'cleared' => $cleared];
        });
    }

    /** Clears the outcome, keeps the step. */
    public static function reopen(int $id, mixed $atStep, mixed $atOutcome, ?int $actorId): void
    {
        DB::transaction(function () use ($id, $atStep, $atOutcome, $actorId): void {
            $row = self::lockSeen($id, $atStep, $atOutcome);
            if ($row->outcome === null) {
                throw new ProposalRefused('proposal', self::STALE);
            }
            $cleared = (string) $row->outcome;
            $row->forceFill(['outcome' => null, 'outcome_at' => null])->save();
            TeachingLog::write(TeachingLog::REOPENED, $actorId, proposal: $row->id, detail: $cleared);
        });
    }

    /** Sets or clears the ERN owner. The id is checked against ProposalOwners inside the transaction. */
    public static function setOwner(int $id, ?int $ownerId, ?int $actorId): void
    {
        DB::transaction(function () use ($id, $ownerId, $actorId): void {
            $row = self::find($id);
            if ($ownerId !== null && ! ProposalOwners::isAllowed($ownerId)) {
                throw new ProposalRefused('owner_id', 'Choose a person from the lecture team.');
            }
            if ($row->owner_id === $ownerId) {
                return;
            }
            $row->forceFill(['owner_id' => $ownerId])->save();
            TeachingLog::write(TeachingLog::OWNER, $actorId, proposal: $row->id, detail: $ownerId === null ? 'cleared' : 'set');
        });
    }

    /**
     * Stores feedback for the speaker (R3-19). The row is locked; the same text as the newest feedback of this proposal
     * is a double click and stores nothing (returns false). The log line has no text. Step and outcome are not touched.
     */
    public static function addFeedback(int $id, string $body, ?int $actorId): bool
    {
        return DB::transaction(function () use ($id, $body, $actorId): bool {
            $row = self::find($id);
            $newest = ProposalFeedback::query()->where('lecture_proposal_id', $row->id)->orderByDesc('id')->value('body');
            if ($newest === $body) {
                return false;
            }
            (new ProposalFeedback)->forceFill(['lecture_proposal_id' => $row->id, 'body' => $body, 'sent_by' => $actorId, 'created_at' => now()])->save();
            TeachingLog::write(TeachingLog::FEEDBACK, $actorId, proposal: $row->id);

            return true;
        });
    }

    /** The hash that the notes form sends back, to see whether the stored notes changed in the meantime. */
    public static function notesHash(?string $stored): string
    {
        return hash('sha256', (string) $stored);
    }

    /** Saves the internal notes if nobody changed them since the page was drawn. */
    public static function saveNotes(int $id, ?string $text, string $seenHash, ?int $actorId): void
    {
        DB::transaction(function () use ($id, $text, $seenHash, $actorId): void {
            $row = self::find($id);
            if (! hash_equals(self::notesHash($row->internal_notes), $seenHash)) {
                throw new ProposalRefused('internal_notes', self::STALE);
            }
            $clean = trim(str_replace(["\r\n", "\r"], "\n", (string) $text));
            $clean = $clean === '' ? null : $clean;
            if ($clean === $row->internal_notes) {
                return;
            }
            $row->forceFill(['internal_notes' => $clean])->save();
            TeachingLog::write(TeachingLog::NOTES, $actorId, proposal: $row->id);
        });
    }

    /** The row, locked for the length of the transaction (MySQL; SQLite has one writer anyway). */
    private static function find(int $id): LectureProposal
    {
        return LectureProposal::query()->whereKey($id)->lockForUpdate()->firstOrFail();
    }

    /** The locked row, after the page's view of it (step and outcome) was compared with the stored one. Public since R3-18 (deleting uses the same stale check). */
    public static function lockSeen(int $id, mixed $atStep, mixed $atOutcome): LectureProposal
    {
        $row = self::find($id);
        $seenStep = is_string($atStep) && ctype_digit($atStep) ? (int) $atStep : (is_int($atStep) ? $atStep : null);
        $seenOutcome = is_string($atOutcome) ? $atOutcome : (is_null($atOutcome) ? '' : null);
        if ($seenStep !== (int) $row->step || $seenOutcome !== (string) ($row->outcome ?? '')) {
            throw new ProposalRefused('proposal', self::STALE);
        }

        return $row;
    }
}
