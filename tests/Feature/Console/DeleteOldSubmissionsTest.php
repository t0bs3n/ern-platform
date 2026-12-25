<?php

namespace Tests\Feature\Console;

use App\Admin\LogLines;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\SubmissionReview;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * R5-18: ern:delete-old-submissions deletes submissions by the rules of question 4 of release 5. Invented data only. Every test
 * pins the time. Each rule is tested the second (or the hour of the zone) before its limit and at the limit.
 */
class DeleteOldSubmissionsTest extends TestCase
{
    use RefreshDatabase;

    /** @param array<string, mixed> $attributes */
    private function conference(array $attributes = []): Conference
    {
        return Conference::factory()->create($attributes + ['status' => Conference::UPCOMING, 'start_date' => '2027-03-08', 'end_date' => '2027-03-10']);
    }

    /** @param array<string, mixed> $attributes */
    private function sub(Conference $conference, string $status, array $attributes = []): Submission
    {
        return Submission::factory()->for($conference)->status($status)->create($attributes);
    }

    /** @param array<string, mixed> $attributes */
    private function decide(Submission $submission, string $result, ?string $sentAt, int $round = 1, array $attributes = []): SubmissionDecision
    {
        return SubmissionDecision::factory()->create($attributes + [
            'submission_id' => $submission->id, 'round' => $round, 'result' => $result, 'sent_at' => $sentAt,
            'saved_at' => '2027-01-01 00:00:00',
        ]);
    }

    private function runJob(): string
    {
        Artisan::call('ern:delete-old-submissions');

        return Artisan::output();
    }

    private function exists(Submission $submission): bool
    {
        return Submission::query()->whereKey($submission->id)->exists();
    }

    /** The row stays one second before the limit and is gone at the limit. */
    private function assertBoundary(Submission $row, string $before, string $at): void
    {
        $this->travelTo($before);
        $this->runJob();
        $this->assertTrue($this->exists($row), 'The row must stay at '.$before);
        $this->travelTo($at);
        $this->runJob();
        $this->assertFalse($this->exists($row), 'The row must be gone at '.$at);
    }

    public function test_a_draft_stays_until_30_days_after_the_deadline_and_goes_then(): void
    {
        $conference = $this->conference(['submission_deadline_at' => '2027-03-01 12:00:00']);
        $draft = $this->sub($conference, Submission::DRAFT);

        $this->assertBoundary($draft, '2027-03-31 11:59:59', '2027-03-31 12:00:00');
    }

    public function test_a_draft_counts_from_the_current_deadline_after_it_was_moved_later(): void
    {
        $conference = $this->conference(['submission_deadline_at' => '2027-03-01 12:00:00']);
        $draft = $this->sub($conference, Submission::DRAFT);
        $conference->forceFill(['submission_deadline_at' => '2027-04-01 12:00:00'])->save();

        $this->assertBoundary($draft, '2027-05-01 11:59:59', '2027-05-01 12:00:00');
    }

    public function test_a_draft_without_a_deadline_follows_the_conference_end(): void
    {
        // Berlin in June is UTC+2: day 91 after 10 March starts on 9 June at 00:00 local, 8 June at 22:00 UTC.
        $conference = $this->conference(['submission_deadline_at' => null]);
        $draft = $this->sub($conference, Submission::DRAFT);

        $this->assertBoundary($draft, '2027-06-08 21:59:59', '2027-06-08 22:00:00');
    }

    public function test_a_rejected_submission_stays_until_90_days_after_the_sent_rejection_and_goes_then(): void
    {
        $row = $this->sub($this->conference(['end_date' => '2028-01-10']), Submission::REJECTED);
        $this->decide($row, SubmissionDecision::REJECT, '2027-03-01 10:00:00');

        $this->assertBoundary($row, '2027-05-30 09:59:59', '2027-05-30 10:00:00');
    }

    public function test_a_round_2_rejection_counts_from_its_own_sending_not_from_the_revision_request(): void
    {
        $row = $this->sub($this->conference(['end_date' => '2028-01-10']), Submission::REJECTED);
        $this->decide($row, SubmissionDecision::REVISE, '2027-01-01 10:00:00', 1, ['revisions_due_on' => '2027-01-20']);
        $this->decide($row, SubmissionDecision::REJECT, '2027-03-01 10:00:00', 2);

        // 90 days after the first sending would be 2027-04-01: the row must still be there on 29 May.
        $this->assertBoundary($row, '2027-05-30 09:59:59', '2027-05-30 10:00:00');
    }

