<?php

namespace App\Teaching;

use App\Http\Requests\LectureProposalRequest;
use App\Models\LectureProposal;
use App\Models\TeachingLog;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * What a speaker may do with their own proposal (R3-15), in one place for the private link and the member route.
 * Each action locks the row, checks the rule again on the locked row and writes only what it must. It never
 * receives a token. The log line holds ids only: no title, no text, no token.
 */
final class ProposalSpeaker
{
    /** The fields of parts 1 and 3 of the form. Name and address are changed by the lecture team on request. */
    public const REVISE_FIELDS = ['title', 'description', 'level', 'format', 'outcomes', 'materials_offer', 'support_wish'];

    /** Withdraw: below "Scheduled" and without an outcome. A public copy of the speaker's lecture goes at once (R3-21). */
    public static function withdraw(LectureProposal $proposal, ?int $actorId): bool
    {
        return DB::transaction(function () use ($proposal, $actorId) {
            $row = LectureProposal::whereKey($proposal->getKey())->lockForUpdate()->first();
            if ($row === null || ! ProposalStatus::canWithdraw($row)) {
                return false;
            }
            $row->forceFill(['outcome' => 'withdrawn', 'outcome_at' => now()])->save();
            TeachingLog::write(TeachingLog::WITHDRAWN, $actorId, proposal: $row->id);
            // R3-21: a speaker who was listed, then stepped back, and now withdraws leaves the public program at once.
            ProgramDates::lockLecturesOf($row);
            ProgramDates::free($row, $actorId, now());
            ProgramDates::clearPublic($row, $actorId, now());

            return true;
        });
    }

    /**
     * Revise: only at "Needs changes". Clears the outcome and starts the review again at step 1.
     *
     * @param  array<string, mixed>  $validated  The result of revisionValidator()
     */
    public static function revise(LectureProposal $proposal, array $validated, ?int $actorId): bool
    {
        return DB::transaction(function () use ($proposal, $validated, $actorId) {
            $row = LectureProposal::whereKey($proposal->getKey())->lockForUpdate()->first();
            if ($row === null || ! ProposalStatus::canRevise($row)) {
                return false;
            }
            $values = [];
            foreach (self::REVISE_FIELDS as $field) {
                $values[$field] = filled($validated[$field] ?? null) ? trim((string) $validated[$field]) : null;
            }
            $row->forceFill($values + ['outcome' => null, 'outcome_at' => null, 'step' => 1])->save();
            TeachingLog::write(TeachingLog::REVISED, $actorId, proposal: $row->id);

            return true;
        });
    }

    /** The validator of a revision: the rules and messages of the proposal form, for its seven fields only. */
    public static function revisionValidator(array $input): ValidatorContract
    {
        return Validator::make(
            collect($input)->only(self::REVISE_FIELDS)->all(),
            LectureProposalRequest::lectureRules(),
            LectureProposalRequest::fieldMessages(),
        );
    }
}
