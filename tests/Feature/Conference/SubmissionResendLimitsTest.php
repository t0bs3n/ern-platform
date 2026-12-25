<?php

namespace Tests\Feature\Conference;

use App\Conference\SubmissionLinkResender;
use App\Mail\SubmissionLinks;
use App\Models\Submission;
use App\Support\LimitKey;
use App\Teaching\ProposalLinkResender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** R5-06: the limits of "Send me my link again" for submissions: 5 an hour per network, 2 an hour per address, 50 e-mails a day on the site. */
class SubmissionResendLimitsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-03-01 09:00:00');
        Mail::fake();
    }

    private function post_(string $ip, string $email, array $more = []): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->post('/submissions/link', ['email' => $email] + $more);
    }

    public function test_five_an_hour_per_network_and_ipv6_by_56_block(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->post_('203.0.113.7', "a$i@example.test")->assertSessionHas('status');
        }
        $this->post_('203.0.113.7', 'a6@example.test')->assertRedirect('/submissions/link')
            ->assertSessionHasErrors(['limit' => 'Too many tries. Please try again in 60 minutes.']);
        $this->post_('203.0.113.8', 'a7@example.test')->assertSessionHas('status');
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->followingRedirects()->post('/submissions/link', ['email' => 'a9@example.test'])
            ->assertOk()->assertSee('Not sent.')->assertSee('Too many tries. Please try again in 60 minutes.');

        for ($i = 1; $i <= 5; $i++) {
            $this->post_('2001:db8:1:2::'.$i, "b$i@example.test")->assertSessionHas('status');
        }
        $this->post_('2001:db8:1:2:ffff::9', 'b6@example.test')->assertSessionHasErrors('limit');
        $this->post_('2001:db8:1:300::1', 'b7@example.test')->assertSessionHas('status');

        // An hour later the network is free again.
        $this->travelTo('2027-03-01 10:00:01');
        $this->post_('203.0.113.7', 'a8@example.test')->assertSessionHas('status');
    }

    public function test_two_an_hour_per_address_unknown_addresses_too(): void
    {
        $this->post_('203.0.113.1', 'nobody@example.test')->assertSessionHas('status');
        $this->post_('203.0.113.2', ' Nobody@Example.test ')->assertSessionHas('status');
        $this->post_('203.0.113.3', 'nobody@example.test')->assertSessionHasErrors('limit');
        $this->post_('203.0.113.3', 'somebody@example.test')->assertSessionHas('status');
    }

    public function test_limit_answer_independent_of_known_address(): void
    {
        Submission::factory()->create(['email' => 'known@example.test']);
        $answers = [];
        foreach (['known@example.test', 'unknown@example.test'] as $i => $email) {
            for ($n = 0; $n < 3; $n++) {
                $response = $this->post_('203.0.113.'.(10 + $i * 10 + $n), $email);
            }
            $answers[$i] = [$response->getStatusCode(), $response->headers->get('Location'), json_encode(session('errors'))];
            $this->flushSession();
        }

        $this->assertSame($answers[0], $answers[1]);
        $this->assertStringContainsString('Too many tries. Please try again in 60 minutes.', $answers[0][2]);
    }

    public function test_a_post_counts_before_validation_and_honeypot(): void
    {
        $this->post_('203.0.113.4', 'no address')->assertSessionHasErrors('email');
        $this->post_('203.0.113.4', 'no address')->assertSessionHasErrors('email');
        // Two posts with the same (wrong) address were counted: the third is stopped before it is read.
        $this->post_('203.0.113.4', 'no address')->assertSessionHasErrors('limit');

        // A robot's posts count too.
        $this->post_('203.0.113.5', 'robot@example.test', ['website' => 'x'])->assertSessionHas('status');
        $this->post_('203.0.113.6', 'robot@example.test', ['website' => 'x'])->assertSessionHas('status');
        $this->post_('203.0.113.9', 'robot@example.test')->assertSessionHasErrors('limit');
    }

    public function test_site_cap_of_50_counts_sent_emails_only(): void
    {
        // An unknown address and a robot do not use the cap up.
        SubmissionLinkResender::send('nobody@example.test');
        $this->post_('203.0.113.5', 'robot@example.test', ['website' => 'x']);
        $this->assertSame(0, RateLimiter::attempts(SubmissionLinkResender::siteKey()));

        Submission::factory()->create(['email' => 'known@example.test']);
        SubmissionLinkResender::send('known@example.test');
        $this->assertSame(1, RateLimiter::attempts(SubmissionLinkResender::siteKey()));
        Mail::assertSent(SubmissionLinks::class, 1);
    }

    public function test_at_the_cap_nothing_renewed_or_sent_same_answer_one_fixed_warning(): void
    {
        $row = Submission::factory()->create(['email' => 'known@example.test']);
        $hash = $row->fresh()->token_hash;
        for ($i = 0; $i < SubmissionLinkResender::PER_SITE_PER_DAY; $i++) {
            RateLimiter::hit(SubmissionLinkResender::siteKey(), 86400);
        }
        $logged = [];
        Log::shouldReceive('warning')->andReturnUsing(function ($message, $context = []) use (&$logged) {
            $logged[] = [$message, $context];
        });

        $this->post_('203.0.113.6', 'known@example.test')->assertRedirect('/submissions/link')
            ->assertSessionHas('status', 'If we have a submission from this address, we sent you the link.');

        Mail::assertNothingSent();
        $this->assertSame($hash, $row->fresh()->token_hash);
        $this->assertSame([['The daily limit of link e-mails for submissions was reached.', []]], $logged);
    }

    public function test_the_keys_hold_no_address(): void
    {
        // The keys of the two limits in the database cache are checked in NoAddressesStoredTest. The site key holds no value at all.
        $this->assertMatchesRegularExpression('/^submission-resend-site\|[0-9a-f]{64}$/', SubmissionLinkResender::siteKey());
        $this->assertSame(LimitKey::for('submission-resend-site'), SubmissionLinkResender::siteKey());
    }

    public function test_own_cap_separate_from_the_my_lectures_cap(): void
    {
        $this->assertNotSame(ProposalLinkResender::siteKey(), SubmissionLinkResender::siteKey());
        for ($i = 0; $i < ProposalLinkResender::PER_SITE_PER_DAY; $i++) {
            RateLimiter::hit(ProposalLinkResender::siteKey(), 86400);
        }
        Submission::factory()->create(['email' => 'known@example.test']);

        $this->post_('203.0.113.12', 'known@example.test')->assertSessionHas('status');

        Mail::assertSent(SubmissionLinks::class, 1);
    }
}
