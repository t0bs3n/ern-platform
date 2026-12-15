<?php

namespace Tests\Support;

use App\Conference\SubmissionWindow;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * R5-12: an invented conference (MakesSubmitForm) with "Revised abstracts due on" 15 April 2027, the clock at 1 April 2027, 12:00 in
 * New York ("Raleigh time"), and submissions that were asked for revisions. Everything is invented.
 */
trait MakesRevisions
{
    use MakesSubmitForm;

    /** The date of the sent decision and of the conference, as 'Y-m-d'. */
    protected const DUE = '2027-04-15';

    protected function setUpRevisions(array $conference = []): void
    {
        $this->makeConference($conference + ['revisions_due_on' => self::DUE]);
        $this->travelTo('2027-04-01 16:00:00');
    }

    /**
     * A `revising` submission with its sent round-1 decision and a token. The old text is distinct, so that a change shows.
     *
     * @return array{0: Submission, 1: string}
     */
    protected function makeRevising(array $override = [], ?User $user = null, ?string $decisionDue = self::DUE, string $status = Submission::REVISING): array
    {
        $token = Str::random(48);
        $n = ++$this->made;
        $factory = Submission::factory()->status($status);
        if ($user !== null) {
            $factory = $factory->forUser($user);
        }
        $defaults = [
            'conference_id' => $this->conference->id, 'token_hash' => hash('sha256', $token), 'reference' => 'EXNEXT-0'.sprintf('%02d', $n),
            'title' => 'The first invented title '.$n, 'format' => 'poster', 'strand' => 'Technology',
            'affiliation' => 'First University (example)', 'coauthors' => 'Bo Beispiel, Other University (example)',
            'keywords' => 'first, old, text', 'reference_list' => 'Author, A. (2020). The first invented article. Journal of Invented Studies (example), 1(1), 1-10.',
            'unavailable_days' => ['2027-11-09'],
            'sections' => array_map(fn (string $heading) => ['heading' => $heading, 'text' => 'The first text of '.$heading.'.'], SubmissionWindow::HEADINGS),
        ];
        if ($user === null) {
            $defaults += ['author_name' => 'Wren Reviser', 'email' => 'wren'.$n.'@example.test'];
        }
        $row = $factory->create($override + $defaults);
        if ($decisionDue !== null) {
            $this->sentDecision($row, $decisionDue);
        }

        return [$row, $token];
    }

    /** The sent round-1 decision "Acceptance subject to revisions" with the date the author was told. */
    protected function sentDecision(Submission $row, string $due): SubmissionDecision
    {
        return SubmissionDecision::factory()->result(SubmissionDecision::REVISE)->sent()->create([
            'submission_id' => $row->id, 'revisions_due_on' => $due, 'feedback' => 'Please change the methods.',
        ]);
    }

    /** A complete, valid revision: no name and no address (they are the stored ones), a new text. @return array<string, mixed> */
    protected function revisionFields(array $override = []): array
    {
        $data = $this->valid($override + [
            'sub_title' => 'The revised invented title', 'sub_s2' => 'The revised invented methods with the sponsors named.',
            'sub_keywords' => 'revised, new, text', 'sub_strand' => 'Business and markets', 'sub_format' => 'talk',
        ]);
        unset($data['sub_email'], $data['sub_name']);

        return $data;
    }

    /** A copy of the columns that a revision must never change. @return array<string, mixed> */
    protected function untouched(Submission $row): array
    {
        $row = $row->fresh();

        return $row->only(['email', 'user_id', 'token_hash', 'reference', 'conference_id', 'author_name'])
            + ['draft_saved_at' => $row->draft_saved_at?->format('Y-m-d H:i:s'), 'submitted_at' => $row->submitted_at?->format('Y-m-d H:i:s')];
    }
}
