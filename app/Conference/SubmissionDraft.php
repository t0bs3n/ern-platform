<?php

namespace App\Conference;

use App\Models\Submission;
use Illuminate\Support\Facades\DB;

/**
 * The two things an author does to a stored draft through its private link (R5-04): "Save the draft" and "Submit now". One place,
 * so that the member's page (R5-16) uses the same code and the same locks.
 *
 * Both re-read the row under a lock and act only while it is still a draft, so a late save from a second tab can never overwrite
 * an abstract that was submitted in the meantime, and two clicks on "Submit now" give one reference number and one e-mail. Neither
 * reads or changes the address, the user, the conference or the token of the row: the callers pass text only.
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
}
