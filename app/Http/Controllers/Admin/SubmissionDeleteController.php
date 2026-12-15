<?php

namespace App\Http\Controllers\Admin;

use App\Conference\SubmissionContactRefused;
use App\Conference\SubmissionDeleter;
use App\Http\Controllers\Controller;
use App\Models\Conference;
use App\Models\Submission;
use App\Teaching\WithdrawalRecord;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Deleting a submission on request (R5-13). Admins only, with the fresh password check (the routes carry `can:administer`, then
 * `can:delete,submission`, then `password.confirm`, so a wrong role or an own submission gets 403 and never sees the password page).
 * The rules, the lock and the log line are in App\Conference\SubmissionDeleter. The record of a restore gets its line after the
 * commit; a failure never blocks the delete. No e-mail is sent: the admin answers the request personally.
 */
class SubmissionDeleteController extends Controller
{
    public function confirm(Conference $conference, Submission $submission): View
    {
        return view('admin.conference.submissions.delete', ['conference' => $conference, 'submission' => $submission]);
    }

    public function destroy(Request $request, Conference $conference, Submission $submission): RedirectResponse
    {
        $id = $submission->id;

        try {
            $created = SubmissionDeleter::delete($submission, $request->user());
        } catch (SubmissionContactRefused $refused) {
            abort($refused->abort ?? 403);
        }
        abort_if($created === null, 404);

        WithdrawalRecord::appendSubmissionSafely([[$id, $created]]);

        return redirect()->route('admin.conference.submissions.index', $conference)->with('status', 'The submission is deleted.');
    }
}
