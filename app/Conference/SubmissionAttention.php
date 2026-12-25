<?php

namespace App\Conference;

use App\Enums\Role;
use App\Models\Conference;
use App\Models\Submission;
use App\Models\SubmissionReview;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * The submission lines of "Needs attention" on the admin overview (R5-17). Read only: nothing is stored, so a line goes when its
 * cause goes (the same rule as `App\Teaching\TeachingAttention`).
 *
 * Only for an upcoming conference whose switch "Take submissions on this site" is on. Each line is asked of the server for the
 * roles that can act on it: the conference team (`manage-conference`), the final editor (`decide-submissions`) and a reviewer
 * (`review-submissions` and the role itself). Counts only: no title, name, address or reference reaches a line.
 *
 * What `SubmissionConflicts::hiddenFrom()` names (own submissions, declared conflicts) is left out of every count. A
 * holder of the final editor role also loses every submission with a declared conflict (the rule of R5-10 and R5-11),
 * so that nobody can read a hidden row from a number. The saved decisions come from `DecisionSender::eligibleIn()`, the same
 * rows as the card "Send decisions".
 */
final class SubmissionAttention
{
    /**
     * @return list<array{text: string, owner: string, action: string, url: string}>
     */
    public function lines(User $user): array
    {
        $team = Gate::forUser($user)->allows('manage-conference');
        $editor = Gate::forUser($user)->allows('decide-submissions');
        $reviewer = Gate::forUser($user)->allows('review-submissions') && SubmissionConflicts::canReview($user);
        if (! $team && ! $editor && ! $reviewer) {
            return [];
        }

        $conferences = Conference::query()->where('status', Conference::UPCOMING)->where('submissions_on_platform', true)
            ->orderBy('start_date')->orderBy('id')->get(['id', 'slug']);
        if ($conferences->isEmpty()) {
            return [];
        }
        $ids = $conferences->pluck('id')->all();
        $own = SubmissionConflicts::hiddenFrom($user)->whereIn('conference_id', $ids)->pluck('id')->all();
        $lines = [];

        if ($team || $editor) {
            $rows = $this->rows($ids, $own);
            if ($team) {
                array_push($lines, ...$this->teamLines($rows, $conferences));
            }
            if ($editor) {
                $mine = $user->hasRole(Role::FinalEditor)
                    ? array_filter($rows, fn (Submission $row) => ! $row->editor_conflict)
                    : $rows;
                array_push($lines, ...$this->editorLines($mine, $user, $ids, $conferences));
            }
        }
        if ($reviewer) {
            array_push($lines, ...$this->reviewerLines($user, $ids, $own));
        }

        return $lines;
    }

    /**
     * The submitted and revised submissions of the conferences, never an own one, with the counts that the lines need.
     *
     * @param  list<int>  $ids
     * @param  list<int>  $own
     * @return list<Submission>
     */
    private function rows(array $ids, array $own): array
    {
        return Submission::query()->whereIn('conference_id', $ids)->whereIn('status', [Submission::SUBMITTED, Submission::REVISED])
            ->when($own !== [], fn ($query) => $query->whereNotIn('id', $own))
            ->select(['id', 'conference_id', 'status', 'editor_conflict'])
            ->withExists([
                'decisions as decided_round_one' => fn ($decisions) => $decisions->where('round', 1),
                'decisions as decided_round_two' => fn ($decisions) => $decisions->where('round', 2),
            ])
            ->withCount([
                'reviews as all_open_count' => fn ($reviews) => $reviews->where('status', SubmissionReview::OPEN),
                // An open row whose reviewer left, lost the role or ended the membership is a free place (R5-08).
                'reviews as open_reviews_count' => fn ($reviews) => $reviews->where('status', SubmissionReview::OPEN)
                    ->whereHas('reviewer', fn ($reviewer) => SubmissionConflicts::reviewers($reviewer)),
                'reviews as done_reviews_count' => fn ($reviews) => $reviews->where('status', SubmissionReview::DONE),
                'reviews as conflict_reviews_count' => fn ($reviews) => $reviews->where('status', SubmissionReview::CONFLICT),
            ])->get()->all();
    }

    /**
     * @param  list<Submission>  $rows
     * @param  Collection<int, Conference>  $conferences
     * @return list<array{text: string, owner: string, action: string, url: string}>
     */
    private function teamLines(array $rows, $conferences): array
    {
        $none = [];
        $places = 0;
        $placeIn = [];
        foreach ($rows as $row) {
            // Only a submission whose reviewers can still be chosen: submitted, no saved round-1 decision.
            if ($row->status !== Submission::SUBMITTED || $row->decided_round_one) {
                continue;
            }
            $lost = (int) $row->conflict_reviews_count + ((int) $row->all_open_count - (int) $row->open_reviews_count);
            $taken = (int) $row->open_reviews_count + (int) $row->done_reviews_count;
            if ($taken > 0) {
                continue;
            }
            if ($lost === 0) {
                $none[] = $row->conference_id;
            } else {
                $places += min($lost, Submission::MAX_REVIEWERS);
                $placeIn[] = $row->conference_id;
            }
        }

        $lines = [];
        if ($none !== []) {
            $n = count($none);
            $lines[] = ['text' => $n.' submission'.($n > 1 ? 's have' : ' has').' no reviewers yet', 'owner' => 'Conference team', 'action' => 'Assign reviewers', 'url' => $this->urlFor($none, $conferences)];
        }
        if ($places > 0) {
            $lines[] = ['text' => $places.' '.($places > 1 ? 'places need' : 'place needs').' a new reviewer', 'owner' => 'Conference team', 'action' => 'Assign reviewers', 'url' => $this->urlFor($placeIn, $conferences)];
        }

        return $lines;
    }

