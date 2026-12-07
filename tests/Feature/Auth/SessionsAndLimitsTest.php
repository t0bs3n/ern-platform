<?php

namespace Tests\Feature\Auth;

use App\Actions\Fortify\ResetUserPassword;
use App\Models\Publication;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/** Checks after the whole-code review of December 2026. */
class SessionsAndLimitsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_password_signs_out_every_other_session(): void
    {
        $member = User::factory()->create(['password' => Hash::make('the-old-password-2026')]);

        // Someone signs in with the old password and uses the member area.
        $this->post('/members/sign-in', ['email' => $member->email, 'password' => 'the-old-password-2026'])->assertRedirect();
        $this->get('/members')->assertOk();

        // The member sets a new password through "Forgot your password?" (elsewhere) ...
        $token = Password::broker()->createToken($member);
        Password::broker()->reset(
            ['email' => $member->email, 'token' => $token, 'password' => 'A-new-password-2026', 'password_confirmation' => 'A-new-password-2026'],
            fn (User $user, string $password) => app(ResetUserPassword::class)->reset($user, ['password' => $password, 'password_confirmation' => $password]),
        );
        $this->assertTrue(Hash::check('A-new-password-2026', $member->refresh()->password));

        // ... and the old session is sent to sign-in at its next click. (A real request starts
        // fresh; the test forgets the user it still holds in memory from the requests above.)
        $this->app['auth']->forgetGuards();
        $this->get('/members')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_a_session_stays_signed_in_while_the_password_is_unchanged(): void
    {
        $member = User::factory()->create(['password' => Hash::make('the-password-2026')]);

        $this->post('/members/sign-in', ['email' => $member->email, 'password' => 'the-password-2026'])->assertRedirect();
        $this->get('/members')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->get('/members/profile')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->get('/members')->assertOk();
    }

    public function test_saving_publications_does_not_use_up_the_e_mail_change_limit(): void
    {
        Mail::fake();
        $member = User::factory()->create(['password' => Hash::make('the-password-2026')]);
        Publication::factory()->create(['slug' => 'kept-2024']);

        for ($i = 1; $i <= 8; $i++) {
            $this->actingAs($member)->post('/saved/publications/kept-2024');
        }
        $this->actingAs($member)->post('/members/profile/email', ['new_email' => 'new@example.test', 'current_password' => 'the-password-2026'])
            ->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_a_failed_reset_e_mail_is_logged_without_the_address(): void
    {
        $member = User::factory()->create(['email' => 'member@example.test']);
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP refused member@example.test'));
        Log::spy();

        $this->post('/members/forgot-password', ['email' => 'member@example.test'])->assertRedirect();

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $context === ['member' => $member->id, 'error' => \RuntimeException::class]
            && ! str_contains($message.json_encode($context), 'member@example.test'));
    }

    public function test_every_rate_limit_has_its_own_counter(): void
    {
        $routes = (string) file_get_contents(base_path('routes/web.php'));

        // A limit without its own name shares one counter per person with every other such limit,
        // and so do two limits with the same name.
        $this->assertDoesNotMatchRegularExpression("/throttle:\\d+,\\d+'/", $routes);
        preg_match_all('/throttle:\\d+,\\d+,([a-z-]+)/', $routes, $names);
        $this->assertNotEmpty($names[1]);
        $this->assertSame(array_unique($names[1]), $names[1]);
    }

    public function test_no_limit_uses_a_plain_address(): void
    {
        // Only LimitKey may turn an address into a limit key (R1-37). Two places read the address for
        // something else: the keyed sign-in lock (hashes it at once) and the System page (shows it to an admin).
        $allowed = ['Support/LimitKey.php', 'Auth/HashedLoginRateLimiter.php', 'Http/Controllers/Admin/AdminAreaController.php'];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('app'), \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $name = str_replace(base_path('app').'/', '', $file->getPathname());
            foreach (file($file->getPathname()) as $number => $line) {
                if (str_contains($line, '->ip()') && ! in_array($name, $allowed, true)) {
                    $this->fail("{$name}:".($number + 1).' reads the address outside LimitKey.');
                }
                if (str_contains($line, '->by(') && ! str_contains($line, 'LimitKey::for(') && ! str_contains($line, '$request->user()?->id') && ! str_contains($line, '.$key)')) {
                    $this->fail("{$name}:".($number + 1).' builds a limit key without LimitKey.');
                }
                if (str_contains($line, '->by(') && preg_match('/\b(sha1|md5)\(|->ip\(\)/', $line)) {
                    $this->fail("{$name}:".($number + 1).' hashes a limit key by hand.');
                }
            }
        }

        $this->addToAssertionCount(1);
    }

    public function test_an_unnamed_throttle_is_only_on_routes_for_signed_in_members(): void
    {
        // An unnamed throttle counts by the signed-in user's id, or else by the address in a form the
        // limit helper does not cover (R1-37). So such a route must need a signed-in user.
        $found = 0;
        foreach (app('router')->getRoutes() as $route) {
            $middleware = $route->gatherMiddleware();
            if (collect($middleware)->contains(fn ($m) => is_string($m) && preg_match('/^throttle:\d/', $m))) {
                $found++;
                $this->assertNotEmpty(array_intersect(['auth', 'admin'], $middleware), 'Route '.$route->uri().' has an unnamed throttle without auth.');
            }
        }
        $this->assertGreaterThan(0, $found);
    }
}
