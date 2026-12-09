<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\LectureProposal;
use App\Models\LectureSeries;
use App\Models\SeriesLecture;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use App\Models\User;
use App\Teaching\ProposalContact;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** R3-18 and R3-24: the new actions need the CSRF token. All people are invented. */
class ProposalCsrfTest extends TestCase
{
    use MakesMyLectures;
    use RefreshDatabase;

    private User $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->team = User::factory()->withRoles(Role::LectureTeam)->create();
        Mail::fake();
        // The test run switches the check off; switch it back on, as the existing 419 test does.
        $this->app->instance('env', 'staging');
    }

    private function as(): static
    {
        return $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs($this->team);
    }

    public function test_link_contact_and_delete_without_the_token_answer_419_and_change_nothing(): void
    {
        [$proposal] = $this->proposalWithToken(['step' => 0, 'email' => 'old@example.test', 'name' => 'Zora Invented']);
        $before = $proposal->fresh()->only(['name', 'email', 'token_hash']);
        $url = '/admin/teaching/proposals/'.$proposal->id;

        $this->as()->post($url.'/link')->assertStatus(419);
        $this->as()->put($url.'/contact', ['name' => 'Nina', 'email' => 'new@example.test', 'contact_hash' => ProposalContact::contactHash('Zora Invented', 'old@example.test')])->assertStatus(419);
        $this->as()->delete($url, ['at_step' => '0', 'at_outcome' => ''])->assertStatus(419);

        $this->assertNotNull(LectureProposal::find($proposal->id));
        $this->assertSame($before, $proposal->fresh()->only(['name', 'email', 'token_hash']));
        Mail::assertNothingSent();
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_the_date_and_publish_the_program_without_the_token_answer_419_and_change_nothing(): void
    {
        $series = LectureSeries::factory()->published()->create(['year' => 2031]);
        $lecture = SeriesLecture::factory()->create(['lecture_series_id' => $series->id, 'number' => 1, 'starts_at' => '2031-09-10 14:00:00']);
        $proposal = LectureProposal::factory()->create(['step' => 3, 'lecture_series_id' => $series->id]);

        $this->as()->put('/admin/teaching/proposals/'.$proposal->id.'/date', ['lecture_id' => (string) $lecture->id, 'at_lecture' => '', 'at_step' => '3', 'at_outcome' => ''])->assertStatus(419);
        $this->as()->post('/admin/teaching/program/series/'.$series->id.'/publish-program', ['plan' => str_repeat('a', 64)])->assertStatus(419);

        $this->assertNull($lecture->fresh()->proposal_id);
        $this->assertNull($lecture->fresh()->public_proposal_id);
        Mail::assertNothingSent();
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_creating_a_unit_and_accepting_the_changes_without_the_token_answer_419_and_change_nothing(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 4, 'materials_sent_at' => '2026-12-08 11:30:00', 'mat_reading' => 'Invented reading.', 'mat_reading_at' => '2026-12-08 11:00:00']);
        $unit = TeachingUnit::factory()->create();
        DB::table('teaching_units')->where('id', $unit->id)->update(['lecture_proposal_id' => $proposal->id]);

        $this->as()->post('/admin/teaching/proposals/'.$proposal->id.'/unit')->assertStatus(419);
        $this->as()->post('/admin/teaching/units/'.$unit->id.'/accept', ['sent_at' => (string) $proposal->materials_sent_at->getTimestamp()])->assertStatus(419);

        $this->assertSame(1, TeachingUnit::count());
        $this->assertNull($proposal->fresh()->materials_accepted_at);
        $this->assertNull($unit->fresh()->draft);
        $this->assertSame(0, TeachingLog::count());
    }
}
