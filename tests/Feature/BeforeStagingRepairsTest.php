<?php

namespace Tests\Feature;

use App\Backup\BeforeRestore;
use App\Conference\DecisionSendFailed;
use App\Enums\Role;
use App\Http\Middleware\CleanBrokenInput;
use App\Mail\MemberMailingMail;
use App\Members\ActivationLink;
use App\Members\StillMember;
use App\Models\Conference;
use App\Models\Event;
use App\Models\MembershipApplication;
use App\Models\News;
use App\Models\SubmissionReview;
use App\Models\User;
use App\Support\LimitKey;
use App\Support\OwnAddresses;
use Database\Seeders\ContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Support\SendsDecisions;
use Tests\TestCase;

/** R1-86: the repairs of the check of 25 December 2026, before the first upload to staging. */
class BeforeStagingRepairsTest extends TestCase
{
    use RefreshDatabase;
    use SendsDecisions;

    /** The whole e-mail is on the server and only the answer is missing. */
    private function silence(): TransportException
    {
        $e = new TransportException('Connection to "mail.example.test:465" timed out.');
        $e->appendDebug("> DATA\r\n< 354 go ahead\r\n> .\r\n");

        return $e;
    }

    /** After a restore the database gives the same number to somebody else: the old link must not set their password. */
    public function test_an_activation_link_does_not_work_for_another_member_with_the_same_number(): void
    {
        $member = User::factory()->create(['email' => 'first.person@example.test', 'password' => null]);
        $link = ActivationLink::for($member);
        $this->get($link)->assertOk()->assertSee('Set password and sign in');

        $member->forceFill(['email' => 'second.person@example.test'])->save();

        $this->get($link)->assertDontSee('Set password and sign in');
        $this->post($link, ['password' => 'an-invented-password-1', 'password_confirmation' => 'an-invented-password-1']);
        $this->assertNull($member->fresh()->password);
        $without = URL::temporarySignedRoute('members.activate', now()->addDay(), ['user' => $member->id]);
        $this->get($without)->assertDontSee('Set password and sign in');
    }

    public function test_an_unconfirmed_decision_e_mail_is_not_sent_again_by_itself(): void
    {
        $this->setUpSending();
        $this->saved();
        $this->transport->failure = fn () => $this->silence();

        $this->actingAs($this->editor)->from($this->base())->post($this->sendUrl(), $this->seen());

        $this->assertNull(DB::table('submission_decisions')->value('sent_at'));
        $this->assertStringContainsString('may have arrived', DecisionSendFailed::UNCLEAR);

        $this->actingAs($this->editor)->post($this->sendAllUrl());
        $this->artisan('ern:send-decisions');
        $this->transport->failure = null;
        $this->travel(5)->minutes();
        $this->artisan('ern:send-decisions');
        $this->assertSame([], $this->transport->messages);
    }

