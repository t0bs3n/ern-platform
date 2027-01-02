<?php

namespace App\Conference;

use App\Models\ContentLog;
use App\Models\Submission;
use Illuminate\Support\Facades\DB;

/**
 * The things an author does to a stored draft through its private link (R5-04, R5-39): "Save the draft", "Submit now" and "Delete this draft". One place,
 * so that the member's page (R5-16) uses the same code and the same locks.
 *
 * All three re-read the row under a lock and act only while it is still a draft, so a late save from a second tab can never
 * overwrite an abstract that was submitted in the meantime, and two clicks on "Submit now" give one reference number and one
 * e-mail. None of them changes the address, the user, the conference or the token of a row that stays: the callers pass text
 * only, and a delete removes the whole row.
 */
final class SubmissionDraft
{
    /**
     * "Save the draft": the text and `draft_saved_at`. No e-mail, no new link.
     *
     * @param  array<string, mixed>  $typed  checked for its length only
     * @return string `saved`, `submitted` (it is not a draft any more: nothing was changed) or `gone` (the row is deleted)
     */
    public static function save(Submission $submission, array $typed): string
    {
        return DB::transaction(function () use ($submission, $typed): string {
            $row = Submission::query()->whereKey($submission->id)->lockForUpdate()->first();
            if ($row === null) {
                return 'gone';
            }
            if (! $row->isDraft()) {
                return 'submitted';
            }
            SubmissionForm::writeText($row, $typed, true);
            $row->forceFill(['draft_saved_at' => now()])->save();

            return 'saved';
        });
    }

    /**
     * "Submit now": the full text, the status, `submitted_at`, both boxes (ticked again at this step) and the reference number.
     * The lock order is the one of R5-02: the conference row FIRST, then the submission row, and the number is taken last.
     * `draft_saved_at` stays as it was, and the token stays: the draft's link becomes the link of the submission page.
     *
     * @param  array<string, mixed>  $typed  checked in full, with the word limit
     * @return array{result: string, submission: ?Submission} `submitted`, `already` (it was submitted before: nothing was changed, the row is the one stored) or `gone`
     */
    public static function submit(Submission $submission, array $typed): array
    {
        return DB::transaction(function () use ($submission, $typed): array {
            SubmissionNumber::lockConference((int) $submission->conference_id);
            $row = Submission::query()->whereKey($submission->id)->lockForUpdate()->first();
            if ($row === null) {
                return ['result' => 'gone', 'submission' => null];
            }
            if (! $row->isDraft()) {
                return ['result' => 'already', 'submission' => $row];
            }

            SubmissionForm::writeText($row, $typed, false);
            $row->forceFill([
                'status' => Submission::SUBMITTED,
                'submitted_at' => now(),
                'registration_promised' => true,
                'coauthors_agreed' => true,
            ])->save();
            SubmissionNumber::assign($row);

            return ['result' => 'submitted', 'submission' => $row];
        });
    }

    /**
     * "Delete this draft" (R5-39): the row is locked first (and nothing else: no number is taken, so no deadlock with `submit()`),
     * read again, and removed only while it is still a draft. The log line holds the submission id and no actor. The record line for a
     * restore is written by the caller after the commit.
     *
     * @return array{result: string, created: int} `deleted`, `submitted` (it is not a draft any more: nothing was changed) or `gone`; `created` is the creation time (unix seconds) of a deleted row
     */
    public static function delete(Submission $submission): array
    {
        return DB::transaction(function () use ($submission): array {
            $row = Submission::query()->whereKey($submission->id)->lockForUpdate()->first();
            if ($row === null) {
                return ['result' => 'gone', 'created' => 0];
            }
            if (! $row->isDraft()) {
                return ['result' => 'submitted', 'created' => 0];
            }

            $created = (int) $row->created_at?->getTimestamp();
            SubmissionDeleter::remove($row);
            ContentLog::write(ContentLog::KIND_SUBMISSION, ContentLog::DELETED, null, $row->id);

            return ['result' => 'deleted', 'created' => $created];
        });
    }
}
