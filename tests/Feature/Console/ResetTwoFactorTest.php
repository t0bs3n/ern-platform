<?php

namespace Tests\Feature\Console;

use App\Console\Commands\ResetTwoFactor;
use App\Enums\Role;
use App\Models\MemberAdminLog;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R1-29: ern:reset-two-factor for a locked-out last admin. The address is never printed. */
class ResetTwoFactorTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        ResetTwoFactor::$addressStream = null;
        parent::tearDown();
    }

    private function stdin(string $text): void
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $text);
        rewind($stream);
        ResetTwoFactor::$addressStream = $stream;
    }

    public function test_it_removes_an_admins_two_factor_from_standard_input_and_logs_it(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create(['email' => 'lost.admin@example.test']);
        $this->stdin("  Lost.Admin@Example.test \n");

        $this->artisan('ern:reset-two-factor')
            ->expectsOutput('Two-factor sign-in was removed. Sign in with the password and set it up again at once.')
            ->doesntExpectOutputToContain('lost.admin@example.test')
            ->assertSuccessful();

        $fresh = $admin->fresh();
        $this->assertNull($fresh->two_factor_secret);
        $this->assertNull($fresh->two_factor_recovery_codes);
        $this->assertNull($fresh->two_factor_confirmed_at);
        $this->assertNotNull($fresh->password);

        $log = MemberAdminLog::where('action', 'two_factor_reset')->sole();
        $this->assertNull($log->actor_id);
        $this->assertSame($admin->id, $log->member_id);
        $this->assertNull($log->role);
        $this->assertNull($log->detail);
    }

    public function test_it_never_prints_the_address(): void
    {
        User::factory()->create(['email' => 'plain.member@example.test']);
        User::factory()->withRoles(Role::Admin)->withoutTwoFactor()->create(['email' => 'no.factor@example.test']);
        User::factory()->withRoles(Role::Admin)->create(['email' => 'good.admin@example.test']);

        foreach (['plain.member@example.test', 'no.factor@example.test', 'nobody@example.test', 'good.admin@example.test', 'not an address'] as $address) {
            $this->stdin($address."\n");
            $this->artisan('ern:reset-two-factor')->doesntExpectOutputToContain($address)->run();
        }
        $this->assertTrue(true);
    }

    public function test_it_refuses_an_invalid_address(): void
    {
        $this->stdin("not-an-address\n");
        $this->artisan('ern:reset-two-factor')->expectsOutput('This is not a valid e-mail address. Nothing was changed.')->assertFailed();

        $this->stdin('');
        $this->artisan('ern:reset-two-factor')->assertFailed();
        $this->assertSame(0, MemberAdminLog::count());
    }

    public function test_it_refuses_an_unknown_address_and_a_plain_member_with_the_same_sentence(): void
    {
        $member = User::factory()->withTwoFactor()->create(['email' => 'plain.member@example.test']);

        foreach (['plain.member@example.test', 'nobody@example.test'] as $address) {
            $this->stdin($address."\n");
            $this->artisan('ern:reset-two-factor')
                ->expectsOutput('No admin with this address was found. Nothing was changed.')
                ->assertFailed();
        }

        $this->assertTrue($member->fresh()->hasEnabledTwoFactorAuthentication());
        $this->assertSame(0, MemberAdminLog::count());
    }

    public function test_it_refuses_an_admin_without_two_factor(): void
    {
        User::factory()->withRoles(Role::Admin)->withoutTwoFactor()->create(['email' => 'no.factor@example.test']);

        $this->artisan('ern:reset-two-factor', ['email' => 'no.factor@example.test'])
            ->expectsOutput('This admin has no two-factor sign-in. Nothing was changed.')
            ->assertFailed();
        $this->assertSame(0, MemberAdminLog::count());
    }

    public function test_a_database_error_changes_nothing_and_does_not_repeat_the_address(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create(['email' => 'lost.admin@example.test']);
        MemberAdminLog::creating(fn () => throw new QueryException('mysql', 'insert into member_admin_log', [], new \PDOException('SQLSTATE[HY000]: lost connection')));

        $this->artisan('ern:reset-two-factor', ['email' => 'lost.admin@example.test'])
            ->expectsOutputToContain('The database could not be used')
            ->doesntExpectOutputToContain('lost.admin@example.test')
            ->assertFailed();

        $this->assertTrue($admin->fresh()->hasEnabledTwoFactorAuthentication());
    }
}
