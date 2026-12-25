<?php

namespace Tests\Feature\Teaching;

use App\Models\LectureProposal;
use App\Models\ProposalFeedback;
use App\Models\SeriesLecture;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use App\Teaching\MaterialsAcceptance;
use App\Teaching\ProposalLink;
use App\Teaching\WithheldTalks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R3-26: old proposals are deleted by the rules of question 4. All people and texts are invented. */
class DeleteOldProposalsTest extends TestCase
{
    use RefreshDatabase;

    private const NOW = '2027-12-08 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function make(array $attrs): LectureProposal
    {
        return LectureProposal::factory()->create($attrs);
    }

    private function run_(): void
    {
        $this->artisan('ern:delete-old-proposals')->assertSuccessful();
    }

    private function gone(LectureProposal $p): bool
    {
        return LectureProposal::query()->whereKey($p->id)->doesntExist();
    }

    /** @return array<string, array{string}> */
    public static function shortOutcomes(): array
    {
        return ['withdrawn' => ['withdrawn'], 'declined' => ['declined'], 'canceled' => ['canceled']];
    }

    #[DataProvider('shortOutcomes')]
    public function test_withdrawn_declined_and_canceled_are_kept_on_day_89_and_deleted_on_day_91(string $outcome): void
    {
        $step = $outcome === 'canceled' ? 3 : 1;
        $keep = $this->make(['step' => $step, 'outcome' => $outcome, 'outcome_at' => Carbon::now()->subDays(89)]);
        $edge = $this->make(['step' => $step, 'outcome' => $outcome, 'outcome_at' => Carbon::now()->subDays(90)]);
        $go = $this->make(['step' => $step, 'outcome' => $outcome, 'outcome_at' => Carbon::now()->subDays(91)]);

        $this->run_();

        $this->assertFalse($this->gone($keep));
        $this->assertTrue($this->gone($edge));
        $this->assertTrue($this->gone($go));
    }

    public function test_deferred_is_kept_the_day_before_18_months_and_deleted_the_day_after(): void
    {
        $limit = Carbon::now()->subMonthsNoOverflow(18);
        $keep = $this->make(['step' => 1, 'outcome' => 'deferred', 'outcome_at' => $limit->copy()->addDay()]);
        $go = $this->make(['step' => 1, 'outcome' => 'deferred', 'outcome_at' => $limit->copy()->subDay()]);

        $this->run_();

        $this->assertFalse($this->gone($keep));
        $this->assertTrue($this->gone($go));
    }

    /** @return array<string, array{int, bool}> step, with an old lecture */
    public static function oldClocks(): array
    {
        return ['selected' => [2, false], 'scheduled without a lecture' => [3, false], 'scheduled with an old lecture' => [3, true]];
    }

    /** R1-85: with an outcome only the time of the outcome counts, however long ago the step or the lecture was. */
    #[DataProvider('oldClocks')]
    public function test_a_fresh_outcome_keeps_a_proposal_with_an_old_step(int $step, bool $lecture): void
    {
        $old = Carbon::now()->subYears(3);
        $rows = [];
        foreach (['withdrawn', 'declined', 'canceled', 'deferred', 'needs_changes', null] as $outcome) {
            $row = $this->make(['step' => $step, 'step_changed_at' => $old, 'outcome' => $outcome, 'outcome_at' => $outcome === null ? null : Carbon::now()->subDays(30)]);
            if ($lecture) {
                SeriesLecture::factory()->create(['starts_at' => $old, 'proposal_id' => $row->id]);
            }
            $rows[$outcome ?? 'none'] = $row;
        }

        $this->run_();

        // Without an outcome the same proposal goes, so the old clock is real.
        $this->assertSame(['none'], array_keys(array_filter($rows, fn (LectureProposal $row): bool => $this->gone($row))));
    }

    public function test_a_reopened_deferred_proposal_is_not_deleted_the_next_day(): void
    {
        $old = $this->make(['step' => 1, 'outcome' => 'deferred', 'outcome_at' => Carbon::now()->subMonthsNoOverflow(18)->subDays(5), 'step_changed_at' => Carbon::now()->subYears(3)]);
        $old->forceFill(['outcome' => null, 'outcome_at' => null])->save();

        $this->run_();

        $this->assertFalse($this->gone($old));
        $this->assertSame(self::NOW, $old->fresh()->step_changed_at->format('Y-m-d H:i:s'));
    }

    /** @return array<string, array{int}> */
    public static function earlySteps(): array
    {
        return ['proposed' => [0], 'under review' => [1], 'selected' => [2]];
    }

