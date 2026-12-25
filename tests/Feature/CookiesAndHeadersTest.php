<?php

namespace Tests\Feature;

use App\Http\Controllers\ConcernController;
use App\Models\SystemValue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpFoundation\Request;
use Tests\TestCase;

/**
 * Only the session cookie is set (docs/DECISIONS.md), and every answer carries the protective headers.
 */
class CookiesAndHeadersTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        // Outside local and testing the site sets trusted hosts, and they last for the whole
        // run. Later tests use localhost, so clear them after every test of this class.
        Request::setTrustedHosts([]);
        parent::tearDown();
    }

    public function test_a_page_with_a_form_sets_only_the_session_cookie(): void
    {
        foreach (['/', '/join', '/members/sign-in'] as $address) {
            $cookies = array_map(fn ($cookie) => $cookie->getName(), $this->get($address)->headers->getCookies());

            $this->assertSame([config('session.cookie')], $cookies, $address);
        }
    }

    public function test_forms_still_need_their_csrf_token(): void
    {
        $this->get('/members/sign-in')->assertSee('name="_token"', false);

        // The test run switches the check off; switch it back on for this request.
        $this->app->instance('env', 'staging');
        $this->post('/members/sign-in', ['email' => 'a@example.test', 'password' => 'x'])->assertStatus(419);
    }

    public function test_the_live_site_over_https_tells_browsers_to_keep_using_https(): void
    {
        $this->app->instance('env', 'production');

        $this->get('https://localhost/')->assertHeader('Strict-Transport-Security', 'max-age=31536000');
        $this->get('http://localhost/')->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_only_the_live_site_may_appear_in_search_engines(): void
    {
        $this->get('/')->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $this->app->instance('env', 'staging');
        $this->get('/')->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $this->app->instance('env', 'production');
        $this->get('/')->assertHeaderMissing('X-Robots-Tag');
    }

    public function test_on_the_server_the_site_answers_only_for_its_own_address(): void
    {
        $this->app->instance('env', 'staging');
        config(['app.url' => 'https://next.esportsresearch.net']);

        $this->get('https://next.esportsresearch.net/')->assertOk();
        $this->get('https://esportsresearch.net/')->assertStatus(400);
        $this->get('https://evil.example/')->assertStatus(400);
    }

    /** R1-83: before the domain moves, live is reached at a temporary address, while APP_URL is the final one already. */
    public function test_the_temporary_address_works_for_pages_sign_in_and_the_scheduled_job_and_only_while_it_is_set(): void
    {
        $token = str_repeat('t', 64);
        $this->app->instance('env', 'production');
        config(['app.url' => 'https://esportsresearch.net', 'ern.schedule_token' => $token]);
        $this->get('https://live.esportsresearch.net/')->assertStatus(400);

        config(['ern.temporary_host' => 'live.esportsresearch.net']);
        $this->get('https://live.esportsresearch.net/')->assertOk();
        $this->get('https://live.esportsresearch.net/members/sign-in')->assertOk()->assertSee('action="https://live.esportsresearch.net/', false);
        // With a wrong token: the host is accepted, and the real scheduler does not start and leave values behind for other tests.
        $this->get('https://live.esportsresearch.net/system/run-schedule/'.str_repeat('x', 64))->assertNotFound();
        $this->assertNull(SystemValue::query()->find(SystemValue::LAST_SCHEDULED_RUN));
        $this->get('https://esportsresearch.net/')->assertOk();
        foreach (['evil.example', 'x.live.esportsresearch.net', 'next.esportsresearch.net', 'liveXesportsresearch.net', 'www.esportsresearch.net'] as $host) {
            $this->get('https://'.$host.'/')->assertStatus(400);
        }
    }

    public function test_typed_text_is_shown_again_at_the_temporary_address_too(): void
    {
        config(['app.url' => 'https://esportsresearch.net']);
        $from = fn (string $origin) => ConcernController::isSameSite(\Illuminate\Http\Request::create('https://esportsresearch.net/', 'POST', server: ['HTTP_ORIGIN' => $origin]));
        $this->assertFalse($from('https://live.esportsresearch.net'));

        config(['ern.temporary_host' => 'live.esportsresearch.net']);
        $this->assertTrue($from('https://live.esportsresearch.net'));
        $this->assertTrue($from('https://esportsresearch.net'));
        foreach (['http://live.esportsresearch.net', 'https://live.esportsresearch.net:8443', 'https://next.esportsresearch.net', 'https://evil.example', 'null'] as $origin) {
            $this->assertFalse($from($origin), $origin);
        }
    }

    public function test_a_wrong_temporary_address_opens_nothing(): void
    {
        $this->app->instance('env', 'production');
        config(['app.url' => 'https://esportsresearch.net']);
        foreach (['evil.example' => 'evil.example', '.*' => 'evil.example', 'https://live.esportsresearch.net' => 'live.esportsresearch.net', 'live.esportsresearch.net.evil.example' => 'live.esportsresearch.net.evil.example'] as $value => $host) {
            config(['ern.temporary_host' => $value]);
            $this->get('https://'.$host.'/')->assertStatus(400);
            $this->get('https://esportsresearch.net/')->assertOk();
        }
    }

    public function test_the_system_page_shows_the_version_of_the_uploaded_release(): void
    {
        $file = base_path('VERSION');
        $this->assertFileDoesNotExist($file, 'VERSION is written by the upload only.');
        file_put_contents($file, "20270101-100000-abcdef1\n");
        try {
            $this->refreshApplication();
            $this->assertSame('20270101-100000-abcdef1', config('ern.version'));
        } finally {
            unlink($file);
        }
    }

    public function test_every_answer_has_the_protective_headers(): void
    {
        foreach (['/', '/members/sign-in', '/no-such-page'] as $address) {
            $this->get($address)
                ->assertHeader('X-Frame-Options', 'DENY')
                ->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
                ->assertHeaderMissing('Strict-Transport-Security');
        }
    }

    /** R5-04: the author's submission pages pass on no address and are not indexed, whatever the answer. */
    public function test_the_submission_pages_carry_the_private_link_headers_on_every_answer(): void
    {
        $this->app['env'] = 'production';

        foreach (['/submissions/'.str_repeat('a', 48), '/submissions/short', '/submissions'] as $address) {
            $this->get($address)
                ->assertHeader('Referrer-Policy', 'no-referrer')
                ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        }
        $this->assertStringContainsString('no-store', (string) $this->get('/submissions/'.str_repeat('a', 48))->headers->get('Cache-Control'));
        $this->get('/')->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')->assertHeaderMissing('X-Robots-Tag');
    }
}
