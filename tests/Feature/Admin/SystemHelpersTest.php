<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Mail\TestMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** R0-11: the test e-mail on the System page and the scheduler's web address. */
class SystemHelpersTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'a-long-secret-token-of-at-least-32-characters';

    public function test_an_admin_sends_the_test_e_mail_to_their_own_address_only(): void
    {
        Mail::fake();
        $admin = User::factory()->withRoles(Role::Admin)->create(['email' => 'admin@example.test']);

        $this->actingAs($admin)->get('/admin/system')->assertOk()->assertSee('Send me a test e-mail');
        $this->actingAs($admin)->from('/admin/system')->post('/admin/system/test-mail')
            ->assertRedirect('/admin/system')
            ->assertSessionHas('status', 'Test e-mail sent to your address.');

        Mail::assertSent(TestMail::class, fn (TestMail $mail) => $mail->hasTo('admin@example.test') && count($mail->to) === 1 && $mail->cc === [] && $mail->bcc === []);
        Mail::assertSentCount(1);
    }

    public function test_the_test_e_mail_has_a_text_version(): void
    {
        $mail = new TestMail('staging');

        $mail->assertSeeInText('If you can read it, the platform can send e-mail.');
        $mail->assertSeeInHtml('If you can read it, the platform can send e-mail.');
        $this->assertSame('Test e-mail from the ERN platform', $mail->envelope()->subject);
    }

    public function test_a_failing_mail_server_is_reported_without_the_address_in_the_log(): void
    {
        Log::spy();
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('550 <admin@example.test> rejected'));
        $admin = User::factory()->withRoles(Role::Admin)->create(['email' => 'admin@example.test']);

        $this->actingAs($admin)->post('/admin/system/test-mail')
            ->assertSessionHas('status', 'The e-mail could not be sent. Check the mail settings in the server\'s .env file.');

        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => ! str_contains(json_encode($context), 'admin@example.test'));
    }

    public function test_only_admins_may_send_the_test_e_mail(): void
    {
        Mail::fake();
        foreach ([User::factory()->create(), User::factory()->withRoles(Role::Editor)->create(), User::factory()->withRoles(Role::ConferenceTeam)->create()] as $user) {
            $this->actingAs($user)->post('/admin/system/test-mail')->assertForbidden();
        }
        $unapproved = User::factory()->withRoles(Role::Admin)->create(['approved_at' => null]);
        $this->actingAs($unapproved)->post('/admin/system/test-mail')->assertForbidden();

        auth()->logout();
        $this->post('/admin/system/test-mail')->assertRedirect('/members/sign-in');
        Mail::assertNothingSent();
    }

    public function test_the_scheduler_address_runs_the_scheduled_jobs_with_the_right_token(): void
    {
        // schedule:run starts each job as its own process, which in a test has its own empty
        // database. So this checks that the address starts the scheduler, and nothing else.
        config(['ern.schedule_token' => self::TOKEN]);
        Artisan::shouldReceive('call')->once()->with('schedule:run')->andReturn(0);

        $this->get('/system/run-schedule/'.self::TOKEN)->assertNoContent();
    }

    public function test_the_scheduler_address_leaves_no_session_or_cookie(): void
    {
        config(['ern.schedule_token' => self::TOKEN]);
        // Not the real scheduler: its jobs would run as their own processes against the real
        // test database outside this test (on the MySQL run in GitHub, even a backup at 03:00).
        Artisan::shouldReceive('call')->once()->with('schedule:run')->andReturn(0);

        $response = $this->get('/system/run-schedule/'.self::TOKEN)->assertNoContent();

        $this->assertSame([], $response->headers->getCookies());
    }

    public function test_the_scheduler_address_does_not_exist_without_a_long_token_or_with_a_wrong_one(): void
    {
        Artisan::shouldReceive('call')->never();

        $this->get('/system/run-schedule/'.self::TOKEN)->assertNotFound();

        config(['ern.schedule_token' => 'short']);
        $this->get('/system/run-schedule/short')->assertNotFound();

        config(['ern.schedule_token' => self::TOKEN]);
        $this->get('/system/run-schedule/'.self::TOKEN.'x')->assertNotFound();
        $this->get('/system/run-schedule/wrong')->assertNotFound();
    }
}