    /**
     * @param  list<Submission>  $rows  without the own submissions and, for a holder of the role, the declared conflicts
     * @param  list<int>  $ids
     * @param  Collection<int, Conference>  $conferences
     * @return list<array{text: string, owner: string, action: string, url: string}>
     */
    private function editorLines(array $rows, User $user, array $ids, $conferences): array
    {
        $saved = DecisionSender::eligibleIn($ids, $user)->whereNull('submission_decisions.send_requested_at')
            ->selectRaw('submissions.conference_id as conference_id, count(*) as total')->groupBy('submissions.conference_id')
            ->pluck('total', 'conference_id')->all();
        $complete = [];
        $revised = [];
        $forAdmins = [];
        $onlyAdmins = SubmissionConflicts::onlyForAdmins(array_map(fn (Submission $row) => (int) $row->id, array_values($rows)));
        foreach ($rows as $row) {
            if ($row->editor_conflict || in_array((int) $row->id, $onlyAdmins, true)) {
                // The final editor cannot decide this one. The line says who has to (R1-86).
                if (($row->status === Submission::SUBMITTED && ! $row->decided_round_one
                        && ReviewStatus::of((int) $row->open_reviews_count, (int) $row->done_reviews_count) === ReviewStatus::COMPLETE)
                    || ($row->status === Submission::REVISED && ! $row->decided_round_two)) {
                    $forAdmins[] = $row->conference_id;
                }

                continue;
            }
            if ($row->status === Submission::SUBMITTED && ! $row->decided_round_one
                && ReviewStatus::of((int) $row->open_reviews_count, (int) $row->done_reviews_count) === ReviewStatus::COMPLETE) {
                $complete[] = $row->conference_id;
            }
            if ($row->status === Submission::REVISED && ! $row->decided_round_two) {
                $revised[] = $row->conference_id;
            }
        }

        $lines = [];
        $n = (int) array_sum($saved);
        if ($n > 0) {
            $lines[] = ['text' => $n.' decision'.($n > 1 ? 's are' : ' is').' saved but not sent to the author', 'owner' => 'Final editor', 'action' => 'Send', 'url' => $this->urlFor(array_keys($saved), $conferences)];
        }
        if ($complete !== []) {
            $n = count($complete);
            $lines[] = ['text' => $n.' submission'.($n > 1 ? 's have all their reviews and wait' : ' has all its reviews and waits').' for a decision', 'owner' => 'Final editor', 'action' => 'Decide', 'url' => $this->urlFor($complete, $conferences)];
        }
        if ($forAdmins !== []) {
            $n = count($forAdmins);
            $lines[] = ['text' => $n.' submission'.($n > 1 ? 's wait' : ' waits').' for a decision by an admin, because the final editor has a conflict of interest', 'owner' => 'Admin', 'action' => 'Decide', 'url' => $this->urlFor($forAdmins, $conferences)];
        }
        if ($revised !== []) {
            $n = count($revised);
            $lines[] = ['text' => $n.' revision'.($n > 1 ? 's wait' : ' waits').' for the final editor', 'owner' => 'Final editor', 'action' => 'Decide', 'url' => $this->urlFor($revised, $conferences)];
        }

        return $lines;
    }

    /**
     * The reviewer's own open rows of submissions that are still open for review. Nothing of any other row.
     *
     * @param  list<int>  $ids
     * @param  list<int>  $own
     * @return list<array{text: string, owner: string, action: string, url: string}>
     */
    private function reviewerLines(User $user, array $ids, array $own): array
    {
        $n = SubmissionReview::query()->where('reviewer_id', $user->id)->where('status', SubmissionReview::OPEN)
            ->whereHas('submission', fn ($submission) => $submission->whereIn('conference_id', $ids)->where('status', Submission::SUBMITTED)
                ->when($own !== [], fn ($query) => $query->whereNotIn('id', $own))
                ->whereNotExists(fn ($decision) => $decision->selectRaw('1')->from('submission_decisions')
                    ->whereColumn('submission_decisions.submission_id', 'submissions.id')->where('submission_decisions.round', 1)))
            ->count();
        if ($n === 0) {
            return [];
        }

        return [['text' => $n.' review'.($n > 1 ? 's wait' : ' waits').' for you', 'owner' => 'Reviewer', 'action' => 'Review', 'url' => route('admin.conference.reviews.index')]];
    }

    /**
     * The list of the one conference the line is about, or the Conference tab when it is about several.
     *
     * @param  list<int>  $conferenceIds
     * @param  Collection<int, Conference>  $conferences
     */
    private function urlFor(array $conferenceIds, $conferences): string
    {
        $unique = array_values(array_unique($conferenceIds));
        $conference = count($unique) === 1 ? $conferences->firstWhere('id', $unique[0]) : null;

        return $conference === null ? route('admin.tab', 'conference') : route('admin.conference.submissions.index', $conference);
    }
}