    public function test_an_unsent_rejection_does_not_count(): void
    {
        $row = $this->sub($this->conference(['end_date' => '2028-01-10']), Submission::REJECTED);
        $this->decide($row, SubmissionDecision::REJECT, null);

        // A year after it was saved, still there: only the conference end (the fallback) can delete it.
        $this->travelTo('2027-12-01 12:00:00');
        $this->runJob();
        $this->assertTrue($this->exists($row));

        // The fallback: 90 days after 10 January 2028 (Berlin, UTC+1): day 91 starts on 10 April 2028 00:00 local (summer time: 9 April 22:00 UTC).
        $this->assertBoundary($row, '2028-04-09 21:59:59', '2028-04-09 22:00:00');
    }

    /** @return array<string, array{0: ?string, 1: ?string}> stored date, current date */
    public static function revisingDates(): array
    {
        return [
            'only the stored date' => ['2027-03-01', null],
            'stored date later than the conference date' => ['2027-03-01', '2027-02-01'],
            'conference date moved later' => ['2027-02-01', '2027-03-01'],
            'only the conference date' => [null, '2027-03-01'],
        ];
    }

    #[DataProvider('revisingDates')]
    public function test_revising_stays_on_day_90_after_the_due_day_and_goes_on_day_91(?string $stored, ?string $current): void
    {
        // Due day 1 March: day 91 is 31 May. New York in May is UTC-4, so 31 May starts at 04:00 UTC and 03:00 UTC is still 30 May there.
        $conference = $this->conference(['timezone' => 'America/New_York', 'revisions_due_on' => $current, 'end_date' => '2027-03-10']);
        $row = $this->sub($conference, Submission::REVISING);
        $this->decide($row, SubmissionDecision::REVISE, '2027-02-01 10:00:00', 1, ['revisions_due_on' => $stored]);

        $this->travelTo('2027-05-31 03:00:00');
        $this->runJob();
        $this->assertTrue($this->exists($row), 'Day 90 in New York: the row stays although it is day 91 in UTC.');
        $this->assertBoundary($row, '2027-05-31 03:59:59', '2027-05-31 04:00:00');
    }

    public function test_revising_counts_from_the_later_of_the_stored_and_the_current_due_date_when_the_team_moves_it_later_after_sending(): void
    {
        $conference = $this->conference(['timezone' => 'America/New_York', 'revisions_due_on' => '2027-03-01']);
        $row = $this->sub($conference, Submission::REVISING);
        $this->decide($row, SubmissionDecision::REVISE, '2027-02-01 10:00:00', 1, ['revisions_due_on' => '2027-03-01']);
        $conference->forceFill(['revisions_due_on' => '2027-04-01'])->save();

        // Without the move the row would go on 31 May; with 1 April it goes on 1 July (04:00 UTC).
        $this->travelTo('2027-06-15 12:00:00');
        $this->runJob();
        $this->assertTrue($this->exists($row));
        $this->assertBoundary($row, '2027-07-01 03:59:59', '2027-07-01 04:00:00');
    }

    /** R1-85: the due day for revisions counts only while the author revises. Without a deadline or a sent rejection, everything else waits for the conference end. */
    public function test_a_past_due_day_for_revisions_deletes_nothing_but_revising_submissions(): void
    {
        $conference = $this->conference(['revisions_due_on' => '2027-03-01', 'end_date' => '2027-12-10', 'submission_deadline_at' => null]);
        $rows = [];
        foreach (Submission::STATUSES as $status) {
            $rows[$status] = $this->sub($conference, $status);
            $this->decide($rows[$status], SubmissionDecision::REVISE, '2027-02-01 10:00:00', 1, ['revisions_due_on' => '2027-03-01']);
        }

        // More than 90 days after the due day, and before the end of the conference.
        $this->travelTo('2027-09-01 12:00:00');
        $this->runJob();

        $left = array_keys(array_filter($rows, fn (Submission $row): bool => $this->exists($row)));
        $this->assertSame(array_values(array_diff(Submission::STATUSES, [Submission::REVISING])), $left);
    }