    public function test_two_people_who_forget_the_address_do_not_lock_each_other_out(): void
    {
        foreach (['/join', '/members/forgot-password'] as $n => $url) {
            for ($i = 1; $i <= 6; $i++) {
                $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.($n * 20 + $i)])->post($url, ['email' => ''])->assertStatus(302);
            }
        }
    }

    public function test_a_list_as_token_of_a_password_link_is_no_server_error(): void
    {
        $member = User::factory()->create();
        app('auth.password.broker')->createToken($member);
        $this->post('/members/reset-password', ['token' => ['x'], 'email' => $member->email, 'password' => 'an-invented-password-1', 'password_confirmation' => 'an-invented-password-1'])
            ->assertStatus(302);
    }

    public function test_a_line_break_counts_once_as_in_the_browser_and_huge_pages_are_ignored(): void
    {
        $this->seed(ContentSeeder::class);
        $this->get('/news?page=99999999999999999999')->assertOk();
        $member = User::factory()->create();
        $this->actingAs($member);
        $text = str_repeat("a\r\n", 5);
        $this->app['router']->post('/_repairs', fn () => response()->json(['length' => mb_strlen(request()->input('t'))]))->middleware('web');
        $this->post('/_repairs', ['t' => $text])->assertJson(['length' => 9]);
    }

    public function test_a_wrong_method_shows_a_page_of_the_site(): void
    {
        $this->get('/members/sign-out')->assertStatus(405)->assertSee('Esports Research Network')->assertDontSee('Whoops');
    }

    public function test_a_new_password_ends_a_request_for_another_address(): void
    {
        $member = User::factory()->create(['pending_email' => 'thief@example.test', 'pending_email_requested_at' => now()]);
        $token = app('auth.password.broker')->createToken($member);

        $this->post('/members/reset-password', ['token' => $token, 'email' => $member->email, 'password' => 'an-invented-password-1', 'password_confirmation' => 'an-invented-password-1'])
            ->assertSessionHasNoErrors();

        $this->assertNull($member->fresh()->pending_email);
        $this->assertNull($member->fresh()->pending_email_requested_at);
    }

    public function test_nothing_is_saved_on_an_account_that_was_just_ended(): void
    {
        $member = User::factory()->create();
        DB::table('users')->where('id', $member->id)->update(['membership_ended_at' => now()]);
        $this->expectException(NotFoundHttpException::class);
        DB::transaction(fn () => StillMember::lock($member));
    }

    /** @return array<string, array{string, bool}> */
    public static function addresses(): array
    {
        return [
            'the site itself' => ['https://ern.example/ernc20', true],
            'with www' => ['https://www.ern.example/ernc20', true],
            'in capitals' => ['https://WWW.ERN.example/ernc20', true],
            'another site' => ['https://ern.example.evil.example/x', false],
            'a subdomain' => ['https://papers.ern.example/x', false],
        ];
    }

    #[DataProvider('addresses')]
    public function test_a_link_to_the_old_website_is_known_after_the_move(string $url, bool $own): void
    {
        config(['app.url' => 'https://ern.example']);

        $this->assertSame($own, OwnAddresses::isOwnDomain($url));
    }

    public function test_the_summary_link_of_a_past_conference_goes_when_it_would_lead_in_a_circle(): void
    {
        Conference::factory()->create(['status' => Conference::PAST, 'slug' => 'ernc20', 'name' => 'ERNC20', 'old_summary_url' => 'https://www.old-site.example/ernc20-summary']);
        config(['app.url' => 'https://ern.example']);
        $this->get('/conferences/ernc20')->assertOk()->assertSee('https://www.old-site.example/ernc20-summary');

        config(['app.url' => 'https://old-site.example']);
        $this->get('/conferences/ernc20')->assertOk()->assertDontSee('old-site.example/ernc20-summary');
    }

    public function test_the_redirect_of_an_old_address_is_not_kept_for_good(): void
    {
        $answer = $this->get('/getinvolved');

        $this->assertTrue($answer->isRedirection());
        $this->assertStringContainsString('no-cache', (string) $answer->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $answer->headers->get('Cache-Control'));
    }

    public function test_deleted_news_do_not_come_back_with_a_second_first_load(): void
    {
        $this->seed(ContentSeeder::class);
        $count = News::count();
        $this->assertGreaterThan(10, $count);
        News::query()->orderBy('id')->first()->delete();

        $this->seed(ContentSeeder::class);

        $this->assertSame($count - 1, News::count());
    }

    public function test_an_event_cannot_begin_in_the_hour_that_does_not_exist(): void
    {
        $editor = User::factory()->withRoles(Role::Editor)->create();
        $form = ['title' => 'Night event (example)', 'kind' => 'Association', 'all_day' => '0', 'date' => '2027-03-28', 'start_time' => '02:30', 'end_time' => '04:00', 'timezone' => 'Europe/Berlin', 'status' => 'published'];

        $this->actingAs($editor)->post('/admin/content/events', $form)->assertSessionHasErrors('start_time');
        $this->assertSame(0, Event::count());
    }

    public function test_line_breaks_stay_in_the_e_mail_to_all_members(): void
    {
        $this->assertMatchesRegularExpression('~Room 1<br>\s*Room 2~', (string) MemberMailingMail::htmlBody("Room 1\nRoom 2"));
        $this->assertStringContainsString('&lt;b&gt;', (string) MemberMailingMail::htmlBody("<b>x</b>\ny"));
    }

    public function test_the_pages_say_when_only_an_admin_can_decide(): void
    {
        $this->setUpDecisions();
        $this->finished();
        $list = '/admin/conference/ernc28/submissions';
        $this->actingAs($this->admin)->get($list)->assertOk()->assertDontSee('Decided by an admin');

        // The only final editor handed back a review because of a conflict (R5-45).
        DB::table('submission_editor_conflicts')->insert(['submission_id' => $this->submission->id, 'user_id' => $this->editor->id]);

        $this->get($list)->assertOk()->assertSee('Decided by an admin');
        $this->get($this->base())->assertOk()->assertSee('Decided by an admin.');
        $this->get('/admin')->assertOk()->assertSee('1 submission waits for a decision by an admin, because the final editor has a conflict of interest')
            ->assertDontSee('has all its reviews and waits for a decision');
        $this->assertSame(1, SubmissionReview::count());

        // A second final editor without a conflict can decide.
        User::factory()->withRoles(Role::FinalEditor)->create();
        $this->get($list)->assertOk()->assertDontSee('Decided by an admin');
    }

    public function test_a_new_server_does_not_claim_to_know_what_was_there_before(): void
    {
        $known = fn (): bool => (bool) (new \ReflectionMethod(BeforeRestore::class, 'collect'))->invoke(app(BeforeRestore::class), false, false)['known'];
        $this->assertFalse($known());

        User::factory()->create();
        $this->assertTrue($known());
    }

    /** The second of two presses waits until the first is stored, and then finds it. */
    public function test_the_same_application_twice_at_one_moment_is_stored_once(): void
    {
        Mail::fake();
        $form = ['first_name' => 'Ada', 'last_name' => 'Example', 'email' => 'ada@example.test'];
        $stored = fn (): int => MembershipApplication::query()->where('email', $form['email'])->count();
        $first = MembershipApplication::factory()->make($form);
        $lock = Cache::lock(LimitKey::for('once-join', LimitKey::email($form['email'])), 300);
        $this->assertTrue($lock->get());
        // While this one waits for the lock, the first one is stored and lets go.
        Sleep::fake();
        Sleep::whenFakingSleep(function () use ($first, $lock): void {
            if (! $first->exists) {
                $first->forceFill(['agreed_at' => now(), 'status' => MembershipApplication::OPEN])->save();
                $lock->release();
            }
        });

        $this->post('/join', $form + ['institution' => 'Example University (example)', 'country' => 'Norway', 'city' => 'Kristiansand', 'career_stage' => 'PhD student', 'interests' => 'Esports', 'agree' => '1'])
            ->assertSessionHasNoErrors()->assertRedirect('/join');

        Sleep::assertSleptTimes(1);
        $this->assertSame(1, $stored());
    }

    /** The port of the address goes into the links of e-mails, so only the site's own port is taken. */
    public function test_a_foreign_port_in_the_address_is_refused_on_the_server(): void
    {
        config(['app.url' => 'https://ern.example']);
        $answer = function (string $host): int {
            $request = Request::create('https://ern.example/', 'GET');
            $request->headers->set('Host', $host);
            try {
                return app(CleanBrokenInput::class)->handle($request, fn () => response('ok'))->getStatusCode();
            } catch (HttpException $e) {
                return $e->getStatusCode();
            }
        };
        $this->app['env'] = 'production';
        foreach (['ern.example' => 200, 'ern.example:443' => 200, 'ern.example:80' => 400, 'ern.example:8443' => 400, 'ern.example:00' => 400] as $host => $status) {
            $this->assertSame($status, $answer($host), $host);
        }
    }

    /** Half past midnight in Germany is still the day before in UTC. The post carries the German day, also after it is saved again. */
    public function test_news_of_the_first_hour_carry_the_german_day(): void
    {
        $this->travelTo('2027-03-10 23:30:00');
        $editor = User::factory()->withRoles(Role::Editor)->create();
        $form = ['title' => 'Quokka news', 'category' => 'News', 'summary' => 'Short.', 'body' => 'Text.', 'status' => News::PUBLISHED, 'published_at' => '2027-03-11'];
        $this->actingAs($editor)->post('/admin/content/news', $form)->assertSessionHasNoErrors();
        $post = News::where('title', 'Quokka news')->sole();

        $this->get('/news/'.$post->slug)->assertOk()->assertSee('11 March 2027')->assertDontSee('10 March 2027');
        foreach (['/news', '/', '/members', '/admin/content'] as $page) {
            $this->get($page)->assertOk()->assertSee('11 Mar 2027')->assertDontSee('10 Mar 2027');
        }
        $this->get('/admin/content/news/'.$post->id)->assertOk()->assertSee('value="2027-03-11"', false);

        $this->travel(3)->hours();
        $this->put('/admin/content/news/'.$post->id, $form)->assertSessionHasNoErrors();
        $this->assertSame('2027-03-10 23:30:00', $post->fresh()->published_at->toDateTimeString());
    }

    public function test_the_day_of_news_follows_summer_time(): void
    {
        foreach (['2027-07-01 21:59:00' => '2027-07-01', '2027-07-01 22:00:00' => '2027-07-02', '2027-03-27 23:00:00' => '2027-03-28', '2027-03-28 22:00:00' => '2027-03-29', '2027-10-31 22:59:00' => '2027-10-31'] as $utc => $day) {
            $this->assertSame($day, (new News)->forceFill(['published_at' => $utc])->day()->toDateString(), $utc);
        }
    }
}
