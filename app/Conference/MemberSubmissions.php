<?php

namespace App\Conference;

use App\Models\Conference;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\SubmissionReview;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * A member's own submissions (R5-16): the rows and the tile of the member overview, and the two parts of "Download my data". The one
 * place for the rules, like MemberAgenda. Personal data: every method works on one member's own rows, nothing is logged.
 *
 * Whose submissions: the rows whose `user_id` is the member, never those that only carry the member's address (a stranger can type
 * any address; a guest submission stays reachable through its private link).
 *
 * The download holds fixed field lists, never an id, the token hash, `editor_conflict`, a review, a reviewer, `decided_by`, the
 * internal status or a send mark. The final editor's own decisions and a team member's actions are not in it (work for ERN in a
 * team role is not the member's own data); the reviewer's own reviews are.
 */
final class MemberSubmissions
{
    /**
     * The rows of the member overview, newest first, and the tile.
     *
     * @return array{rows: list<array{id: int, meta: string, title: string, by: string, decision: ?string}>, tile: ?array{conference: Conference, count: int}}
     */
    public static function overview(User $user): array
    {
        $submissions = $user->submissions()->with('conference')
            ->orderByRaw('coalesce(submitted_at, draft_saved_at, created_at) desc')->orderByDesc('id')->get();

        $rows = $submissions->map(fn (Submission $submission) => self::row($submission))->all();

        $tile = null;
        $newest = $submissions->first()?->conference;
        if ($newest !== null && $newest->submissionWindow()->takesSubmissions()) {
            $tile = [
                'conference' => $newest,
                'count' => $submissions->where('conference_id', $newest->id)->where('status', '!=', Submission::DRAFT)->count(),
            ];
        }

        return ['rows' => $rows, 'tile' => $tile];
    }

    /** @return array{id: int, meta: string, title: string, by: string, decision: ?string} */
    private static function row(Submission $submission): array
    {
        $conference = $submission->conference;
        $window = $conference->submissionWindow();
        $row = ['id' => $submission->id, 'meta' => '', 'title' => (string) $submission->title, 'by' => '', 'decision' => null];

        if ($submission->isDraft()) {
            $saved = $submission->draft_saved_at ?? $submission->created_at;
            $row['meta'] = 'Your '.$conference->name.' draft';
            $row['title'] = $row['title'] !== '' ? $row['title'] : 'Untitled draft';
            $row['by'] = $window->isOpen()
                ? 'Last saved at '.$window->momentText($saved, withDate: true).'. Abstracts are due on '.$window->deadlineText().'.'
                : 'The deadline has passed. This draft was not submitted.';

            return $row;
        }

        $row['meta'] = 'Your '.$conference->name.' submission · '.$submission->reference;
        $state = AuthorStatus::of($submission);
        if ($state === AuthorStatus::REVIEW) {
            $row['by'] = $conference->decisions_on !== null ? 'In review. Decisions go out on '.$conference->decisions_on->format('j F Y').'.' : 'In review.';
        } elseif ($state === AuthorStatus::REVISED) {
            $row['by'] = 'Revision received. The editor checks the revised abstract.';
        } else {
            $row['decision'] = AuthorStatus::label($state);
            $row['by'] = 'Open your submission page for the feedback.';
        }

        return $row;
    }

    /**
     * The member's own submissions for "Download my data", oldest first, drafts included, as they typed them (decided by Tobi on
     * 20 December 2026), with the decisions that were SENT and their feedback. Two queries for the decisions and conferences
     * together with the rows, whatever the number of submissions.
     *
     * @return list<array<string, mixed>>
     */
    public static function forDownload(User $user): array
    {
        $submissions = $user->submissions()->with('conference')->orderBy('created_at')->orderBy('id')->get();
        $decisions = SubmissionDecision::query()->whereIn('submission_id', $submissions->pluck('id'))->whereNotNull('sent_at')
            ->orderBy('round')->orderBy('id')->get()->groupBy('submission_id');
        $time = self::time(...);

        return $submissions->map(function (Submission $submission) use ($decisions, $time) {
            $first = $submission->firstVersion();

            return [
                'conference' => $submission->conference?->name,
                'reference' => $submission->reference,
                'status' => $submission->isDraft() ? 'Draft' : AuthorStatus::label(AuthorStatus::of($submission)),
                'title' => $submission->title,
                'format' => SubmissionWindow::FORMATS[(string) $submission->format] ?? null,
                'strand' => $submission->strand,
                'name' => $submission->author_name,
                'email' => $submission->email,
                'university_or_organization' => $submission->affiliation,
                'co_authors' => $submission->coauthors,
                'sections' => self::sections($submission->sections ?? []),
                'references' => $submission->reference_list,
                'keywords' => $submission->keywords,
                'days_you_cannot_present' => array_values(array_filter((array) $submission->unavailable_days, 'is_string')),
                'registration_promised' => (bool) $submission->registration_promised,
                'co_authors_agreed' => (bool) $submission->coauthors_agreed,
                'draft_saved_at' => $time($submission->draft_saved_at),
                'submitted_at' => $time($submission->submitted_at),
                'revised_at' => $time($submission->revised_at),
                'first_version' => $first === null ? null : [
                    'title' => $first['title'],
                    'format' => $first['format'] !== null ? (SubmissionWindow::FORMATS[$first['format']] ?? null) : null,
                    'strand' => $first['strand'],
                    'university_or_organization' => $first['affiliation'],
                    'co_authors' => $first['coauthors'],
                    'sections' => self::sections($first['sections']),
                    'references' => $first['reference_list'],
                    'keywords' => $first['keywords'],
                    'days_you_cannot_present' => $first['unavailable_days'],
                ],
                'decisions' => ($decisions[$submission->id] ?? collect())->map(fn (SubmissionDecision $decision) => [
                    'decision' => SubmissionDecision::AUTHOR_WORDS[$decision->result] ?? null,
                    'feedback' => $decision->feedback,
                    'sent_at' => $time($decision->sent_at),
                    'revisions_due_on' => $decision->revisions_due_on?->format('Y-m-d'),
                ])->values()->all(),
            ];
        })->values()->all();
    }

    /**
     * The reviews the member wrote or was asked to write, oldest first: the member's own work, with the recommendation and the
     * comments. Never the title, the authors or the text of the abstract, another reviewer's review or the decision.
     *
     * @return list<array<string, mixed>>
     */
    public static function reviewsForDownload(User $user): array
    {
        $labels = [SubmissionReview::OPEN => 'Open', SubmissionReview::DONE => 'Done', SubmissionReview::CONFLICT => 'Handed back'];
        $time = self::time(...);

        return $user->reviewsWritten()->with('submission.conference')->orderBy('assigned_at')->orderBy('id')->get()
            ->map(fn (SubmissionReview $review) => [
                'conference' => $review->submission?->conference?->name,
                'reference' => $review->submission?->reference,
                'status' => $labels[$review->status] ?? null,
                'recommendation' => SubmissionReview::RECOMMENDATIONS[(string) $review->recommendation] ?? null,
                'comments' => $review->comments,
                'assigned_at' => $time($review->assigned_at),
                'completed_at' => $time($review->completed_at),
            ])->values()->all();
    }

    /**
     * @param  array<int, mixed>  $rows
     * @return list<array{heading: string, text: string}>
     */
    private static function sections(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $out[] = ['heading' => (string) ($row['heading'] ?? ''), 'text' => (string) ($row['text'] ?? '')];
            }
        }

        return $out;
    }

    private static function time(?CarbonInterface $value): ?string
    {
        return $value === null ? null : Carbon::instance($value)->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