    #[DataProvider('earlySteps')]
    public function test_proposed_under_review_and_selected_unchanged_are_kept_the_day_before_12_months_and_deleted_the_day_after(int $step): void
    {
        $limit = Carbon::now()->subMonthsNoOverflow(12);
        $keep = $this->make(['step' => $step, 'step_changed_at' => $limit->copy()->addDay()]);
        $go = $this->make(['step' => $step, 'step_changed_at' => $limit->copy()->subDay()]);

        $this->run_();

        $this->assertFalse($this->gone($keep));
        $this->assertTrue($this->gone($go));
    }

    public function test_needs_changes_never_revised_is_kept_the_day_before_12_months_after_the_outcome_and_deleted_the_day_after(): void
    {
        $limit = Carbon::now()->subMonthsNoOverflow(12);
        $keep = $this->make(['step' => 1, 'outcome' => 'needs_changes', 'outcome_at' => $limit->copy()->addDay()]);
        $go = $this->make(['step' => 1, 'outcome' => 'needs_changes', 'outcome_at' => $limit->copy()->subDay()]);

        $this->run_();

        $this->assertFalse($this->gone($keep));
        $this->assertTrue($this->gone($go));
    }

    public function test_a_revised_proposal_counts_from_the_revision(): void
    {
        $p = $this->make(['step' => 1, 'outcome' => 'needs_changes', 'outcome_at' => Carbon::now()->subMonthsNoOverflow(12)->subMonth(), 'step_changed_at' => Carbon::now()->subYears(2)]);
        $p->forceFill(['outcome' => null, 'outcome_at' => null, 'step' => 1])->save();

        $this->run_();

        $this->assertFalse($this->gone($p));
    }

    public function test_a_scheduled_proposal_is_kept_the_day_before_12_months_after_its_lecture_and_deleted_the_day_after(): void
    {
        $limit = Carbon::now()->subMonthsNoOverflow(12);
        $keep = $this->make(['step' => 5, 'step_changed_at' => Carbon::now()->subYears(5)]);
        $go = $this->make(['step' => 5, 'step_changed_at' => Carbon::now()->subYears(5)]);
        SeriesLecture::factory()->create(['proposal_id' => $keep->id, 'number' => 1, 'starts_at' => $limit->copy()->addDay()]);
        SeriesLecture::factory()->create(['proposal_id' => $go->id, 'number' => 2, 'starts_at' => $limit->copy()->subDay()]);

        $this->run_();

        $this->assertFalse($this->gone($keep));
        $this->assertTrue($this->gone($go));
    }

    public function test_a_scheduled_proposal_whose_lecture_lies_ahead_stays_however_old(): void
    {
        $p = $this->make(['step' => 3, 'step_changed_at' => Carbon::now()->subYears(5)]);
        SeriesLecture::factory()->create(['proposal_id' => $p->id, 'number' => 1, 'starts_at' => Carbon::now()->addMonths(2)]);

        $this->run_();

        $this->assertFalse($this->gone($p));
    }

    public function test_a_scheduled_proposal_without_a_lecture_is_kept_the_day_before_12_months_unchanged_and_deleted_the_day_after(): void
    {
        $limit = Carbon::now()->subMonthsNoOverflow(12);
        $keep = $this->make(['step' => 4, 'step_changed_at' => $limit->copy()->addDay()]);
        $go = $this->make(['step' => 4, 'step_changed_at' => $limit->copy()->subDay()]);

        $this->run_();

        $this->assertFalse($this->gone($keep));
        $this->assertTrue($this->gone($go));
    }

    public function test_the_limits_are_exact_for_the_18_and_12_month_rules(): void
    {
        $now = Carbon::now();
        $deferredOn = $this->make(['step' => 1, 'outcome' => 'deferred', 'outcome_at' => $now->copy()->subMonthsNoOverflow(18)]);
        $deferredAfter = $this->make(['step' => 1, 'outcome' => 'deferred', 'outcome_at' => $now->copy()->subMonthsNoOverflow(18)->addSecond()]);
        $changesOn = $this->make(['step' => 1, 'outcome' => 'needs_changes', 'outcome_at' => $now->copy()->subMonthsNoOverflow(12)]);
        $changesAfter = $this->make(['step' => 1, 'outcome' => 'needs_changes', 'outcome_at' => $now->copy()->subMonthsNoOverflow(12)->addSecond()]);

        $this->run_();

        $this->assertTrue($this->gone($deferredOn));
        $this->assertFalse($this->gone($deferredAfter));
        $this->assertTrue($this->gone($changesOn));
        $this->assertFalse($this->gone($changesAfter));
    }

