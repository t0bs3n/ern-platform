<?php

namespace App\Http\Controllers\Admin;

use App\Conference\ReviewerAssignment;
use App\Conference\ReviewerAssignmentException;
use App\Http\Controllers\Controller;
use App\Mail\ReviewRequested;
use App\Models\Conference;
use App\Models\Submission;
use App\Models\SubmissionReview;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Choosing and removing the reviewers of a submission (R5-08). The routes carry `can:manage-conference` and
 * `can:assignReviewers,submission` (the conference team and admins; never their own submission, never a draft). The
 * work and the content log lines are in App\Conference\ReviewerAssignment. The e-mail goes out after the commit and a
 * failure does not undo the assignment.
 */
class SubmissionReviewerController extends Controller
{
    public function __construct(private readonly ReviewerAssignment $assignment) {}

    public function store(Request $request, Conference $conference, Submission $submission): RedirectResponse
    {
        $back = fn () => redirect()->to(route('admin.conference.submissions.show', [$conference, $submission]).'#reviews');

        $ids = $this->ids($request->input('reviewers'));
        if ($ids === null) {
            return $back()->withErrors(['reviewers' => ReviewerAssignment::NOT_IN_LIST]);
        }

        try {
            $people = $this->assignment->assign($submission, $request->user(), $ids);
        } catch (ReviewerAssignmentException $refusal) {
            return $back()->withErrors(['reviewers' => $refusal->getMessage()]);
        }

        $this->tell($people, (string) $conference->name, $submission->id);

        return $back()->with('status', 'Assigned: '.implode(' and ', array_map(fn (User $person) => $person->full_name, $people)).'.');
    }

    public function destroy(Request $request, Conference $conference, Submission $submission, SubmissionReview $review): RedirectResponse
    {
        $back = redirect()->to(route('admin.conference.submissions.show', [$conference, $submission]).'#reviews');

        try {
            $this->assignment->remove($review, $request->user());
        } catch (ReviewerAssignmentException $refusal) {
            abort_if($refusal->missing, 404);

            return $back->withErrors(['reviewers' => $refusal->getMessage()]);
        }

        return $back->with('status', 'Removed. The place is free again.');
    }

    /**
     * The chosen ids: a list of distinct whole numbers (none is allowed: the count is checked against the free places later), or null.
     *
     * @return list<int>|null
     */
    private function ids(mixed $input): ?array
    {
        if ($input === null || $input === '') {
            return [];
        }
        if (! is_array($input)) {
            return null;
        }
        $ids = [];
        foreach ($input as $value) {
            if (! is_string($value) && ! is_int($value)) {
                return null;
            }
            if (! preg_match('/\A[1-9][0-9]{0,17}\z/', (string) $value)) {
                return null;
            }
            $ids[] = (int) $value;
        }

        return count($ids) === count(array_unique($ids)) ? $ids : null;
    }

    /**
     * The e-mail goes after the commit, at once and never through the queue (no link is stored, but the rule of release 5 is the
     * same for every e-mail). It holds the conference name and the link only. A failure is logged with ids and the error class only.
     *
     * @param  list<User>  $people
     */
    private function tell(array $people, string $conference, int $submissionId): void
    {
        $link = route('admin.conference.reviews.index');
        $addresses = array_map(fn (User $person) => (string) $person->email, $people);
        defer(function () use ($addresses, $conference, $link, $submissionId) {
            foreach ($addresses as $address) {
                try {
                    Mail::to($address)->send(new ReviewRequested($conference, $link));
                } catch (Throwable $e) {
                    Log::warning('A review request could not be sent.', ['submission' => $submissionId, 'kind' => 'review_requested', 'error' => $e::class]);
                }
            }
        });
    }
}
