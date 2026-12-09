<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\LectureProposal;
use App\Models\TeachingLog;
use App\Models\User;
use App\Teaching\ProposalContact;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R3-17: access to every address of the proposals in the Teaching tab. */
class ProposalAdminAccessTest extends TestCase
{
    use RefreshDatabase;

    private LectureProposal $proposal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->proposal = LectureProposal::factory()->create(['step' => 1]);
        Mail::fake();
    }

    /** @return array<string, array{string, string, int}> method, address with {p}, status of an allowed role */
    public static function addresses(): array
    {
        return [
            'list' => ['get', '/admin/teaching/proposals', 200],
            'detail' => ['get', '/admin/teaching/proposals/{p}', 200],
            'next' => ['post', '/admin/teaching/proposals/{p}/next', 302],
            'back' => ['post', '/admin/teaching/proposals/{p}/back', 302],
            'outcome' => ['post', '/admin/teaching/proposals/{p}/outcome', 302],
            'reopen' => ['post', '/admin/teaching/proposals/{p}/reopen', 302],
            'owner' => ['put', '/admin/teaching/proposals/{p}/owner', 302],
            'notes' => ['put', '/admin/teaching/proposals/{p}/notes', 302],
            // R3-19: feedback to the speaker.
            'feedback' => ['post', '/admin/teaching/proposals/{p}/feedback', 302],
            // R3-18. The proposal is at step 2, so the delete address answers with a refusal (a redirect) for an allowed role.
            'link' => ['post', '/admin/teaching/proposals/{p}/link', 302],
            'contact' => ['put', '/admin/teaching/proposals/{p}/contact', 302],
            'delete page' => ['get', '/admin/teaching/proposals/{p}/delete', 302],
            'delete' => ['delete', '/admin/teaching/proposals/{p}', 302],
        ];
    }

    private function body(string $address): array
    {
        return match (true) {
            str_ends_with($address, '/outcome') => ['outcome' => 'declined', 'at_step' => '1', 'at_outcome' => ''],
            str_ends_with($address, '/feedback') => ['feedback' => 'Invented feedback.'],
            str_ends_with($address, '/owner') => ['owner_id' => ''],
            str_ends_with($address, '/contact') => ['name' => 'Invented Speaker', 'email' => 'new@example.test', 'contact_hash' => ProposalContact::contactHash($this->proposal->name, $this->proposal->email)],
            str_ends_with($address, '/notes') => ['internal_notes' => 'Invented note.', 'notes_hash' => hash('sha256', '')],
            default => ['at_step' => '1', 'at_outcome' => ''],
        };
    }

    private function send(?User $user, string $method, string $address): TestResponse
    {
        $address = str_replace('{p}', (string) $this->proposal->id, $address);
        $client = $user ? $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs($user) : $this;

        return $client->{$method}($address, $this->body($address));
    }

    /** @return array<string, mixed> */
    private function snapshot(): array
    {
        return ['rows' => DB::table('lecture_proposals')->get()->map(fn ($r) => (array) $r)->all(), 'logs' => TeachingLog::count(), 'feedback' => DB::table('proposal_feedback')->count()];
    }

    #[DataProvider('addresses')]
    public function test_a_guest_is_sent_to_sign_in(string $method, string $address, int $status = 0): void
    {
        $before = $this->snapshot();
        $this->send(null, $method, $address)->assertRedirect('/members/sign-in');
        $this->assertSame($before, $this->snapshot());
        Mail::assertNothingSent();
    }

    #[DataProvider('addresses')]
    public function test_members_editors_database_leads_and_reviewers_are_refused(string $method, string $address, int $status = 0): void
    {
        $before = $this->snapshot();
        foreach ([[], [Role::Editor], [Role::DatabaseLead], [Role::Reviewer]] as $roles) {
            $this->send(User::factory()->withRoles(...$roles)->create(), $method, $address)->assertForbidden();
        }
        $this->assertSame($before, $this->snapshot());
        Mail::assertNothingSent();
    }

    #[DataProvider('addresses')]
    public function test_conference_team_and_final_editor_are_refused(string $method, string $address, int $status = 0): void
    {
        $before = $this->snapshot();
        foreach ([Role::ConferenceTeam, Role::FinalEditor] as $role) {
            $this->send(User::factory()->withRoles($role)->create(), $method, $address)->assertForbidden();
        }
        $this->assertSame($before, $this->snapshot());
        Mail::assertNothingSent();
    }

    #[DataProvider('addresses')]
    public function test_the_lecture_team_passes(string $method, string $address, int $status): void
    {
        $this->send(User::factory()->withRoles(Role::LectureTeam)->create(), $method, $address)->assertStatus($status);
    }

    #[DataProvider('addresses')]
    public function test_an_admin_passes(string $method, string $address, int $status): void
    {
        $this->send(User::factory()->withRoles(Role::Admin)->create(), $method, $address)->assertStatus($status);
    }

    public function test_a_non_numeric_or_unknown_id_answers_404(): void
    {
        $user = User::factory()->withRoles(Role::LectureTeam)->create();

        foreach (['abc', '999999'] as $id) {
            foreach (self::addresses() as [$method, $address]) {
                if (! str_contains($address, '{p}')) {
                    continue;
                }
                $path = str_replace('{p}', $id, $address);
                $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs($user)->{$method}($path, $this->body($path))->assertNotFound();
            }
        }
    }

    public function test_a_wrong_role_with_an_expired_password_check_gets_403_not_the_password_page(): void
    {
        Mail::fake();
        $before = $this->snapshot();
        $old = now()->subMinutes(30)->unix();
        foreach ([[], [Role::Editor], [Role::DatabaseLead], [Role::Reviewer], [Role::ConferenceTeam], [Role::FinalEditor]] as $roles) {
            $user = User::factory()->withRoles(...$roles)->create();
            $this->withSession(['auth.password_confirmed_at' => $old])->actingAs($user)->get('/admin/teaching/proposals/'.$this->proposal->id.'/delete')->assertForbidden();
            $this->withSession(['auth.password_confirmed_at' => $old])->actingAs($user)->delete('/admin/teaching/proposals/'.$this->proposal->id, ['at_step' => '1', 'at_outcome' => ''])->assertForbidden();
            $this->actingAs($user)->get('/admin/teaching/proposals/'.$this->proposal->id.'/delete')->assertForbidden();
        }
        Mail::assertNothingSent();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_teaching_forwards_to_the_proposals_and_the_tab_links_there(): void
    {
        $user = User::factory()->withRoles(Role::LectureTeam)->create();

        $this->actingAs($user)->get('/admin/teaching')->assertRedirect('/admin/teaching/proposals');
        $this->actingAs($user)->get('/admin')->assertSee('class="x-tab" href="'.url('/admin/teaching/proposals').'"', false);
    }

    public function test_the_pages_send_no_store(): void
    {
        $user = User::factory()->withRoles(Role::LectureTeam)->create();

        $this->proposal->forceFill(['step' => 0])->save();
        foreach (['/admin/teaching/proposals', '/admin/teaching/proposals/'.$this->proposal->id, '/admin/teaching/proposals/'.$this->proposal->id.'/delete'] as $address) {
            $response = $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs($user)->get($address);
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'), $address);
        }
    }

    public function test_a_post_without_the_csrf_token_is_refused(): void
    {
        // The test run switches the check off; switch it back on for this request.
        $this->app->instance('env', 'staging');
        $user = User::factory()->withRoles(Role::LectureTeam)->create();

        $this->actingAs($user)->post('/admin/teaching/proposals/'.$this->proposal->id.'/next', ['at_step' => '1', 'at_outcome' => ''])->assertStatus(419);
        $this->assertSame(1, (int) $this->proposal->fresh()->step);
    }
}