    public function test_a_month_end_does_not_overflow_into_the_next_month(): void
    {
        // 29 February 2028 minus 12 months is 28 February 2027 (not 1 March).
        Carbon::setTestNow(Carbon::parse('2028-02-29 12:00:00', 'UTC'));
        $changesOn = $this->make(['step' => 1, 'outcome' => 'needs_changes', 'outcome_at' => '2027-02-28 12:00:00']);
        $changesKept = $this->make(['step' => 1, 'outcome' => 'needs_changes', 'outcome_at' => '2027-02-28 12:00:01']);

        $this->run_();

        $this->assertTrue($this->gone($changesOn));
        $this->assertFalse($this->gone($changesKept));
    }

    public function test_the_18_month_limit_does_not_overflow_either(): void
    {
        // 31 March 2028 minus 18 months is 30 September 2026 (not 1 October), because September has 30 days.
        Carbon::setTestNow(Carbon::parse('2028-03-31 12:00:00', 'UTC'));
        $deferredOn = $this->make(['step' => 1, 'outcome' => 'deferred', 'outcome_at' => '2026-09-30 12:00:00']);
        $deferredKept = $this->make(['step' => 1, 'outcome' => 'deferred', 'outcome_at' => '2026-09-30 12:00:01']);

        $this->run_();

        $this->assertTrue($this->gone($deferredOn));
        $this->assertFalse($this->gone($deferredKept));
    }

    public function test_a_step_4_proposal_with_an_old_clock_but_recent_activity_stays(): void
    {
        $old = Carbon::now()->subYears(2);
        $recent = Carbon::now()->subDays(10);
        $kept = [];
        foreach (['permissions_at', 'permission_withdrawn_at', 'slides_uploaded_at', 'materials_changed_at', 'materials_sent_at', 'materials_accepted_at'] as $column) {
            $kept[] = $this->make(['step' => 4, 'step_changed_at' => $old, $column => $recent]);
        }
        $plain = $this->make(['step' => 4, 'step_changed_at' => $old, 'permissions_at' => $old]);
        $bare = $this->make(['step' => 4, 'step_changed_at' => $old]);

        $this->run_();

        foreach ($kept as $p) {
            $this->assertFalse($this->gone($p));
        }
        $this->assertTrue($this->gone($plain));
        $this->assertTrue($this->gone($bare));
    }

    public function test_a_step_4_proposal_with_an_old_clock_that_a_teaching_unit_links_to_stays(): void
    {
        $linked = $this->make(['step' => 4, 'step_changed_at' => Carbon::now()->subYears(2)]);
        $plain = $this->make(['step' => 4, 'step_changed_at' => Carbon::now()->subYears(2)]);
        TeachingUnit::factory()->recordingOnly()->create(['lecture_proposal_id' => $linked->id]);

        $this->run_();

        $this->assertFalse($this->gone($linked));
        $this->assertTrue($this->gone($plain));
    }

    public function test_a_proposal_stepped_back_below_scheduled_but_named_on_a_published_lecture_ahead_stays(): void
    {
        $p = $this->make(['step' => 2, 'step_changed_at' => Carbon::now()->subYears(2)]);
        $lonely = $this->make(['step' => 2, 'step_changed_at' => Carbon::now()->subYears(2)]);
        $lecture = SeriesLecture::factory()->withPublicSpeaker()->create(['public_proposal_id' => $p->id, 'number' => 1, 'starts_at' => Carbon::now()->addMonths(2)]);

        $this->run_();

        $this->assertFalse($this->gone($p));
        $this->assertNotNull($lecture->fresh()->public_speaker);
        $this->assertTrue($this->gone($lonely));
    }

    public function test_a_proposal_named_on_a_published_lecture_ahead_stays_without_a_draft_date(): void
    {
        $p = $this->make(['step' => 4, 'step_changed_at' => Carbon::now()->subYears(2)]);
        $lonely = $this->make(['step' => 4, 'step_changed_at' => Carbon::now()->subYears(2)]);
        $lecture = SeriesLecture::factory()->withPublicSpeaker()->create(['public_proposal_id' => $p->id, 'number' => 1, 'starts_at' => Carbon::now()->addMonths(2)]);

        $this->run_();

        $this->assertFalse($this->gone($p));
        $this->assertNotNull($lecture->fresh()->public_speaker);
        $this->assertSame($p->id, (int) $lecture->fresh()->public_proposal_id);
        $this->assertTrue($this->gone($lonely));
    }

