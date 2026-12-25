<?php

namespace Tests\Feature;

use App\Console\Commands\CreateAdmin;
use App\Enums\Role;
use App\Mail\AdminRoleAlert;
use App\Models\MemberAdminLog;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** R0-11: ern:create-admin makes the first admin on a new server. */
class CreateAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CreateAdmin::$addressStream = null;
        parent::tearDown();
    }

    private function stdin(string $text): void
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $text);
        rewind($stream);
        CreateAdmin::$addressStream = $stream;
    }

    public function test_it_reads_the_address_from_standard_input_and_creates_an_approved_admin_and_member(): void
    {
        $this->stdin("  First.Admin@Example.test \n");

        $this->artisan('ern:create-admin')
            ->expectsOutput('Admin created. Set the password with "Forgot your password?" on the sign-in page.')
            ->doesntExpectOutputToContain('first.admin@example.test')
            ->assertSuccessful();

        $admin = User::where('email', 'first.admin@example.test')->sole();
        $this->assertTrue($admin->isApproved());
        $this->assertNull($admin->password);
        $this->assertFalse($admin->listed_in_directory);
        $this->assertTrue($admin->hasRole(Role::Admin));
        $this->assertTrue($admin->hasRole(Role::Member));
    }

    public function test_the_new_admin_can_ask_for_a_password_and_then_sign_in(): void
    {
        $this->artisan('ern:create-admin', ['email' => 'first@example.test'])->assertSuccessful();

        $this->post('/members/forgot-password', ['email' => 'first@example.test'])->assertRedirect();
        $this->assertDatabaseHas('password_reset_tokens', ['email' => 'first@example.test']);
    }

    public function test_an_invalid_address_or_none_creates_nothing(): void
    {
        $this->stdin("not-an-address\n");
        $this->artisan('ern:create-admin')->expectsOutput('This is not a valid e-mail address. Nothing was created.')->assertFailed();

        $this->stdin('');
        $this->artisan('ern:create-admin')->assertFailed();

        $this->assertDatabaseCount('users', 0);
    }

    public function test_a_database_error_creates_nothing_and_does_not_repeat_the_address(): void
    {
        // The role cannot be stored, after the user row was written. (A dropped table would
        // end the test's own transaction on MySQL, so the failure is made this way.)
        UserRole::creating(fn () => throw new QueryException('mysql', 'insert into user_roles', [], new \PDOException('SQLSTATE[HY000]: lost connection')));
        $this->stdin("first.admin@example.test\n");

        $this->artisan('ern:create-admin')
            ->expectsOutputToContain('The database could not be used')
            ->doesntExpectOutputToContain('first.admin@example.test')
            ->assertFailed();

        $this->assertDatabaseCount('users', 0);
    }

    public function test_an_existing_address_is_refused_without_repeating_it(): void
    {
        User::factory()->create(['email' => 'taken@example.test', 'first_name' => 'Ada']);
        $this->stdin("taken@example.test\n");

        $this->artisan('ern:create-admin')
            ->expectsOutput('A user with this address already exists. Nothing was created.')
            ->doesntExpectOutputToContain('taken@example.test')
            ->assertFailed();

        $this->assertFalse(User::where('email', 'taken@example.test')->sole()->hasRole(Role::Admin));
    }

    public function test_create_admin_writes_one_log_row(): void
    {
        Mail::fake();
        $this->artisan('ern:create-admin', ['email' => 'first@example.test'])->assertSuccessful();

        $admin = User::where('email', 'first@example.test')->sole();
        $row = MemberAdminLog::sole();
        $this->assertSame(['admin_created', 'admin', null, $admin->id], [$row->action, $row->role, $row->actor_id, $row->member_id]);
        $this->assertNull($row->detail);
    }

    public function test_create_admin_sends_the_alert_to_the_new_admin(): void
    {
        Mail::fake();

        $this->artisan('ern:create-admin', ['email' => 'first@example.test'])->assertSuccessful();

        Mail::assertSent(AdminRoleAlert::class, 1);
        Mail::assertSent(AdminRoleAlert::class, fn (AdminRoleAlert $m) => $m->hasTo('first@example.test') && $m->given);
    }

    public function test_a_second_run_with_another_address_fails_and_creates_no_user(): void
    {
        $this->artisan('ern:create-admin', ['email' => 'first@example.test'])->assertSuccessful();

        $this->stdin("second@example.test\n");
        $this->artisan('ern:create-admin')
            ->expectsOutput('An admin exists already. Give further admin roles in the rights editor.')
            ->doesntExpectOutputToContain('@')
            ->assertFailed();

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('member_admin_log', 1);
        $this->assertDatabaseMissing('users', ['email' => 'second@example.test']);
    }

    public function test_an_existing_admin_who_is_not_approved_still_blocks_a_new_admin(): void
    {
        $admin = User::factory()->create(['email' => 'pending@example.test', 'approved_at' => null]);
        $admin->giveRole(Role::Admin);

        $this->artisan('ern:create-admin', ['email' => 'first@example.test'])
            ->expectsOutput('An admin exists already. Give further admin roles in the rights editor.')
            ->assertFailed();

        $this->assertDatabaseMissing('users', ['email' => 'first@example.test']);
    }

    public function test_a_refusal_because_an_admin_exists_sends_nothing_and_writes_no_log_row(): void
    {
        Mail::fake();
        User::factory()->withRoles(Role::Admin)->create(['email' => 'old@example.test']);

        $this->artisan('ern:create-admin', ['email' => 'first@example.test'])->assertFailed();

        Mail::assertNothingSent();
        $this->assertDatabaseCount('member_admin_log', 0);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_the_admin_check_comes_before_the_address_check(): void
    {
        User::factory()->withRoles(Role::Admin)->create(['email' => 'old@example.test']);
        User::factory()->create(['email' => 'taken@example.test']);

        $this->artisan('ern:create-admin', ['email' => 'taken@example.test'])
            ->expectsOutput('An admin exists already. Give further admin roles in the rights editor.')
            ->doesntExpectOutputToContain('already exists')
            ->assertFailed();
    }

    public function test_create_admin_still_succeeds_and_prints_no_address_when_the_alert_cannot_be_sent(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('The mail server is down'));
        Log::spy();
        $this->stdin("first.admin@example.test\n");

        $this->artisan('ern:create-admin')
            ->expectsOutput('Admin created. Set the password with "Forgot your password?" on the sign-in page.')
            ->doesntExpectOutputToContain('@')
            ->assertSuccessful();

        $this->assertTrue(User::where('email', 'first.admin@example.test')->sole()->hasRole(Role::Admin));
        $this->assertDatabaseCount('member_admin_log', 1);
    }

    public function test_a_refused_create_admin_writes_no_row_and_sends_nothing(): void
    {
        Mail::fake();
        User::factory()->create(['email' => 'taken@example.test']);

        $this->artisan('ern:create-admin', ['email' => 'not-an-address'])->assertFailed();
        $this->artisan('ern:create-admin', ['email' => 'taken@example.test'])->assertFailed();

        $this->assertDatabaseCount('member_admin_log', 0);
        Mail::assertNothingSent();
    }
}