    public function test_revising_with_no_due_date_follows_the_conference_end(): void
    {
        $conference = $this->conference(['timezone' => 'America/New_York', 'revisions_due_on' => null, 'end_date' => '2027-03-10']);
        $row = $this->sub($conference, Submission::REVISING);

        // Day 91 after 10 March is 9 June; it starts at 04:00 UTC in New York.
        $this->assertBoundary($row, '2027-06-09 03:59:59', '2027-06-09 04:00:00');
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: string}> status, zone, the last second before, the first second at the limit (UTC) */
    public static function conferenceEndCases(): array
    {
        $cases = [];
        foreach ([Submission::SUBMITTED, Submission::REVISED, Submission::ACCEPTED] as $status) {
            // Day 91 after 10 March 2027 is 9 June. Auckland (UTC+12 in June) starts it on 8 June at 12:00 UTC, Los Angeles (UTC-7) on 9 June at 07:00 UTC.
            $cases[$status.' in Auckland'] = [$status, 'Pacific/Auckland', '2027-06-08 11:59:59', '2027-06-08 12:00:00'];
            $cases[$status.' in Los Angeles'] = [$status, 'America/Los_Angeles', '2027-06-09 06:59:59', '2027-06-09 07:00:00'];
        }

        return $cases;
    }

    #[DataProvider('conferenceEndCases')]
    public function test_submitted_revised_and_accepted_stay_until_90_days_after_the_conference_end_in_its_zone(string $status, string $zone, string $before, string $at): void
    {
        $row = $this->sub($this->conference(['timezone' => $zone, 'end_date' => '2027-03-10']), $status);

        $this->assertBoundary($row, $before, $at);
    }

    public function test_an_accepted_submission_is_not_deleted_90_days_after_its_decision(): void
    {
        $row = $this->sub($this->conference(['end_date' => '2027-12-01']), Submission::ACCEPTED);
        $this->decide($row, SubmissionDecision::ACCEPT, '2027-01-01 10:00:00');

        $this->travelTo('2027-06-01 12:00:00');
        $this->runJob();

        $this->assertTrue($this->exists($row));
    }

    public function test_updated_at_draft_saved_at_and_submitted_at_are_ignored(): void
    {
        $conference = $this->conference(['end_date' => '2028-01-10']);
        $notDue = $this->sub($conference, Submission::SUBMITTED);
        $old = '2020-01-01 00:00:00';
        DB::table('submissions')->where('id', $notDue->id)->update(['created_at' => $old, 'updated_at' => $old, 'draft_saved_at' => $old, 'submitted_at' => $old]);

        $dueConference = $this->conference(['end_date' => '2027-03-10']);
        $due = $this->sub($dueConference, Submission::SUBMITTED);

        $this->travelTo('2027-09-01 12:00:00');
        $fresh = now()->toDateTimeString();
        DB::table('submissions')->where('id', $due->id)->update(['updated_at' => $fresh, 'draft_saved_at' => $fresh, 'submitted_at' => $fresh]);
        $this->runJob();

        $this->assertTrue($this->exists($notDue));
        $this->assertFalse($this->exists($due));
    }

    public function test_reviews_and_decisions_go_with_the_submission(): void
    {
        $conference = $this->conference(['end_date' => '2027-03-10']);
        $one = $this->sub($conference, Submission::SUBMITTED);
        $two = $this->sub($conference, Submission::ACCEPTED);
        $three = $this->sub($conference, Submission::REJECTED);
        SubmissionReview::factory()->open()->create(['submission_id' => $one->id]);
        SubmissionReview::factory()->done()->create(['submission_id' => $one->id]);
        SubmissionReview::factory()->conflict()->create(['submission_id' => $one->id]);
        $this->decide($one, SubmissionDecision::ACCEPT, null);
        $this->decide($two, SubmissionDecision::ACCEPT, null, 1, ['send_requested_at' => '2027-01-01 00:00:00']);
        $this->decide($three, SubmissionDecision::REJECT, '2027-01-01 10:00:00');
        $this->assertSame(3, SubmissionReview::count());
        $this->assertSame(3, SubmissionDecision::count());

        $this->travelTo('2027-09-01 12:00:00');
        $this->runJob();

        $this->assertSame(0, Submission::count());
        $this->assertSame(0, SubmissionReview::count());
        $this->assertSame(0, SubmissionDecision::count());
    }

    public function test_the_abstract_made_from_it_stays_unchanged(): void
    {
        $conference = $this->conference(['end_date' => '2027-03-10']);
        $abstract = ConferenceAbstract::factory()->for($conference)->create();
        $row = $this->sub($conference, Submission::ACCEPTED);
        $row->forceFill(['conference_abstract_id' => $abstract->id, 'abstract_made_at' => '2027-02-01 00:00:00'])->save();
        $before = ConferenceAbstract::query()->findOrFail($abstract->id)->getAttributes();

        $this->travelTo('2027-09-01 12:00:00');
        $this->runJob();

        $this->assertFalse($this->exists($row));
        $this->assertSame($before, ConferenceAbstract::query()->findOrFail($abstract->id)->getAttributes());
    }

