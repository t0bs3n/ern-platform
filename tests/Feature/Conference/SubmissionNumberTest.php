<?php

namespace Tests\Feature\Conference;

use App\Conference\SubmissionLink;
use App\Conference\SubmissionNumber;
use App\Models\Conference;
use App\Models\Submission;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

/** R5-02: the reference number of a submission. A number is never given twice (decided by Tobi on 13 December 2026). */
class SubmissionNumberTest extends TestCase
{
    use RefreshDatabase;

    private function submit(Conference $conference): Submission
    {
        $submission = Submission::factory()->create(['conference_id' => $conference->id, 'status' => Submission::DRAFT, 'reference' => null]);
        SubmissionLink::issue($submission);
        DB::transaction(fn () => SubmissionNumber::assign($submission));

        return $submission->fresh();
    }

    public function test_numbers_count_from_001_per_conference(): void
    {
        $one = Conference::factory()->upcoming()->create(['name' => 'ERNC28']);
        $two = Conference::factory()->upcoming()->create(['name' => 'ernc29']);

        $this->assertSame('ERNC28-001', $this->submit($one)->reference);
        $this->assertSame('ERNC28-002', $this->submit($one)->reference);
        $this->assertSame('ERNC29-001', $this->submit($two)->reference);
        $this->assertSame('ERNC28-003', $this->submit($one)->reference);
        $this->assertSame(4, $one->fresh()->submissions_next_number);
    }

    public function test_the_number_after_999_is_1000(): void
    {
        $conference = Conference::factory()->upcoming()->create(['name' => 'ERNC28']);
        $conference->forceFill(['submissions_next_number' => 999])->save();

        $this->assertSame('ERNC28-999', $this->submit($conference)->reference);
        $this->assertSame('ERNC28-1000', $this->submit($conference)->reference);
    }

    public function test_a_number_is_never_given_twice_after_the_newest_submission_is_deleted(): void
    {
        $conference = Conference::factory()->upcoming()->create(['name' => 'ERNC28']);
        $this->submit($conference);
        $newest = $this->submit($conference);
        $this->assertSame('ERNC28-002', $newest->reference);

        $newest->delete();

        $this->assertSame('ERNC28-003', $this->submit($conference)->reference);
    }

    public function test_a_row_that_already_holds_the_next_number_is_skipped(): void
    {
        // As if a rival had saved ERNC28-001 at the same moment: the first save is refused, the second try takes the next number.
        $conference = Conference::factory()->upcoming()->create(['name' => 'ERNC28']);
        Submission::factory()->create(['conference_id' => $conference->id, 'reference' => 'ERNC28-001']);

        $submission = $this->submit($conference);

        $this->assertSame('ERNC28-002', $submission->reference);
        $this->assertSame(3, $conference->fresh()->submissions_next_number);
        $this->assertSame(['ERNC28-001', 'ERNC28-002'], Submission::orderBy('reference')->pluck('reference')->all());
    }

    public function test_a_second_clash_is_thrown_and_leaves_no_number_on_the_submission(): void
    {
        $conference = Conference::factory()->upcoming()->create(['name' => 'ERNC28']);
        Submission::factory()->create(['conference_id' => $conference->id, 'reference' => 'ERNC28-001']);
        Submission::factory()->create(['conference_id' => $conference->id, 'reference' => 'ERNC28-002']);
        $submission = Submission::factory()->create(['conference_id' => $conference->id, 'status' => Submission::DRAFT, 'reference' => null]);

        try {
            DB::transaction(fn () => SubmissionNumber::assign($submission));
            $this->fail('A second clash must be thrown.');
        } catch (UniqueConstraintViolationException) {
            $this->assertNull($submission->fresh()->reference);
            $this->assertNull($submission->reference);
            $this->assertSame(1, $conference->fresh()->submissions_next_number);
        }
    }

    public function test_a_submission_that_has_a_number_is_refused(): void
    {
        $submission = Submission::factory()->create(['reference' => 'ERNC28-007']);

        $this->expectException(LogicException::class);
        try {
            SubmissionNumber::assign($submission);
        } finally {
            $this->assertSame('ERNC28-007', $submission->fresh()->reference);
        }
    }

    public function test_the_conference_is_locked_before_the_first_insert(): void
    {
        $conference = Conference::factory()->upcoming()->create(['name' => 'ERNC28']);
        $submission = Submission::factory()->make(['conference_id' => $conference->id, 'status' => Submission::DRAFT, 'reference' => null]);

        DB::enableQueryLog();
        DB::transaction(function () use ($submission, $conference): void {
            SubmissionNumber::lockConference($conference->id);
            SubmissionLink::issue($submission);
            SubmissionNumber::assign($submission);
        });

        $queries = array_map(fn (array $q) => strtolower($q['query']), DB::getQueryLog());
        $lock = array_find_key($queries, fn (string $q) => str_starts_with($q, 'select') && str_contains($q, 'conferences'));
        $insert = array_find_key($queries, fn (string $q) => str_starts_with($q, 'insert into') && str_contains($q, 'submissions'));
        $this->assertNotNull($lock);
        $this->assertNotNull($insert);
        $this->assertLessThan($insert, $lock);
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->assertStringContainsString('for update', $queries[$lock]);
        }
    }

    public function test_a_number_longer_than_40_characters_is_refused(): void
    {
        $conference = Conference::factory()->upcoming()->create(['name' => str_repeat('N', 37)]);
        $submission = Submission::factory()->create(['conference_id' => $conference->id, 'status' => Submission::DRAFT, 'reference' => null]);

        $this->expectException(LogicException::class);
        try {
            SubmissionNumber::assign($submission);
        } finally {
            $this->assertSame(1, $conference->fresh()->submissions_next_number);
        }
    }

    public function test_the_conference_row_is_locked(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->markTestSkipped('SQLite has no row locks; this runs on the MySQL and MariaDB jobs.');
        }
        $conference = Conference::factory()->upcoming()->create(['name' => 'ERNC28']);

        DB::enableQueryLog();
        $this->submit($conference);

        $locking = array_filter(DB::getQueryLog(), fn (array $q) => str_contains(strtolower($q['query']), 'for update') && str_contains($q['query'], 'conferences'));
        $this->assertNotEmpty($locking);
    }

    public function test_a_draft_keeps_no_number(): void
    {
        $conference = Conference::factory()->upcoming()->create(['name' => 'ERNC28']);

        Submission::factory()->draft()->create(['conference_id' => $conference->id]);
        Submission::factory()->draft()->create(['conference_id' => $conference->id]);

        $this->assertSame([null, null], Submission::pluck('reference')->all());
        $this->assertSame(1, $conference->fresh()->submissions_next_number);
    }
}
