<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\LectureProposal;
use App\Models\ProposalFeedback;
use App\Models\SeriesLecture;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use App\Models\User;
use App\Teaching\ProposalDeleter;
use App\Teaching\ProposalWorkflow;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R3-18: "Delete this proposal", for spam. All people are invented. */
class ProposalDeleteTest extends TestCase
{
    use RefreshDatabase;

    private User $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->team = User::factory()->withRoles(Role::LectureTeam)->create();
        Storage::fake('local');
    }

    private function fresh(?User $user = null)
    {
        return $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs($user ?? $this->team);
    }

    private function destroy(LectureProposal $proposal, ?array $stamp = null, ?User $user = null)
    {
        $proposal = $proposal->fresh() ?? $proposal;

        return $this->fresh($user)->delete('/admin/teaching/proposals/'.$proposal->id, $stamp ?? ['at_step' => (string) $proposal->step, 'at_outcome' => (string) $proposal->outcome]);
    }

    /** Slides that the proposal names, as the platform stores them. */
    private function slides(LectureProposal $proposal, string $letter): string
    {
        $path = 'teaching/proposals/'.$proposal->id.'/slides-'.str_repeat($letter, 40).'.pdf';
        Storage::disk('local')->put($path, 'invented');
        $proposal->forceFill(['slides_path' => $path, 'slides_ext' => 'pdf'])->save();

        return $path;
    }

    public function test_a_spam_proposal_at_step_one_is_deleted_with_its_feedback_and_files(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 0]);
        $other = LectureProposal::factory()->create(['step' => 0]);
        ProposalFeedback::factory()->create(['lecture_proposal_id' => $proposal->id]);
        $keep = ProposalFeedback::factory()->create(['lecture_proposal_id' => $other->id]);
        $slides = $this->slides($proposal, 'a');
        $others = $this->slides($other, 'b');

        $this->destroy($proposal)->assertRedirect('/admin/teaching/proposals')->assertSessionHas('status', 'The proposal is deleted.');

        $this->assertNull(LectureProposal::find($proposal->id));
        $this->assertSame(0, ProposalFeedback::where('lecture_proposal_id', $proposal->id)->count());
        $this->assertNotNull($keep->fresh());
        $this->assertNotNull($other->fresh());
        Storage::disk('local')->assertMissing([$slides, dirname($slides)]);
        Storage::disk('local')->assertExists($others);
    }

    public function test_the_spam_delete_also_removes_from_speaker_from_the_unit_draft(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 1, 'outcome' => 'declined', 'outcome_at' => now()]);
        $unit = TeachingUnit::factory()->create([
            'lecture_proposal_id' => $proposal->id,
            'draft' => ['title' => 'A draft title', 'from_speaker' => ['reading' => 'INVENTED', 'questions' => null, 'activity' => null, 'accepted_at' => 1800000000]],
        ]);

        $this->destroy($proposal)->assertRedirect('/admin/teaching/proposals');

        $draft = $unit->fresh()->draft;
        $this->assertArrayNotHasKey('from_speaker', $draft);
        $this->assertSame('A draft title', $draft['title']);
        $this->assertNull($unit->fresh()->lecture_proposal_id);
    }

    public function test_declined_and_withdrawn_proposals_can_be_deleted(): void
    {
        foreach (['declined', 'withdrawn'] as $outcome) {
            $proposal = LectureProposal::factory()->create(['step' => 3, 'outcome' => $outcome, 'outcome_at' => now()]);
            $this->destroy($proposal)->assertSessionHas('status', 'The proposal is deleted.');
            $this->assertNull(LectureProposal::find($proposal->id));
        }
    }

    /** @return array<string, array{int, ?string}> */
    public static function refused(): array
    {
        $cases = [];
        foreach (range(1, 7) as $step) {
            $cases["step $step"] = [$step, null];
        }

        return $cases + ['needs changes' => [0, 'needs_changes'], 'deferred' => [2, 'deferred'], 'canceled' => [3, 'canceled']];
    }

    #[DataProvider('refused')]
    public function test_other_steps_and_outcomes_are_refused_and_nothing_changes(int $step, ?string $outcome): void
    {
        $proposal = LectureProposal::factory()->create(['step' => $step, 'outcome' => $outcome, 'outcome_at' => $outcome ? now() : null]);
        $slides = $this->slides($proposal, 'a');

        $this->destroy($proposal)->assertRedirect('/admin/teaching/proposals/'.$proposal->id)
            ->assertSessionHasErrors(['proposal' => 'This proposal cannot be deleted at this step.']);
        $this->fresh()->get('/admin/teaching/proposals/'.$proposal->id.'/delete')->assertRedirect('/admin/teaching/proposals/'.$proposal->id)
            ->assertSessionHasErrors(['proposal' => 'This proposal cannot be deleted at this step.']);

        $this->assertNotNull($proposal->fresh());
        $this->assertSame(0, TeachingLog::count());
        // Files are removed only after a commit: a refusal keeps them.
        Storage::disk('local')->assertExists($slides);
    }

    public function test_the_delete_link_shows_only_when_allowed(): void
    {
        $spam = LectureProposal::factory()->create(['step' => 0]);
        $running = LectureProposal::factory()->create(['step' => 2]);
        $declined = LectureProposal::factory()->create(['step' => 2, 'outcome' => 'declined', 'outcome_at' => now()]);
        $needs = LectureProposal::factory()->create(['step' => 0, 'outcome' => 'needs_changes', 'outcome_at' => now()]);

        $this->actingAs($this->team)->get('/admin/teaching/proposals/'.$spam->id)->assertSee('Delete this proposal')
            ->assertSee('href="'.url('/admin/teaching/proposals/'.$spam->id.'/delete').'"', false);
        $this->actingAs($this->team)->get('/admin/teaching/proposals/'.$declined->id)->assertSee('Delete this proposal');
        foreach ([$running, $needs] as $proposal) {
            $this->actingAs($this->team)->get('/admin/teaching/proposals/'.$proposal->id)->assertDontSee('Delete this proposal')->assertDontSee('/delete');
        }
    }

    public function test_the_confirmation_page_text_and_escaping(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 0, 'title' => '<script>alert(1)</script> Spam', 'name' => '<b>Spammer</b>']);

        $this->fresh()->get('/admin/teaching/proposals/'.$proposal->id.'/delete')->assertOk()
            ->assertSee('Delete this proposal?')
            ->assertSee('Use this for spam. The proposal, its feedback and its files are deleted. This cannot be undone.')
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt; Spam', false)->assertSee('by &lt;b&gt;Spammer&lt;/b&gt;', false)
            ->assertDontSee('<script>alert(1)', false)->assertDontSee('<b>Spammer</b>', false)
            ->assertDontSee('points to this proposal')
            ->assertSee('Cancel')->assertSee('name="at_step"', false);
    }

    public function test_the_linked_lecture_and_unit_stay_and_the_public_copy_is_unchanged(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 3, 'outcome' => 'withdrawn', 'outcome_at' => now()]);
        // A lecture that has taken place keeps its public copy (R3-21). A lecture ahead is cleared: ProgramPublicClearTest.
        $lecture = SeriesLecture::factory()->withPublicSpeaker()->create(['starts_at' => now()->subDays(10)]);
        $lecture->forceFill(['proposal_id' => $proposal->id, 'public_proposal_id' => $proposal->id])->save();
        $unit = TeachingUnit::factory()->create();
        $unit->forceFill(['lecture_proposal_id' => $proposal->id])->save();
        $publicSpeaker = $lecture->fresh()->public_speaker;

        $this->fresh()->get('/admin/teaching/proposals/'.$proposal->id.'/delete')
            ->assertSee('A lecture date or a teaching unit points to this proposal. They stay, without the link.');
        $this->destroy($proposal)->assertSessionHas('status');

        $this->assertNull($lecture->fresh()->proposal_id);
        $this->assertNull($lecture->fresh()->public_proposal_id);
        $this->assertSame($publicSpeaker, $lecture->fresh()->public_speaker);
        $this->assertNull($unit->fresh()->lecture_proposal_id);
        $this->assertNotNull($unit->fresh());
    }

    public function test_a_stale_page_is_refused(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 0]);

        // The page showed step 0 without an outcome. Meanwhile the proposal was moved to step 2 (so deleting is not allowed anyway) ...
        $proposal->forceFill(['step' => 2])->save();
        $this->destroy($proposal, ['at_step' => '0', 'at_outcome' => ''])->assertSessionHasErrors(['proposal' => ProposalWorkflow::STALE]);
        $this->assertNotNull($proposal->fresh());

        // ... or declined after the page showed a withdrawn proposal that was reopened.
        $other = LectureProposal::factory()->create(['step' => 0, 'outcome' => 'declined', 'outcome_at' => now()]);
        $this->destroy($other, ['at_step' => '0', 'at_outcome' => 'withdrawn'])->assertSessionHasErrors(['proposal' => ProposalWorkflow::STALE]);
        $this->destroy($other, ['at_step' => '0'])->assertSessionHasErrors('proposal');
        $this->destroy($other, ['at_step' => ['0'], 'at_outcome' => ''])->assertSessionHasErrors(['proposal' => ProposalWorkflow::STALE]);
        $this->assertNotNull($other->fresh());
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_the_log_line_is_proposal_deleted_with_the_id_only(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 0, 'title' => 'A secret invented title', 'email' => 'spam@example.test']);

        $this->destroy($proposal);

        $line = TeachingLog::firstOrFail();
        $this->assertSame(1, TeachingLog::count());
        $this->assertSame('proposal_deleted', $line->action);
        $this->assertSame($this->team->id, (int) $line->actor_id);
        $this->assertSame($proposal->id, (int) $line->lecture_proposal_id);
        $this->assertNull($line->detail);
    }

    public function test_no_title_name_or_address_in_the_log_files_or_the_flash(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 0, 'title' => 'A secret invented title', 'name' => 'Zora Spammer', 'email' => 'spam@example.test']);
        Log::spy();

        $response = $this->destroy($proposal)->assertSessionHas('status', 'The proposal is deleted.');

        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('info');
        $flash = json_encode(session()->all());
        foreach (['secret invented', 'Zora', 'spam@'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $flash);
            $this->assertStringNotContainsString($forbidden, json_encode(TeachingLog::all()->toArray()));
        }
        $response->assertRedirect('/admin/teaching/proposals');
    }

    public function test_the_delete_page_and_the_deletion_ask_for_the_password_when_the_check_is_older_than_15_minutes(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 0]);
        $old = fn () => $this->withSession(['auth.password_confirmed_at' => now()->subMinutes(16)->unix()])->actingAs($this->team);

        $old()->get('/admin/teaching/proposals/'.$proposal->id.'/delete')->assertRedirect('/members/confirm-password');
        $old()->delete('/admin/teaching/proposals/'.$proposal->id, ['at_step' => '0', 'at_outcome' => ''])->assertRedirect('/members/confirm-password');
        $this->actingAs($this->team)->delete('/admin/teaching/proposals/'.$proposal->id, ['at_step' => '0', 'at_outcome' => ''])->assertRedirect('/members/confirm-password');

        $this->assertNotNull($proposal->fresh());
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_within_15_minutes_no_password_is_asked(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 0]);

        $this->withSession(['auth.password_confirmed_at' => now()->subMinutes(14)->unix()])->actingAs($this->team)
            ->get('/admin/teaching/proposals/'.$proposal->id.'/delete')->assertOk();
        $this->withSession(['auth.password_confirmed_at' => now()->subMinutes(14)->unix()])->actingAs($this->team)
            ->delete('/admin/teaching/proposals/'.$proposal->id, ['at_step' => '0', 'at_outcome' => ''])->assertRedirect('/admin/teaching/proposals');
        $this->assertNull($proposal->fresh());
    }

    public function test_an_unknown_proposal_gives_404(): void
    {
        $this->fresh()->get('/admin/teaching/proposals/999999/delete')->assertNotFound();
        $this->fresh()->delete('/admin/teaching/proposals/999999', ['at_step' => '0', 'at_outcome' => ''])->assertNotFound();
    }

    public function test_the_rows_of_other_proposals_are_untouched(): void
    {
        $gone = LectureProposal::factory()->create(['step' => 0]);
        LectureProposal::factory()->count(2)->create(['step' => 0]);

        $this->destroy($gone);

        $this->assertSame(2, DB::table('lecture_proposals')->count());
    }

    public function test_the_slides_are_deleted_only_after_the_commit(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 0]);
        $slides = $this->slides($proposal, 'a');
        // The log line is written after the row delete, inside the transaction: if it fails, everything rolls back.
        TeachingLog::creating(function (): void {
            throw new \RuntimeException('The log line failed.');
        });

        try {
            ProposalDeleter::delete($proposal->id, (string) $proposal->step, (string) $proposal->outcome, $this->team->id);
            $this->fail('The deletion should have failed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('The log line failed.', $e->getMessage());
        }

        $this->assertNotNull($proposal->fresh());
        Storage::disk('local')->assertExists($slides);
    }

    public function test_slides_that_no_proposal_names_are_deleted_after_60_days(): void
    {
        Storage::fake('local');
        $disk = Storage::disk('local');
        $proposal = LectureProposal::factory()->create();
        $path = fn (int $id, string $letter) => 'teaching/proposals/'.$id.'/slides-'.str_repeat($letter, 40).'.pdf';
        $age = function (string $file, int $days) use ($disk): void {
            $disk->put($file, 'x');
            touch($disk->path($file), now()->subDays($days)->getTimestamp());
        };
        $used = $path($proposal->id, 'a');
        $proposal->forceFill(['slides_path' => $used, 'slides_ext' => 'pdf'])->save();
        $age($used, 400); // in use, however old
        $sameNumber = $path($proposal->id, 'b'); // of an earlier proposal with this number
        $age($sameNumber, 61);
        $gone = $path($proposal->id + 1, 'c');
        $age($gone, 61);
        $young = $path($proposal->id + 2, 'd'); // a restore may still be undone
        $age($young, 59);
        // The same for teaching units, which name slides also in their draft (R1-92).
        $unitPath = fn (int $id, string $letter) => 'teaching/units/'.$id.'/slides-'.str_repeat($letter, 40).'.pdf';
        $unit = TeachingUnit::factory()->create();
        $published = $unitPath($unit->id, 'e');
        $draft = $unitPath($unit->id, 'f');
        $unit->forceFill(['slides_path' => $published, 'slides_ext' => 'pdf', 'draft' => ['slides_path' => $draft, 'slides_ext' => 'pdf']])->save();
        $age($published, 400);
        $age($draft, 400);
        $unitOld = $unitPath($unit->id, 'g');
        $age($unitOld, 61);
        $unitGone = $unitPath($unit->id + 1, 'h');
        $age($unitGone, 61);
        $unitYoung = $unitPath($unit->id + 2, 'i');
        $age($unitYoung, 59);
        $age('teaching/proposals/readme.txt', 400);

        Artisan::call('down');
        try {
            $this->artisan('ern:delete-leftover-slides')->expectsOutput('Deleted 0 slides file(s) that nothing uses.')->assertSuccessful();
        } finally {
            Artisan::call('up');
        }
        $disk->assertExists($gone);

        $this->artisan('ern:delete-leftover-slides')->expectsOutput('Deleted 4 slides file(s) that nothing uses.')->assertSuccessful();

        $disk->assertMissing([$sameNumber, $gone, dirname($gone), $unitOld, $unitGone, dirname($unitGone)]);
        $disk->assertExists([$used, $young, $published, $draft, $unitYoung, 'teaching/proposals/readme.txt']);
        $this->assertTrue(collect(app(Schedule::class)->events())->contains(fn ($event) => str_contains((string) $event->command, 'ern:delete-leftover-slides')));
    }

    /** R1-92: after a restore the folder can hold later slides. The safety copy still names them, so they stay for the nightly job. */
    public function test_a_deletion_by_hand_takes_only_the_slides_that_the_proposal_names(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 0]);
        $other = LectureProposal::factory()->create(['step' => 0]);
        $own = $this->slides($proposal, 'a');
        $later = 'teaching/proposals/'.$proposal->id.'/slides-'.str_repeat('b', 40).'.pdf';
        Storage::disk('local')->put($later, 'later slides');

        $this->destroy($proposal)->assertRedirect('/admin/teaching/proposals');

        Storage::disk('local')->assertMissing($own);
        $this->assertSame('later slides', Storage::disk('local')->get($later));

        // A row that names the slides of another proposal, or none, takes nothing.
        $others = $this->slides($other, 'c');
        foreach ([$others, null] as $path) {
            $spam = LectureProposal::factory()->create(['step' => 0, 'slides_path' => $path]);
            $this->destroy($spam)->assertRedirect('/admin/teaching/proposals');
            Storage::disk('local')->assertExists([$others, $later]);
        }
    }

    /** R1-92: after a total loss the files can be back before the database is. */
    public function test_without_a_single_account_no_slides_are_deleted(): void
    {
        $path = 'teaching/proposals/7/slides-'.str_repeat('a', 40).'.pdf';
        Storage::disk('local')->put($path, 'x');
        touch(Storage::disk('local')->path($path), now()->subDays(400)->getTimestamp());
        User::query()->delete();
        $this->artisan('ern:delete-leftover-slides')->expectsOutput('Deleted 0 slides file(s) that nothing uses.')->assertSuccessful();
        Storage::disk('local')->assertExists($path);

        User::factory()->create();
        $this->artisan('ern:delete-leftover-slides')->expectsOutput('Deleted 1 slides file(s) that nothing uses.')->assertSuccessful();
        Storage::disk('local')->assertMissing($path);
    }
}