    public function test_other_submissions_and_conferences_are_untouched(): void
    {
        $old = $this->conference(['end_date' => '2027-03-10']);
        $later = $this->conference(['end_date' => '2028-03-10']);
        $gone = $this->sub($old, Submission::SUBMITTED);
        $stays = $this->sub($later, Submission::SUBMITTED);
        $draftStays = $this->sub($later, Submission::DRAFT);
        $oldDraftNoDeadline = $this->sub($later, Submission::DRAFT);
        $before = Submission::query()->findOrFail($stays->id)->getAttributes();

        $this->travelTo('2027-09-01 12:00:00');
        $this->runJob();

        $this->assertFalse($this->exists($gone));
        $this->assertTrue($this->exists($draftStays));
        $this->assertTrue($this->exists($oldDraftNoDeadline));
        $this->assertSame($before, Submission::query()->findOrFail($stays->id)->getAttributes());
        $this->assertSame(2, Conference::count());
    }

    public function test_one_log_line_holds_the_count_without_actor(): void
    {
        $conference = $this->conference(['end_date' => '2027-03-10']);
        $this->sub($conference, Submission::SUBMITTED);
        $this->sub($conference, Submission::ACCEPTED);
        $this->sub($this->conference(['end_date' => '2028-03-10']), Submission::SUBMITTED);

        $this->travelTo('2027-09-01 12:00:00');
        $this->runJob();

        $line = ContentLog::query()->sole();
        $this->assertSame(ContentLog::KIND_SUBMISSION, $line->kind);
        $this->assertSame('deleted_by_rule', $line->action);
        $this->assertNull($line->actor_id);
        $this->assertSame(2, (int) $line->item_id);
    }

    public function test_no_log_line_when_nothing_is_due(): void
    {
        $this->sub($this->conference(['end_date' => '2028-03-10']), Submission::SUBMITTED);

        $this->travelTo('2027-09-01 12:00:00');
        $this->assertSame("Deleted 0 old submission(s).\n", $this->runJob());

        $this->assertSame(0, ContentLog::count());
    }

    public function test_the_log_line_reads_plainly(): void
    {
        $row = (new ContentLog)->forceFill(['kind' => ContentLog::KIND_SUBMISSION, 'action' => ContentLog::DELETED_BY_RULE, 'actor_id' => null, 'item_id' => 3]);

        $this->assertSame('Deleted 3 old submission(s) by the keeping rules', LogLines::describe('content', $row));
    }

    public function test_no_record_line_is_written(): void
    {
        $this->sub($this->conference(['end_date' => '2027-03-10']), Submission::SUBMITTED);
        $before = glob(config('ern.withdrawal_folder').'/submissions-*.txt') ?: [];

        $this->travelTo('2027-09-01 12:00:00');
        $this->runJob();

        $this->assertSame($before, glob(config('ern.withdrawal_folder').'/submissions-*.txt') ?: []);
    }

    public function test_the_output_holds_counts_only(): void
    {
        $row = $this->sub($this->conference(['end_date' => '2027-03-10', 'name' => 'EXCONFOUT']), Submission::SUBMITTED, [
            'author_name' => 'Quentin Invented', 'email' => 'quentin@example.org', 'title' => 'A very invented title', 'reference' => 'EXCONFOUT-777',
        ]);

        $this->travelTo('2027-09-01 12:00:00');
        $output = $this->runJob();

        $this->assertSame("Deleted 1 old submission(s).\n", $output);
        foreach (['Quentin', 'quentin@example.org', 'invented title', 'EXCONFOUT', '777', 'Example University'] as $word) {
            $this->assertStringNotContainsString($word, $output);
        }
        $this->assertFalse($this->exists($row));
    }

    public function test_a_failure_on_one_row_keeps_it_deletes_the_others_and_logs_the_class_only(): void
    {
        $conference = $this->conference(['end_date' => '2027-03-10']);
        $first = $this->sub($conference, Submission::SUBMITTED);
        $broken = $this->sub($conference, Submission::SUBMITTED);
        $third = $this->sub($conference, Submission::SUBMITTED);
        Submission::deleting(function (Submission $row) use ($broken): void {
            if ($row->id === $broken->id) {
                throw new RuntimeException('Secret text of Quentin Invented and quentin@example.org');
            }
        });
        Log::partialMock()->shouldReceive('warning')->once()->with('Deleting an old submission failed.', ['submission' => $broken->id, 'error' => 'RuntimeException']);
        Log::partialMock()->shouldReceive('error')->never();

        $this->travelTo('2027-09-01 12:00:00');
        $code = Artisan::call('ern:delete-old-submissions');
        $output = Artisan::output();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Deleted 2 old submission(s).', $output);
        $this->assertStringContainsString('1 submission(s) could not be deleted. The technical log names the error.', $output);
        $this->assertStringNotContainsString('Secret', $output);
        $this->assertFalse($this->exists($first));
        $this->assertTrue($this->exists($broken));
        $this->assertFalse($this->exists($third));
        $this->assertSame(2, (int) ContentLog::query()->sole()->item_id);
    }

