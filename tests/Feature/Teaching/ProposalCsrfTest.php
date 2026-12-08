<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\LectureProposal;
use App\Models\TeachingLog;
use App\Models\User;
use App\Teaching\ProposalContact;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** R3-18: the three new actions need the CSRF token. All people are invented. */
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
}
