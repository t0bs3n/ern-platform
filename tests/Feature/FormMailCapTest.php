<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\ApplicationDeclined;
use App\Mail\ApplicationReceived;
use App\Mail\MemberInvitation;
use App\Mail\PasswordWasReset;
use App\Mail\WelcomeMember;
use App\Members\ActivationLink;
use App\Models\MembershipApplication;
use App\Models\User;
use App\Support\FormMailCap;
use Illuminate\Cache\RateLimiter;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter as RateLimiterFacade;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R1-45: the join, password and activation forms share one daily cap for their e-mails. Invented people only. */
class FormMailCapTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->travelTo(Carbon::parse('2027-02-10 12:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    private function cap(mixed $value): void
    {
        config(['ern.form_mails_per_day' => $value]);
    }

    private function join(string $email = 'nora.test@example.test', array $extra = []): TestResponse
    {
        return $this->post('/join', $extra + [
            'first_name' => 'Nora', 'last_name' => 'Test', 'email' => $email, 'institution' => 'Example University (example)',
            'country' => 'Norway', 'city' => 'Kristiansand', 'career_stage' => 'PhD student', 'interests' => 'Esports psychology',
            'discord_name' => 'nora.test', 'agree' => '1',
        ]);
    }

    private function newLink(User $member): TestResponse
    {
        parse_str((string) parse_url(ActivationLink::for($member), PHP_URL_QUERY), $query);

        return $this->post(route('members.activate.resend', $member), ['expires' => $query['expires'], 'hash' => $query['hash'], 'signature' => $query['signature']]);
    }

    public function test_join_reset_and_activation_share_one_cap(): void
    {
        $this->cap(3);
        $member = User::factory()->create(['email' => 'member@example.test']);
        $new = User::factory()->withoutPassword()->unverified()->create();

        $this->join();
        $this->post('/members/forgot-password', ['email' => $member->email]);
        $this->newLink($new);
        $this->assertSame(3, FormMailCap::sentToday());
        Mail::assertSentCount(3);
        $this->assertNull(FormMailCap::heldSentence());

        $this->join('second@example.test');
        $this->post('/members/forgot-password', ['email' => User::factory()->create()->email]);
        $this->newLink(User::factory()->withoutPassword()->unverified()->create());

        Mail::assertSentCount(3);
        $this->assertSame(3, FormMailCap::sentToday());
        $this->assertStringContainsString('Not sent today: 3. Not sent yesterday: 0.', (string) FormMailCap::heldSentence());
    }

    public function test_above_the_cap_an_application_is_stored_and_the_answer_is_the_same(): void
    {
        $this->cap(1);
        $first = $this->join();
        $second = $this->join('second@example.test');

        $this->assertSame([$first->getStatusCode(), $first->headers->get('Location')], [$second->getStatusCode(), $second->headers->get('Location')]);
        $second->assertSessionHas('joined', 'Nora')->assertSessionHasNoErrors();
        $this->assertSame(2, MembershipApplication::query()->where('status', MembershipApplication::OPEN)->count());
        Mail::assertSent(ApplicationReceived::class, 1);
    }

    public function test_above_the_cap_the_password_form_answers_the_same_for_a_known_and_an_unknown_address(): void
    {
        $this->cap(1);
        FormMailCap::allow();
        $member = User::factory()->create(['email' => 'member@example.test']);

        $answers = array_map(function (string $email): array {
            $answer = $this->from('/members/forgot-password')->post('/members/forgot-password', ['email' => $email])->assertSessionHasNoErrors();

            return [$answer->getStatusCode(), $answer->headers->get('Location'), session('status')];
        }, [$member->email, 'nobody@example.test']);

        $this->assertSame($answers[0], $answers[1]);
        Mail::assertNothingSent();
    }

    public function test_above_the_cap_a_new_activation_link_answers_the_same_and_sends_nothing(): void
    {
        $this->cap(1);
        $below = $this->newLink(User::factory()->withoutPassword()->unverified()->create());
        $above = $this->newLink(User::factory()->withoutPassword()->unverified()->create());

        $this->assertSame([200, 200], [$below->getStatusCode(), $above->getStatusCode()]);
        $above->assertViewIs('members.activate-problem')->assertViewHas('state', 'sent');
        Mail::assertSent(WelcomeMember::class, 1);
    }

    /** The answer must not take longer when an e-mail goes out. */
    public function test_the_new_activation_link_is_sent_after_the_answer(): void
    {
        $before = null;
        Event::listen(RequestHandled::class, function () use (&$before): void {
            $before = Mail::sent(WelcomeMember::class)->count();
        });

        $this->newLink(User::factory()->withoutPassword()->unverified()->create());

        $this->assertSame(0, $before);
        Mail::assertSent(WelcomeMember::class, 1);
    }

    public function test_what_sends_no_mail_does_not_count(): void
    {
        $member = User::factory()->create(['email' => 'member@example.test']);
        $this->post('/members/forgot-password', ['email' => 'nobody@example.test']);
        $this->join($member->email);
        $this->join('robot@example.test', ['website' => 'https://robot.example.test']);
        $this->newLink($member);

        Mail::assertNothingSent();
        $this->assertSame(0, FormMailCap::sentToday());
    }

    public function test_the_decisions_of_an_admin_are_not_counted_and_not_stopped(): void
    {
        $this->cap(1);
        FormMailCap::allow();
        $admin = User::factory()->withRoles(Role::Admin)->create();
        [$yes, $no] = MembershipApplication::factory()->count(2)->create();

        $this->actingAs($admin)->post(route('admin.members.applications.approve', $yes), ['kind' => 'ordinary', 'membership_kind' => 'ordinary'])->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('admin.members.applications.decline', $no))->assertSessionHasNoErrors();

        Mail::assertSent(WelcomeMember::class, 1);
        Mail::assertSent(ApplicationDeclined::class, 1);
        $this->assertSame(1, FormMailCap::sentToday());
    }

    public function test_the_count_starts_again_at_midnight_utc(): void
    {
        $this->cap(1);
        $this->travelTo(Carbon::parse('2027-02-10 23:59:59', 'UTC'));
        $this->assertSame([true, false], [FormMailCap::allow(), FormMailCap::allow()]);

        $this->travelTo(Carbon::parse('2027-02-11 00:00:00', 'UTC'));
        $this->assertSame(0, FormMailCap::sentToday());
        $this->assertStringContainsString('Not sent today: 0. Not sent yesterday: 1.', (string) FormMailCap::heldSentence());
        $this->assertTrue(FormMailCap::allow());

        $this->travelTo(Carbon::parse('2027-02-12 00:00:00', 'UTC'));
        $this->assertNull(FormMailCap::heldSentence());
    }

    public function test_raising_the_cap_during_the_day_works_at_once(): void
    {
        $this->cap(1);
        foreach (range(1, 5) as $i) {
            FormMailCap::allow();
        }
        $this->cap(2);

        $this->assertSame([true, false], [FormMailCap::allow(), FormMailCap::allow()]);
    }

    /** @return array<string, array{mixed, int}> */
    public static function settings(): array
    {
        return ['missing' => [null, 200], 'empty' => ['', 200], 'zero' => ['0', 200], 'below zero' => ['-5', 200], 'a word' => ['many', 200], 'a number' => ['50', 50]];
    }

    #[DataProvider('settings')]
    public function test_an_empty_or_wrong_setting_never_stops_every_mail(mixed $set, int $cap): void
    {
        $this->cap($set);

        $this->assertSame($cap, FormMailCap::cap());
    }

    public function test_the_log_gets_one_line_a_day_without_an_address(): void
    {
        $this->cap(1);
        Log::spy();
        foreach (['one@example.test', 'two@example.test', 'three@example.test'] as $email) {
            $this->join($email);
        }

        Log::shouldHaveReceived('warning')->once()->with('The daily limit for e-mails from the join, password and activation forms was reached.', ['limit' => 1]);
    }

    public function test_the_overview_and_the_system_page_tell_an_admin(): void
    {
        $this->cap(1);
        $admin = User::factory()->withRoles(Role::Admin)->create();
        $this->actingAs($admin)->get('/admin')->assertOk()->assertDontSee('The daily limit for e-mails');

        FormMailCap::allow();
        $this->actingAs($admin)->get('/admin')->assertDontSee('The daily limit for e-mails');
        FormMailCap::allow();

        $this->actingAs($admin)->get('/admin')->assertSee('The daily limit for e-mails from the join, password and activation forms was reached. Not sent today: 1. Not sent yesterday: 0. Each day starts at 00:00 UTC.');
        $this->actingAs($admin)->get('/admin/system')->assertOk()->assertSeeInOrder(['E-mails from the forms today', '1 of 1']);
    }

    public function test_nobody_but_an_admin_sees_the_line(): void
    {
        $this->cap(1);
        FormMailCap::allow();
        FormMailCap::allow();

        foreach (Role::cases() as $role) {
            if (in_array($role, [Role::Admin, Role::Member], true)) {
                continue;
            }
            $person = User::factory()->withRoles($role)->create();
            $this->actingAs($person)->get('/admin')->assertOk()->assertDontSee('The daily limit for e-mails');
            $this->actingAs($person)->get('/admin/system')->assertForbidden();
        }
        $this->actingAs(User::factory()->create())->get('/admin')->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->get('/admin')->assertRedirect('/members/sign-in');
    }

    public function test_the_notice_after_a_changed_password_and_the_invitations_go_out_above_the_cap(): void
    {
        $this->cap(1);
        $this->join();
        $member = User::factory()->create(['email' => 'member@example.test']);

        $this->post('/members/reset-password', [
            'token' => Password::createToken($member), 'email' => $member->email,
            'password' => 'a-new-password', 'password_confirmation' => 'a-new-password',
        ])->assertRedirect('/members/sign-in');
        Mail::assertSent(PasswordWasReset::class, 1);

        Sleep::fake();
        $this->app['env'] = 'production';
        config(['app.env' => 'production', 'mail.default' => 'smtp', 'mail.mailers.smtp' => ['transport' => 'array']]);
        User::factory()->withoutPassword()->create(['imported_at' => now()]);
        $this->artisan('ern:invite-members')->assertSuccessful();
        Mail::assertSent(MemberInvitation::class, 1);

        $this->assertSame(1, FormMailCap::sentToday());
        $this->assertNull(FormMailCap::heldSentence());
    }

    /** The server keeps the counters in the database, the other tests in memory. */
    public function test_the_cap_works_with_the_cache_of_the_server(): void
    {
        config(['cache.default' => 'database']);
        $this->app->forgetInstance(RateLimiter::class);
        RateLimiterFacade::clearResolvedInstances();
        $this->cap(1);

        $this->assertTrue(FormMailCap::allow());
        $this->assertFalse(FormMailCap::allow());
        $this->assertFalse(FormMailCap::allow());
        $this->assertSame(1, FormMailCap::sentToday());
        $this->assertStringContainsString('Not sent today: 2.', FormMailCap::heldSentence());
        $this->assertGreaterThan(0, DB::table('cache')->count());
    }
}
