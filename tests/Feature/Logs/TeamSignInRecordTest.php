<?php

namespace Tests\Feature\Logs;

use App\Enums\Role;
use App\Members\ActivationLink;
use App\Models\TeamSignIn;
use App\Models\User;
use App\Providers\FortifyServiceProvider;
use App\Support\LimitKey;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** R1-38: sign-ins of accounts with a role beyond member are recorded (member id, time, keyed hash of the network). */
class TeamSignInRecordTest extends TestCase
{
    use RefreshDatabase;

    private function signIn(string $email, string $password = 'password', string $address = '203.0.113.7'): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => $address])->post('/members/sign-in', ['email' => $email, 'password' => $password]);
    }

    public function test_an_admin_sign_in_with_a_code_is_recorded_once_after_the_code(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create(['email' => 'ada@example.test']);

        $this->signIn('ada@example.test');
        $this->assertDatabaseCount('team_sign_ins', 0);

        $this->post('/members/two-factor-challenge', ['code' => UserFactory::currentCode()])->assertRedirect();

        $row = TeamSignIn::sole();
        $this->assertSame($admin->id, $row->member_id);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $row->network_hash);
        $this->assertNotNull($row->created_at);
    }

    public function test_a_recovery_code_sign_in_is_recorded_once(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create(['email' => 'ada@example.test']);

        $this->signIn('ada@example.test');
        $this->post('/members/two-factor-challenge', ['recovery_code' => UserFactory::TEST_RECOVERY_CODES[0]])->assertRedirect();

        $this->assertSame($admin->id, TeamSignIn::sole()->member_id);
    }

    public function test_an_admin_without_two_factor_is_recorded_once_and_held_on_the_setup_page(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->withoutTwoFactor()->create(['email' => 'ada@example.test']);

        $this->signIn('ada@example.test');

        $this->assertAuthenticatedAs($admin);
        $this->assertSame($admin->id, TeamSignIn::sole()->member_id);
    }

    public function test_an_editor_sign_in_without_two_factor_is_recorded_once(): void
    {
        $editor = User::factory()->withRoles(Role::Editor)->create(['email' => 'ed@example.test']);

        $this->signIn('ed@example.test');

        $this->assertAuthenticatedAs($editor);
        $this->assertSame($editor->id, TeamSignIn::sole()->member_id);
    }

    public function test_a_plain_member_sign_in_is_not_recorded(): void
    {
        $member = User::factory()->create(['email' => 'mia@example.test']);

        $this->signIn('mia@example.test');

        $this->assertAuthenticatedAs($member);
        $this->assertDatabaseCount('team_sign_ins', 0);
    }

    public function test_a_wrong_password_or_wrong_code_records_nothing(): void
    {
        User::factory()->withRoles(Role::Editor)->create(['email' => 'ed@example.test']);
        User::factory()->withRoles(Role::Admin)->create(['email' => 'ada@example.test']);

        $this->signIn('ed@example.test', 'not-the-password');
        $this->signIn('ada@example.test');
        $this->post('/members/two-factor-challenge', ['code' => '000000']);

        $this->assertGuest();
        $this->assertDatabaseCount('team_sign_ins', 0);
    }

    public function test_the_activation_sign_in_of_a_team_member_is_recorded_and_of_a_member_is_not(): void
    {
        Mail::fake();
        $team = User::factory()->withRoles(Role::Editor)->withoutPassword()->create();
        $plain = User::factory()->withoutPassword()->create();

        $this->post(ActivationLink::for($team), ['password' => 'a-good-password', 'password_confirmation' => 'a-good-password']);
        $this->assertAuthenticatedAs($team);
        $this->post('/members/sign-out');
        $this->post(ActivationLink::for($plain), ['password' => 'a-good-password', 'password_confirmation' => 'a-good-password']);
        $this->assertAuthenticatedAs($plain);

        $this->assertSame([$team->id], TeamSignIn::pluck('member_id')->all());
    }

    public function test_the_network_hash_is_the_same_for_one_ipv6_block_and_differs_between_networks(): void
    {
        User::factory()->withRoles(Role::Editor)->create(['email' => 'ed@example.test']);

        $hashes = [];
        foreach (['2001:db8:1:2::7', '2001:db8:1:2::8', '203.0.113.7', '203.0.113.8'] as $address) {
            $this->signIn('ed@example.test', address: $address);
            $hashes[$address] = TeamSignIn::latest('id')->first()->network_hash;
            $this->post('/members/sign-out');
        }

        $this->assertSame($hashes['2001:db8:1:2::7'], $hashes['2001:db8:1:2::8']);
        $this->assertNotSame($hashes['203.0.113.7'], $hashes['203.0.113.8']);
        $this->assertNotSame($hashes['203.0.113.7'], $hashes['2001:db8:1:2::7']);
        $this->assertSame(4, TeamSignIn::count());
    }

    public function test_the_network_hash_is_not_the_sign_in_limit_hash(): void
    {
        User::factory()->withRoles(Role::Editor)->create(['email' => 'ed@example.test']);
        $this->signIn('ed@example.test');

        $request = Request::create('/', 'GET', server: ['REMOTE_ADDR' => '203.0.113.7']);
        $limitHash = explode('|', FortifyServiceProvider::networkKey($request))[1];

        $stored = TeamSignIn::sole()->network_hash;
        $this->assertNotSame($limitHash, $stored);
        $this->assertSame(LimitKey::hash('team-sign-in', LimitKey::network($request)), $stored);
    }
}
