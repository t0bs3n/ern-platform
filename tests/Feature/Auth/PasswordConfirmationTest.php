<?php

namespace Tests\Feature\Auth;

use App\Enums\Role;
use App\Mail\TestMail;
use App\Models\MemberAdminLog;
use App\Models\MembershipApplication;
use App\Models\MembershipDecision;
use App\Models\User;
use App\Providers\FortifyServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The fresh password check (R1-28, SEC-08). */
class PasswordConfirmationTest extends TestCase
{
    use RefreshDatabase;

    private const RIGHT = 'password';

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->withRoles(Role::Admin)->create(['first_name' => 'Ann', 'last_name' => 'Admin']);
        $this->member = User::factory()->create([
            'first_name' => 'Lukas', 'last_name' => 'Brandt', 'institution' => 'Rhein University (example)',
        ]);
    }

    private function confirmedAgo(int $minutes): static
    {
        // Frozen: a second passing between here and the request must not move the 15-minute boundary.
        $this->freezeTime();

        return $this->withSession(['auth.password_confirmed_at' => now()->subMinutes($minutes)->unix()]);
    }

    private function formPage(): string
    {
        return '/admin/members/'.$this->member->id;
    }

    private function rolesUrl(): string
    {
        return $this->formPage().'/roles';
    }

    private function memberRoles(): array
    {
        return $this->member->fresh()->roles->map(fn ($r) => $r->role->value)->sort()->values()->all();
    }

    private function putRoles(?User $as = null)
    {
        return $this->actingAs($as ?? $this->admin)->from($this->formPage())->put($this->rolesUrl(), ['shown' => $this->memberRoles(), 'roles' => ['reviewer']]);
    }

    public function test_the_password_page_shows_the_new_wording(): void
    {
        $response = $this->actingAs($this->member)->get('/members/confirm-password')->assertOk()
            ->assertSee('Confirm your password')
            ->assertSee('Enter your password again before you go on.')
            ->assertSee('Password')
            ->assertSee('>Confirm</button>', false)
            ->assertSee('autocomplete="current-password"', false);

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_a_guest_is_sent_to_sign_in_from_the_password_page(): void
    {
        $this->get('/members/confirm-password')->assertRedirect('/members/sign-in');
        $this->post('/members/confirm-password', ['password' => self::RIGHT])->assertRedirect('/members/sign-in');
    }

    public function test_the_password_page_is_not_a_member_slug(): void
    {
        $this->assertMatchesRegularExpression('/\Aconfirm-password-[a-z0-9]{6}\z/', User::uniqueSlug('Confirm', 'Password'));

        $this->actingAs($this->member)->get('/members/confirm-password')->assertOk()
            ->assertSee('name="password"', false)
            ->assertDontSee('Researcher');
    }

    public function test_a_role_change_asks_for_the_password_when_the_check_is_older_than_15_minutes(): void
    {
        $this->confirmedAgo(16);

        $this->putRoles()->assertRedirect('/members/confirm-password');
        $this->assertSame(['member'], $this->memberRoles());
        $this->assertDatabaseCount('member_admin_log', 0);
    }

    public function test_a_role_change_asks_for_the_password_when_it_was_never_confirmed(): void
    {
        $this->putRoles()->assertRedirect('/members/confirm-password');
        $this->assertSame(['member'], $this->memberRoles());
        $this->assertDatabaseCount('member_admin_log', 0);
    }

    public function test_a_role_change_goes_through_within_15_minutes(): void
    {
        $this->confirmedAgo(14);
        $this->putRoles()->assertRedirect($this->formPage())->assertSessionHas('status');
        $this->assertSame(['member', 'reviewer'], $this->memberRoles());
        $this->assertSame(1, MemberAdminLog::where('action', MemberAdminLog::ROLE_GIVEN)->count());
    }

    public function test_a_role_change_still_goes_through_at_exactly_15_minutes(): void
    {
        $this->confirmedAgo(15);
        $this->putRoles()->assertRedirect($this->formPage());
        $this->assertSame(['member', 'reviewer'], $this->memberRoles());
    }

    public function test_the_export_asks_for_the_password_when_the_check_is_older_than_15_minutes(): void
    {
        $this->confirmedAgo(16);

        $this->actingAs($this->admin)->from('/admin/members')->post('/admin/members/export')
            ->assertRedirect('/members/confirm-password');
        $this->assertDatabaseMissing('member_admin_log', ['action' => MemberAdminLog::LIST_EXPORTED]);
    }

    public function test_the_export_goes_through_within_15_minutes(): void
    {
        $this->confirmedAgo(14);

        $this->actingAs($this->admin)->post('/admin/members/export')->assertOk()->assertDownload();
        $this->assertSame(1, MemberAdminLog::where('action', MemberAdminLog::LIST_EXPORTED)->count());
    }

    public function test_the_right_password_returns_to_the_form_page_with_the_status_line(): void
    {
        $this->confirmedAgo(16);
        $this->putRoles()->assertRedirect('/members/confirm-password');

        $this->post('/members/confirm-password', ['password' => self::RIGHT])->assertRedirect($this->formPage());
        $this->get($this->formPage())->assertOk()
            ->assertSee('Password confirmed. Nothing has been saved or done yet. If you changed something on this page, change it again. Then press the button.');
        $this->assertSame(['member'], $this->memberRoles());

        $this->putRoles()->assertSessionHas('status');
        $this->assertSame(['member', 'reviewer'], $this->memberRoles());
    }

    public function test_after_confirming_the_check_expires_after_15_minutes(): void
    {
        $this->actingAs($this->admin)->post('/members/confirm-password', ['password' => self::RIGHT])->assertSessionHasNoErrors();
        $this->putRoles()->assertRedirect($this->formPage());
        $this->assertSame(['member', 'reviewer'], $this->memberRoles());

        $this->travel(16)->minutes();
        $this->actingAs($this->admin)->from($this->formPage())->put($this->rolesUrl(), ['shown' => $this->memberRoles(), 'roles' => ['reviewer', 'editor']])
            ->assertRedirect('/members/confirm-password');
        $this->assertSame(['member', 'reviewer'], $this->memberRoles());
    }

    public function test_a_wrong_password_is_refused(): void
    {
        foreach (['not-the-password', ''] as $try) {
            $this->actingAs($this->admin)->from('/members/confirm-password')
                ->post('/members/confirm-password', ['password' => $try])
                ->assertRedirect('/members/confirm-password')
                ->assertSessionHasErrors(['password' => 'The password is not right.']);
            $this->assertNull(session('auth.password_confirmed_at'));
        }

        $this->putRoles()->assertRedirect('/members/confirm-password');
        $this->assertSame(['member'], $this->memberRoles());
    }

    public function test_a_wrong_password_does_not_count_against_sign_in(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->actingAs($this->admin)->post('/members/confirm-password', ['password' => 'wrong']);
        }

        $this->assertSame(0, RateLimiter::attempts(FortifyServiceProvider::networkKey(Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']))));
    }

    public function test_the_password_check_is_limited_to_five_tries_in_ten_minutes(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($this->admin)->post('/members/confirm-password', ['password' => 'wrong'])
                ->assertSessionHasErrors(['password' => 'The password is not right.']);
        }

        $this->actingAs($this->admin)->post('/members/confirm-password', ['password' => self::RIGHT])
            ->assertSessionHasErrors(['password' => 'Too many tries. Please try again in 10 minutes.']);
        $this->assertNull(session('auth.password_confirmed_at'));

        $this->travel(11)->minutes();
        $this->actingAs($this->admin)->post('/members/confirm-password', ['password' => self::RIGHT])->assertSessionHasNoErrors();
        $this->assertNotNull(session('auth.password_confirmed_at'));
    }

    public function test_the_limit_of_one_member_does_not_block_another(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->actingAs($this->admin)->post('/members/confirm-password', ['password' => 'wrong']);
        }
        $other = User::factory()->withRoles(Role::Admin)->create();

        $this->actingAs($other)->post('/members/confirm-password', ['password' => self::RIGHT])->assertSessionHasNoErrors();
    }

    /** @return array<string, array{string, string}> */
    public static function sensitiveActions(): array
    {
        return ['roles' => ['put', '/admin/members/{id}/roles'], 'export' => ['post', '/admin/members/export']];
    }

    /** @return array<string, array{Role}> */
    public static function rolesWithoutTheRight(): array
    {
        return ['editor' => [Role::Editor], 'conference team' => [Role::ConferenceTeam]];
    }

    #[DataProvider('sensitiveActions')]
    public function test_a_member_without_the_right_is_refused_with_403_even_with_a_fresh_check(string $method, string $url): void
    {
        $url = str_replace('{id}', (string) $this->member->id, $url);
        $this->confirmedAgo(1);

        foreach ([User::factory()->create(), User::factory()->withRoles(Role::Editor)->create(), User::factory()->withRoles(Role::ConferenceTeam)->create()] as $user) {
            $this->actingAs($user)->{$method}($url, ['roles' => ['admin']])->assertForbidden();
        }
        $this->assertSame(['member'], $this->memberRoles());
        $this->assertDatabaseCount('member_admin_log', 0);
    }

    #[DataProvider('sensitiveActions')]
    public function test_a_member_without_the_right_and_an_old_check_gets_403_not_the_password_page(string $method, string $url): void
    {
        $url = str_replace('{id}', (string) $this->member->id, $url);

        foreach ([User::factory()->create(), User::factory()->withRoles(Role::Editor)->create(), User::factory()->withRoles(Role::ConferenceTeam)->create()] as $user) {
            $this->actingAs($user)->{$method}($url, ['roles' => ['admin']])->assertForbidden();
        }
        $this->assertSame(['member'], $this->memberRoles());
    }

    #[DataProvider('sensitiveActions')]
    public function test_a_guest_is_sent_to_sign_in_from_the_role_change_and_the_export(string $method, string $url): void
    {
        $url = str_replace('{id}', (string) $this->member->id, $url);

        $this->{$method}($url, ['roles' => ['admin']])->assertRedirect('/members/sign-in');
    }

    public function test_approvals_and_declines_do_not_ask_for_the_password(): void
    {
        Mail::fake();
        $this->confirmedAgo(60);
        $one = MembershipApplication::factory()->create(['institution' => 'Example Institute (example)']);
        $two = MembershipApplication::factory()->create(['institution' => 'Example Institute (example)']);

        $this->actingAs($this->admin)->post('/admin/members/applications/'.$one->id.'/approve', ['kind' => 'ordinary'])->assertRedirect()->assertSessionMissing('url.intended');
        $this->actingAs($this->admin)->post('/admin/members/applications/'.$two->id.'/decline')->assertRedirect()->assertSessionMissing('url.intended');

        $this->assertSame(2, MembershipDecision::count());
    }

    public function test_the_test_e_mail_does_not_ask_for_the_password(): void
    {
        Mail::fake();
        $this->confirmedAgo(60);

        $this->actingAs($this->admin)->from('/admin/system')->post('/admin/system/test-mail')
            ->assertRedirect('/admin/system');
        Mail::assertSent(TestMail::class);
    }

    public function test_the_e_mail_change_does_not_ask_for_the_password(): void
    {
        Mail::fake();
        $this->confirmedAgo(60);

        $response = $this->actingAs($this->member)->from('/members/profile')->post('/members/profile/email', [
            'new_email' => 'new@example.test', 'current_password' => self::RIGHT,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertStringNotContainsString('confirm-password', (string) $response->headers->get('Location'));
    }

    public function test_the_sensitive_routes_check_the_gate_before_the_password(): void
    {
        // R1-31, R3-05 and R3-18 add their routes to this list (R2-20 added the merge of duplicates).
        foreach (['admin.members.roles', 'admin.members.kind', 'admin.members.by-post.update', 'admin.members.export', 'admin.members.two-factor.destroy', 'two-factor.disable', 'two-factor.regenerate-recovery-codes', 'admin.database.duplicates.confirm', 'admin.database.duplicates.merge'] as $name) {
            $middleware = array_values(Route::getRoutes()->getByName($name)->gatherMiddleware());
            $this->assertContains('password.confirm', $middleware, $name);
            $position = array_search('password.confirm', $middleware, true);
            foreach ($middleware as $i => $entry) {
                if (is_string($entry) && str_starts_with($entry, 'can:')) {
                    $this->assertLessThan($position, $i, $name.': '.$entry.' must come before the password check');
                }
            }
        }

        foreach (['admin.members.applications.approve', 'admin.members.applications.decline', 'admin.members.show', 'admin.system.test-mail', 'members.profile.email', 'two-factor.enable', 'two-factor.confirm'] as $name) {
            $this->assertNotContains('password.confirm', Route::getRoutes()->getByName($name)->gatherMiddleware(), $name);
        }
    }

    public function test_the_timeout_is_15_minutes(): void
    {
        $this->assertSame(900, config('auth.password_timeout'));
    }

    public function test_a_stored_address_on_another_site_is_not_followed_after_confirming(): void
    {
        $this->actingAs($this->admin)
            ->withSession(['url.intended' => 'https://evil.example.test/steal'])
            ->post('/members/confirm-password', ['password' => 'password'])
            ->assertRedirect(route('members'));
    }
}