    public function test_a_row_that_stops_being_due_before_the_lock_is_kept(): void
    {
        $conference = $this->conference(['submission_deadline_at' => '2027-03-01 12:00:00']);
        $draft = $this->sub($conference, Submission::DRAFT);
        $this->travelTo('2027-03-31 12:00:00');

        // The team moves the deadline after the list was made and before the row is locked.
        $moved = false;
        DB::listen(function ($query) use (&$moved, $conference) {
            if (! $moved && DB::transactionLevel() > 0 && str_contains($query->sql, 'submissions')) {
                $moved = true;
                DB::table('conferences')->where('id', $conference->id)->update(['submission_deadline_at' => '2027-04-15 12:00:00']);
            }
        });
        $this->runJob();

        $this->assertTrue($moved);
        $this->assertTrue($this->exists($draft));
        $this->assertSame(0, ContentLog::count());
    }

    public function test_the_first_query_of_each_transaction_is_the_row_lock_and_no_conference_row_is_locked(): void
    {
        $conference = $this->conference(['end_date' => '2027-03-10']);
        $this->sub($conference, Submission::SUBMITTED);
        $this->sub($conference, Submission::SUBMITTED);
        $this->travelTo('2027-09-01 12:00:00');

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = strtolower($query->sql);
        });
        $starts = [];
        Event::listen(TransactionBeginning::class, function () use (&$queries, &$starts) {
            $starts[] = count($queries);
        });
        $this->runJob();

        $this->assertCount(2, $starts);
        foreach ($starts as $start) {
            $first = $queries[$start];
            $this->assertMatchesRegularExpression('/^select .* from [`"]submissions[`"] where [`"]submissions[`"]\.[`"]id[`"] = \?/', $first);
            if (DB::connection()->getDriverName() !== 'sqlite') {
                $this->assertStringContainsString('for update', $first);
            }
        }
        foreach ($queries as $sql) {
            if (preg_match('/from [`"]conferences[`"]/', $sql) === 1) {
                $this->assertStringNotContainsString('for update', $sql);
            }
        }
    }

    public function test_running_twice_deletes_nothing_more(): void
    {
        $this->sub($this->conference(['end_date' => '2027-03-10']), Submission::SUBMITTED);
        $this->travelTo('2027-09-01 12:00:00');

        $this->assertSame("Deleted 1 old submission(s).\n", $this->runJob());
        $this->assertSame("Deleted 0 old submission(s).\n", $this->runJob());
        $this->assertSame(1, ContentLog::count());
    }

    public function test_the_reference_counter_is_not_changed(): void
    {
        $conference = $this->conference(['end_date' => '2027-03-10']);
        $conference->forceFill(['submissions_next_number' => 7])->save();
        $this->sub($conference, Submission::SUBMITTED);

        $this->travelTo('2027-09-01 12:00:00');
        $this->runJob();

        $this->assertSame(7, (int) Conference::query()->findOrFail($conference->id)->submissions_next_number);
    }

    public function test_the_command_is_scheduled_daily(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(fn (ScheduledEvent $e) => str_contains((string) $e->command, 'ern:delete-old-submissions'));

        $this->assertCount(1, $events);
        $this->assertSame('0 0 * * *', $events->first()->expression);
    }

    /** R1-83: the 30 days after the deadline are for drafts only, whatever else happened to the submission. */
    public function test_nothing_but_a_draft_goes_30_days_after_the_deadline(): void
    {
        $conference = $this->conference(['submission_deadline_at' => '2027-03-01 12:00:00']);
        $draft = $this->sub($conference, Submission::DRAFT);
        $others = array_map(fn (string $status) => $this->sub($conference, $status), [Submission::SUBMITTED, Submission::REVISING, Submission::REVISED, Submission::ACCEPTED, Submission::REJECTED]);

        $this->travelTo('2027-04-15 12:00:00');
        $this->runJob();

        $this->assertFalse($this->exists($draft));
        foreach ($others as $other) {
            $this->assertTrue($this->exists($other), $other->status);
        }
    }
}
