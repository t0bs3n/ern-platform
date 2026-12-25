<?php

namespace Tests\Feature\Teaching;

use App\Http\Controllers\MyLecturesController;
use App\Http\Controllers\MyLecturesLinkController;
use App\Http\Middleware\StartSessionWithoutPrivateLinks;
use App\Models\LectureProposal;
use App\Models\ProposalFeedback;
use App\Models\TeachingLog;
use App\Models\User;
use App\Support\LimitKey;
use App\Teaching\ProposalLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use ReflectionMethod;
use Tests\TestCase;

/** R3-15: the speaker's private link. The token is the only key and is kept out of the session, the page, the log and the cache. */
class MyLecturesLinkTest extends TestCase
{
    use MakesMyLectures;
    use RefreshDatabase;

    private function path(string $token): string
    {
        return '/teaching/my-lectures/'.$token;
    }

    public function test_a_valid_token_opens_its_proposal(): void
    {
        [$proposal, $token] = $this->proposalWithToken(['title' => 'An invented lecture on pacing']);
        LectureProposal::factory()->create(['title' => 'Another invented lecture']);

        $this->get($this->path($token))->assertOk()
            ->assertSee('An invented lecture on pacing')->assertDontSee('Another invented lecture')
            ->assertSee('My lectures');
    }

    public function test_a_wrong_token_gives_404_with_the_form(): void
    {
        config(['ern.lecture_team_email' => 'team@example.test']);
        $token = str_repeat('a', 48);

        $response = $this->get($this->path($token))->assertNotFound()
            ->assertSee('This link does not work anymore.')->assertSee('Lost your link?')->assertSee('Send me my link again')
            ->assertSee('<title>Link not valid', false);
        $html = $response->getContent();

        // The form posts to the fixed address: the token of the page is nowhere in the body.
        $this->assertStringContainsString('action="'.route('teaching.my-lectures.link').'"', $html);
        $this->assertStringNotContainsString($token, $html);
        $this->assertStringNotContainsString('Write to the lecture team at', $html);
    }

    public function test_an_old_token_gives_404_after_a_new_link_was_issued(): void
    {
        [$proposal, $old] = $this->proposalWithToken();
        $new = ProposalLink::issue($proposal);

        $this->get($this->path($old))->assertNotFound();
        $this->post($this->path($old), ['do' => 'withdraw'])->assertNotFound();
        $this->get($this->path($new))->assertOk();
        $this->assertNull($proposal->fresh()->outcome);
    }

    public function test_a_token_of_the_wrong_shape_gives_the_normal_404(): void
    {
        foreach ([str_repeat('a', 47), str_repeat('a', 49), str_repeat('a', 47).'-', str_repeat('a', 47).'%00'] as $token) {
            $this->get($this->path($token))->assertNotFound()->assertDontSee('This link does not work anymore.');
        }
    }

    public function test_the_private_page_sends_no_store_no_referrer_and_noindex(): void
    {
        [, $token] = $this->proposalWithToken();
        $this->withSession([]);

        foreach (['local', 'production'] as $env) {
            $this->app['env'] = $env;
            $nonsense = $this->post($this->path($token), ['do' => 'nonsense', '_token' => csrf_token()]);
            $nonsense->assertRedirect();
            $answers = [
                $this->get($this->path($token)),
                $this->get($this->path(str_repeat('b', 48))),
                $this->get('/teaching/my-lectures'),
                $nonsense,
            ];
            foreach ($answers as $response) {
                $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'), $env);
                $response->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
            }
        }
    }