    public function test_open_proposals_stay(): void
    {
        $kept = [];
        foreach (range(0, 7) as $step) {
            $kept[] = $this->make(['step' => $step]);
        }
        $kept[] = $this->make(['step' => 1, 'outcome' => 'withdrawn', 'outcome_at' => Carbon::now()->subDay()]);

        $this->run_();

        foreach ($kept as $p) {
            $this->assertFalse($this->gone($p));
        }
    }

    public function test_a_renewed_link_or_changed_contact_does_not_restart_the_clock(): void
    {
        $p = $this->make(['step' => 1, 'step_changed_at' => Carbon::now()->subMonthsNoOverflow(12)->subDay()]);
        $p->forceFill(['token_hash' => hash('sha256', 'new'), 'email' => 'changed@example.test'])->save();

        $this->run_();

        $this->assertTrue($this->gone($p));
    }

    public function test_feedback_and_the_proposal_folder_are_deleted(): void
    {
        $p = $this->make(['step' => 1, 'outcome' => 'declined', 'outcome_at' => Carbon::now()->subDays(100)]);
        $other = $this->make(['step' => 1]);
        ProposalFeedback::factory()->create(['lecture_proposal_id' => $p->id]);
        $keep = ProposalFeedback::factory()->create(['lecture_proposal_id' => $other->id]);
        $slides = 'teaching/proposals/'.$p->id.'/slides-'.str_repeat('a', 40).'.pdf';
        $p->forceFill(['slides_path' => $slides])->save();
        Storage::disk('local')->put($slides, 'invented');
        Storage::disk('local')->put('teaching/proposals/'.$other->id.'/invented-slides.pdf', 'invented');

        $this->run_();

        $this->assertSame(0, ProposalFeedback::where('lecture_proposal_id', $p->id)->count());
        $this->assertNotNull($keep->fresh());
        Storage::disk('local')->assertMissing('teaching/proposals/'.$p->id);
        Storage::disk('local')->assertExists('teaching/proposals/'.$other->id.'/invented-slides.pdf');
    }

    public function test_the_linked_unit_is_unchanged_except_from_speaker(): void
    {
        $p = $this->make(['step' => 6, 'outcome' => 'canceled', 'outcome_at' => Carbon::now()->subDays(120)]);
        $unit = TeachingUnit::factory()->recordingOnly()->create([
            'lecture_proposal_id' => $p->id, 'permission_recording' => true, 'permission_slides_share' => true,
            'permissions_source' => 'online', 'permissions_at' => '2027-01-02 10:00:00', 'permissions_text_version' => 'v1',
            'permission_withdrawn_at' => '2027-02-01 10:00:00', 'slides_path' => 'teaching/units/1/slides.pdf',
            'draft' => ['title' => 'A draft title', MaterialsAcceptance::DRAFT_KEY => ['reading' => 'INVENTED', 'questions' => null, 'activity' => null, 'accepted_at' => 1800000000]],
            'draft_saved_at' => '2027-03-01 10:00:00',
        ]);
        $before = (array) DB::table('teaching_units')->find($unit->id);

        $this->run_();

        $after = (array) DB::table('teaching_units')->find($unit->id);
        $this->assertNull($after['lecture_proposal_id']);
        $draft = json_decode($after['draft'], true);
        $this->assertArrayNotHasKey(MaterialsAcceptance::DRAFT_KEY, $draft);
        $this->assertSame('A draft title', $draft['title']);
        foreach (['title', 'speaker_line', 'status', 'permission_recording', 'permission_slides_share', 'permissions_source', 'permissions_at', 'permissions_text_version', 'permission_withdrawn_at', 'slides_path', 'draft_saved_at', 'draft_saved_by'] as $column) {
            $this->assertEquals($before[$column], $after[$column], $column);
        }
    }

    public function test_a_past_lecture_keeps_its_public_copy_and_a_lecture_ahead_is_cleared(): void
    {
        $p = $this->make(['step' => 1, 'outcome' => 'declined', 'outcome_at' => Carbon::now()->subDays(100)]);
        $past = SeriesLecture::factory()->withPublicSpeaker()->create(['public_proposal_id' => $p->id, 'number' => 1, 'starts_at' => Carbon::now()->subDays(60)]);
        $ahead = SeriesLecture::factory()->withPublicSpeaker()->create(['public_proposal_id' => $p->id, 'number' => 2, 'starts_at' => Carbon::now()->addDays(60)]);

        $this->run_();

        $this->assertNotNull($past->fresh()->public_speaker);
        $this->assertNotNull($past->fresh()->public_title);
        $this->assertNull($ahead->fresh()->public_speaker);
        $this->assertNull($ahead->fresh()->public_title);
        $this->assertNull($ahead->fresh()->public_description);
    }

