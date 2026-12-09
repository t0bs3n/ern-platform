<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Http\Requests\Admin\ManualProposalRequest;
use App\Models\LectureProposal;
use App\Models\TeachingLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R3-20: access to the two addresses for adding a proposal by hand. All people are invented. */
class ManualProposalAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    /** @return array<string, array{string, string, int}> */
    public static function addresses(): array
    {
        return [
            'form' => ['get', '/admin/teaching/proposals/new', 200],
            'save' => ['post', '/admin/teaching/proposals', 302],
        ];
    }

    /** @return array<string, string> */
    public static function body(): array
    {
        return [
            'title' => 'An invented lecture', 'description' => 'An invented description.', 'level' => 'Master',
            'format' => LectureProposal::FORMATS[0], 'name' => 'Invented Speaker', 'email' => 'speaker@example.test',
            'start_step' => '2', 'send_link' => '1',
        ];
    }

    private function send(?User $user, string $method, string $address): TestResponse
    {
        $client = $user ? $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs($user) : $this;

        return $client->{$method}($address, $method === 'post' ? self::body() : []);
    }

    private function assertNothingHappened(): void
    {
        $this->assertSame(0, LectureProposal::count());
        $this->assertSame(0, TeachingLog::count());
        Mail::assertNothingSent();
    }

    #[DataProvider('addresses')]
    public function test_a_guest_is_sent_to_sign_in(string $method, string $address, int $status): void
    {
        $this->send(null, $method, $address)->assertRedirect('/members/sign-in');
        $this->assertNothingHappened();
    }

    #[DataProvider('addresses')]
    public function test_members_editors_database_leads_and_reviewers_are_refused(string $method, string $address, int $status): void
    {
        foreach ([[], [Role::Editor], [Role::DatabaseLead], [Role::Reviewer]] as $roles) {
            $this->send(User::factory()->withRoles(...$roles)->create(), $method, $address)->assertForbidden();
        }
        $this->assertNothingHappened();
    }

    #[DataProvider('addresses')]
    public function test_conference_team_and_final_editor_are_refused(string $method, string $address, int $status): void
    {
        foreach ([Role::ConferenceTeam, Role::FinalEditor] as $role) {
            $this->send(User::factory()->withRoles($role)->create(), $method, $address)->assertForbidden();
        }
        $this->assertNothingHappened();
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

    public function test_a_post_without_the_csrf_token_is_refused(): void
    {
        // The test run switches the check off; switch it back on, as the other 419 tests do.
        $this->app->instance('env', 'staging');
        $user = User::factory()->withRoles(Role::LectureTeam)->create();
        $this->actingAs($user)->post('/admin/teaching/proposals', self::body())->assertStatus(419);
        $this->assertNothingHappened();
    }

    public function test_the_form_sends_no_store(): void
    {
        $user = User::factory()->withRoles(Role::LectureTeam)->create();
        $response = $this->actingAs($user)->get('/admin/teaching/proposals/new')->assertOk()->assertSee('Add a proposal by hand');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_the_save_is_throttled_per_account(): void
    {
        $user = User::factory()->withRoles(Role::LectureTeam)->create();
        $other = User::factory()->withRoles(Role::LectureTeam)->create();
        for ($i = 0; $i < 30; $i++) {
            $this->actingAs($user)->post('/admin/teaching/proposals', [])->assertStatus(302);
        }
        $this->actingAs($user)->post('/admin/teaching/proposals', [])->assertStatus(429);
        $this->actingAs($other)->post('/admin/teaching/proposals', [])->assertStatus(302);
    }

    public function test_the_form_request_itself_refuses_a_plain_member(): void
    {
        $member = User::factory()->create();
        $team = User::factory()->withRoles(Role::LectureTeam)->create();

        $refused = ManualProposalRequest::create('/admin/teaching/proposals', 'POST');
        $refused->setUserResolver(fn () => $member);
        $this->assertFalse($refused->authorize());

        $allowed = ManualProposalRequest::create('/admin/teaching/proposals', 'POST');
        $allowed->setUserResolver(fn () => $team);
        $this->assertTrue($allowed->authorize());
    }
}