    public function test_the_headers_also_hold_for_a_419_and_a_429_answer(): void
    {
        [, $token] = $this->proposalWithToken();
        $this->app['env'] = 'production';

        $this->post($this->path($token), ['do' => 'withdraw'])->assertStatus(419)
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        for ($i = 0; $i < 60; $i++) {
            $this->get($this->path($token));
        }
        $this->get($this->path($token))->assertStatus(429)
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    public function test_other_pages_keep_the_site_referrer_policy(): void
    {
        $this->get('/teaching')->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $this->get('/teaching/propose')->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $this->get('/teaching/guide')->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $this->app['env'] = 'production';
        $this->get('/teaching')->assertHeaderMissing('X-Robots-Tag');
    }

    public function test_the_page_shows_the_do_not_forward_line(): void
    {
        [, $token] = $this->proposalWithToken();

        $this->get($this->path($token))->assertSee('Anyone with this link can see and change this proposal. Do not forward it.');
    }

    public function test_the_token_is_not_in_the_page_body(): void
    {
        [$proposal, $token] = $this->proposalWithToken(['step' => 1]);
        $html = $this->get($this->path($token))->assertOk()->getContent();
        $this->assertStringNotContainsString($token, $html);
        $this->assertStringNotContainsString('my-lectures/', $html);
        $this->assertStringContainsString('name="do" value="withdraw"', $html);
        $this->assertDoesNotMatchRegularExpression('/<form[^>]*\saction=/', $html);

        $proposal->forceFill(['outcome' => 'needs_changes', 'outcome_at' => now()])->save();
        $html = $this->get($this->path($token))->assertOk()->getContent();
        $this->assertStringNotContainsString($token, $html);
        $this->assertDoesNotMatchRegularExpression('/<form[^>]*\saction=/', $html);
        $this->assertStringContainsString('name="do" value="revise"', $html);

        $this->get($this->path($token))->assertDontSee($token, false);
    }

    public function test_the_token_is_not_in_the_session_after_get_and_post(): void
    {
        config(['session.driver' => 'database']);
        [$proposal, $token] = $this->proposalWithToken(['step' => 1]);
        $session = $this->withSession([]);

        $this->get($this->path($token))->assertOk();
        // The page the visitor came from is kept, not the private link.
        $this->get('/teaching')->assertOk();
        $this->get($this->path($token))->assertOk();
        $this->post($this->path($token), ['do' => 'revise', '_token' => csrf_token()])->assertRedirect($this->path($token));
        $this->post($this->path($token), ['do' => 'withdraw', '_token' => csrf_token()])->assertRedirect($this->path($token));

        $this->assertGreaterThan(0, DB::table('sessions')->count(), 'No session row was written, so this check could not fail.');
        foreach (DB::table('sessions')->get() as $row) {
            $text = json_encode($row).base64_decode((string) $row->payload);
            $this->assertStringNotContainsString($token, $text);
            $this->assertStringNotContainsString('my-lectures/', $text);
        }
        $this->assertStringNotContainsString($token, json_encode(session()->all()));
        $this->assertSame(url('/teaching'), session('_previous.url'));
    }

    public function test_the_previous_address_is_still_kept_for_other_pages(): void
    {
        $this->get('/teaching/propose')->assertOk();
        $this->assertSame(url('/teaching/propose'), session('_previous.url'));
        $this->post('/teaching/propose', ['title' => ''])->assertRedirect(url('/teaching/propose'));

        $this->get('/members/forgot-password')->assertOk();
        $this->assertSame(url('/members/forgot-password'), session('_previous.url'));
    }

    public function test_the_token_is_not_in_the_log_or_teaching_log_or_cache_or_jobs(): void
    {
        Log::spy();
        [$proposal, $token] = $this->proposalWithToken(['step' => 1]);
        $this->get($this->path($token));
        $this->post($this->path($token), ['do' => 'withdraw']);
        $this->get($this->path(str_repeat('z', 48)));

        foreach (['info', 'debug', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'] as $level) {
            Log::shouldNotHaveReceived($level);
        }
        foreach (['teaching_log', 'jobs', 'failed_jobs'] as $table) {
            $this->assertStringNotContainsString($token, json_encode(DB::table($table)->get()));
        }
        $store = Cache::getStore();
        $this->assertStringNotContainsString($token, json_encode((new \ReflectionProperty($store, 'storage'))->getValue($store)));
    }

    public function test_the_token_parameters_are_marked_sensitive(): void
    {
        $methods = [
            new ReflectionMethod(ProposalLink::class, 'find'),
            new ReflectionMethod(ProposalLink::class, 'url'),
            new ReflectionMethod(MyLecturesLinkController::class, 'show'),
            new ReflectionMethod(MyLecturesLinkController::class, 'act'),
            new ReflectionMethod(MyLecturesLinkController::class, 'own'),
        ];
        foreach ($methods as $method) {
            $param = collect($method->getParameters())->first(fn ($p) => $p->getName() === 'token');
            $this->assertNotNull($param);
            $this->assertCount(1, $param->getAttributes(\SensitiveParameter::class), $method->class.'::'.$method->name);
        }
    }

    public function test_the_controllers_of_my_lectures_never_use_back(): void
    {
        foreach ([MyLecturesController::class, MyLecturesLinkController::class] as $class) {
            $source = (string) file_get_contents((new \ReflectionClass($class))->getFileName());
            $this->assertDoesNotMatchRegularExpression('/back\(|previous\(|->back\b|Log::/', $source, $class);
        }
    }

    public function test_a_get_changes_no_row(): void
    {
        [$proposal, $token] = $this->proposalWithToken(['step' => 2]);
        ProposalFeedback::forceCreate(['lecture_proposal_id' => $proposal->id, 'body' => 'An invented remark.']);
        $before = [$this->snapshotOf($proposal), DB::table('proposal_feedback')->get()->all(), DB::table('teaching_log')->count()];

        $this->get($this->path($token))->assertOk();
        $this->get($this->path($token))->assertOk();
        $this->get('/teaching/my-lectures')->assertOk();

        $this->assertEquals($before, [$this->snapshotOf($proposal), DB::table('proposal_feedback')->get()->all(), DB::table('teaching_log')->count()]);
    }

    public function test_a_posted_proposal_id_is_ignored(): void
    {
        [$a, $tokenA] = $this->proposalWithToken(['step' => 1]);
        [$b] = $this->proposalWithToken(['step' => 1]);
        $user = User::factory()->create();

        $this->post($this->path($tokenA), [
            'do' => 'withdraw', 'id' => $b->id, 'proposal_id' => $b->id, 'user_id' => $user->id, 'step' => 7, 'outcome' => 'declined',
            'name' => 'Someone Else', 'email' => 'else@example.test', 'internal_notes' => 'x', 'token_hash' => 'y',
        ])->assertRedirect($this->path($tokenA));

        $this->assertSame('withdrawn', $a->fresh()->outcome);
        $this->assertNull($b->fresh()->outcome);
        $this->assertSame(1, $a->fresh()->step);
        $this->assertNull($a->fresh()->user_id);
        $this->assertNotSame('Someone Else', $a->fresh()->name);
        $this->assertNull($a->fresh()->internal_notes);
        $this->assertNotSame('y', $a->fresh()->token_hash);
    }

    public function test_a_post_without_csrf_is_refused_with_419(): void
    {
        [$proposal, $token] = $this->proposalWithToken(['step' => 1]);
        // The test run switches the check off; switch it back on for this request.
        $this->app->instance('env', 'staging');

        $this->post($this->path($token), ['do' => 'withdraw'])->assertStatus(419);
        $this->assertNull($proposal->fresh()->outcome);
    }

    public function test_an_unknown_do_value_or_a_list_gives_a_validation_message_not_an_error_page(): void
    {
        [$proposal, $token] = $this->proposalWithToken(['step' => 1]);

        foreach ([[], ['do' => 'delete'], ['do' => ['withdraw']], ['do' => 'revise', 'title' => ['x'], 'level' => ['x']]] as $post) {
            $before = $this->snapshotOf($proposal);
            $this->post($this->path($token), $post)->assertRedirect($this->path($token));
            $this->assertSame($before, $this->snapshotOf($proposal));
            $this->get($this->path($token))->assertOk();
        }
        $this->post($this->path($token), [])->assertSessionHasErrors(['do' => 'This field is needed.']);
    }

    public function test_the_link_limit_is_60_a_minute_per_network_and_ipv6_counts_by_56_block(): void
    {
        [, $token] = $this->proposalWithToken();

        for ($i = 0; $i < 60; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:2::'.dechex($i + 1)])->get($this->path($token))->assertOk();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:2::ffff'])->get($this->path($token))->assertStatus(429);
        // Another network is not affected, and neither is another address of the site.
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:300::1'])->get($this->path($token))->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])->get($this->path($token))->assertOk();
        // The key holds no readable address and no token.
        $this->assertStringNotContainsString($token, LimitKey::for('my-lectures-net', '2001:db8:1:2::/56'));
    }

    public function test_the_limit_counts_gets_and_posts_together(): void
    {
        [, $token] = $this->proposalWithToken();

        for ($i = 0; $i < 30; $i++) {
            $this->get($this->path($token))->assertOk();
            $this->post($this->path($token), ['do' => 'x']);
        }
        $this->post($this->path($token), ['do' => 'x'])->assertStatus(429);
    }

    public function test_the_feeds_still_run_without_a_session(): void
    {
        // The feeds remove the framework's session start; the subclass must be removed with it.
        $response = $this->get('/feed/news.xml')->assertOk();
        $this->assertNull(collect($response->headers->getCookies())->first(fn ($c) => str_contains($c->getName(), 'session')));
        $this->assertFalse($this->app['router']->getRoutes()->getByName('feed.news')->gatherMiddleware() === []);
        $this->assertNotContains(StartSessionWithoutPrivateLinks::class, $this->app['router']->gatherRouteMiddleware($this->app['router']->getRoutes()->getByName('feed.news')));
    }

    public function test_the_private_route_has_the_throttle_and_the_pattern(): void
    {
        $route = $this->app['router']->getRoutes()->getByName('teaching.my-lectures.private');
        $this->assertContains('throttle:my-lectures-link', $route->gatherMiddleware());
        $this->assertSame(ProposalLink::TOKEN_PATTERN, $route->wheres['token']);
        $this->assertSame(0, TeachingLog::count());
    }
}