    public function test_the_private_link_answers_404_afterwards(): void
    {
        $p = $this->make(['step' => 1, 'outcome' => 'declined', 'outcome_at' => Carbon::now()->subDays(100)]);
        $token = ProposalLink::issue($p);
        $this->get('/teaching/my-lectures/'.$token)->assertOk();

        $this->run_();

        $this->get('/teaching/my-lectures/'.$token)->assertNotFound();
    }

    public function test_one_deleted_by_rule_line_with_the_count_only(): void
    {
        foreach (range(1, 3) as $i) {
            $this->make(['step' => 1, 'outcome' => 'withdrawn', 'outcome_at' => Carbon::now()->subDays(100)]);
        }

        $this->run_();

        $lines = TeachingLog::query()->where('action', TeachingLog::DELETED_BY_RULE)->get();
        $this->assertCount(1, $lines);
        $this->assertSame('3', $lines[0]->detail);
        $this->assertNull($lines[0]->actor_id);
        $this->assertNull($lines[0]->lecture_proposal_id);
        $this->assertNull($lines[0]->teaching_unit_id);
    }

    public function test_no_log_line_when_nothing_is_due(): void
    {
        $this->make(['step' => 1]);

        $this->artisan('ern:delete-old-proposals')->expectsOutput('Deleted 0 old proposal(s).')->assertSuccessful();

        $this->assertSame(0, TeachingLog::query()->where('action', TeachingLog::DELETED_BY_RULE)->count());
    }

    public function test_the_output_holds_counts_only(): void
    {
        $p = $this->make(['step' => 1, 'outcome' => 'declined', 'outcome_at' => Carbon::now()->subDays(100), 'id' => 987654, 'name' => 'Quentin Invented', 'email' => 'quentin@example.test', 'title' => 'An invented secret title']);

        $this->artisan('ern:delete-old-proposals')
            ->doesntExpectOutputToContain('Quentin')
            ->doesntExpectOutputToContain('quentin@example.test')
            ->doesntExpectOutputToContain('secret title')
            ->doesntExpectOutputToContain((string) $p->id)
            ->assertSuccessful();

        $this->assertTrue($this->gone($p));
    }

    public function test_a_failure_on_one_proposal_keeps_it_deletes_the_others_and_logs_the_class_only(): void
    {
        Log::spy();
        $bad = $this->make(['step' => 1, 'outcome' => 'declined', 'outcome_at' => Carbon::now()->subDays(100)]);
        $good = $this->make(['step' => 1, 'outcome' => 'declined', 'outcome_at' => Carbon::now()->subDays(100)]);
        // A unit with a withheld title, written past the model: saving its draft throws.
        $unit = TeachingUnit::factory()->create(['lecture_proposal_id' => $bad->id]);
        DB::table('teaching_units')->where('id', $unit->id)->update([
            'title' => WithheldTalks::TITLES[0],
            'draft' => json_encode(['title' => 'Invented', MaterialsAcceptance::DRAFT_KEY => ['accepted_at' => 1]]),
        ]);

        $this->artisan('ern:delete-old-proposals')
            ->expectsOutput('Deleted 1 old proposal(s).')
            ->expectsOutput('1 proposal(s) could not be deleted. The technical log names the error.')
            ->assertFailed();

        $this->assertFalse($this->gone($bad));
        $this->assertTrue($this->gone($good));
        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message, $context) => $message === 'Deleting an old proposal failed.'
            && $context === ['proposal' => $bad->id, 'error' => 'WithheldTalkException']);
    }

    public function test_running_twice_deletes_nothing_more(): void
    {
        $this->make(['step' => 1, 'outcome' => 'declined', 'outcome_at' => Carbon::now()->subDays(100)]);
        $this->run_();

        $this->artisan('ern:delete-old-proposals')->expectsOutput('Deleted 0 old proposal(s).')->assertSuccessful();

        $this->assertSame(1, TeachingLog::query()->where('action', TeachingLog::DELETED_BY_RULE)->count());
    }

    public function test_the_command_is_scheduled_daily(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command ?? '', 'ern:delete-old-proposals'));

        $this->assertNotNull($event);
        $this->assertSame('0 0 * * *', $event->expression);
    }
}
