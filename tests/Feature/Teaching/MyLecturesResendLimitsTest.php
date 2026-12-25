<?php

namespace Tests\Feature\Teaching;

use App\Mail\MyLecturesLink;
use App\Models\LectureProposal;
use App\Support\LimitKey;
use App\Teaching\ProposalLinkResender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** R3-16: the limits of "Send me my link again": 5 an hour per network, 2 an hour per address, 50 e-mails a day on the site. */
class MyLecturesResendLimitsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function fromIp(string $ip): static
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    }

    private function post_(string $ip, string $email): TestResponse
    {
        return $this->fromIp($ip)->post('/teaching/my-lectures/link', ['email' => $email]);
    }

    public function test_five_an_hour_per_network_and_ipv6_counts_by_56_block(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->post_('203.0.113.7', "a$i@example.test")->assertSessionHas('status');
        }
        $this->post_('203.0.113.7', 'a6@example.test')->assertRedirect('/teaching/my-lectures')
            ->assertSessionHasErrors(['limit' => 'Too many tries. Please try again in 60 minutes.']);
        $this->post_('203.0.113.8', 'a7@example.test')->assertSessionHas('status');

        for ($i = 1; $i <= 5; $i++) {
            $this->post_('2001:db8:1:2::'.$i, "b$i@example.test")->assertSessionHas('status');
        }
        $this->post_('2001:db8:1:2:ffff::9', 'b6@example.test')->assertSessionHasErrors('limit');
        $this->post_('2001:db8:1:300::1', 'b7@example.test')->assertSessionHas('status');
    }

    public function test_two_an_hour_per_address_counted_for_unknown_addresses_too(): void
    {
        $this->post_('203.0.113.1', 'nobody@example.test')->assertSessionHas('status');
        $this->post_('203.0.113.2', ' Nobody@Example.test ')->assertSessionHas('status');
        $this->post_('203.0.113.3', 'nobody@example.test')->assertSessionHasErrors('limit');
        $this->post_('203.0.113.3', 'somebody@example.test')->assertSessionHas('status');
    }

    public function test_the_limit_answer_does_not_depend_on_the_address_being_known(): void
    {
        LectureProposal::factory()->create(['email' => 'known@example.test']);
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

    public function test_a_post_counts_before_validation_and_before_the_honeypot(): void
    {
        $this->post_('203.0.113.4', 'no address')->assertSessionHasErrors('email');
        $this->post_('203.0.113.4', 'no address')->assertSessionHasErrors('email');
        // Two posts with the same (wrong) address were counted: the third is stopped before it is read.
        $this->post_('203.0.113.4', 'no address')->assertSessionHasErrors('limit');
    }

    public function test_the_site_cap_of_50_emails_a_day_counts_sent_emails_only(): void
    {
        // An unknown address and a robot do not use the cap up.
        ProposalLinkResender::send('nobody@example.test');
        $this->post_('203.0.113.5', 'robot@example.test');
        $this->assertSame(0, RateLimiter::attempts(ProposalLinkResender::siteKey()));

        LectureProposal::factory()->create(['email' => 'known@example.test']);
        ProposalLinkResender::send('known@example.test');
        $this->assertSame(1, RateLimiter::attempts(ProposalLinkResender::siteKey()));
        Mail::assertSent(MyLecturesLink::class, 1);
    }

    public function test_at_the_site_cap_nothing_is_renewed_or_sent_and_the_answer_is_the_same(): void
    {
        $proposal = LectureProposal::factory()->create(['email' => 'known@example.test']);
        $hash = $proposal->fresh()->token_hash;
        for ($i = 0; $i < ProposalLinkResender::PER_SITE_PER_DAY; $i++) {
            RateLimiter::hit(ProposalLinkResender::siteKey(), 86400);
        }
        $logged = [];
        Log::shouldReceive('warning')->andReturnUsing(function ($message, $context = []) use (&$logged) {
            $logged[] = [$message, $context];
        });

        $response = $this->post_('203.0.113.6', 'known@example.test');

        $response->assertRedirect('/teaching/my-lectures')->assertSessionHas('status', 'If we have a proposal from this address, we sent you the link.');
        Mail::assertNothingSent();
        $this->assertSame($hash, $proposal->fresh()->token_hash);
        $this->assertSame([['The daily limit of link e-mails for "My lectures" was reached.', []]], $logged);
    }

    public function test_the_keys_never_hold_an_address(): void
    {
        // The keys of the two limits in the database cache are checked in NoAddressesStoredTest. The site key holds no value at all.
        $this->assertMatchesRegularExpression('/^my-lectures-resend-site\|[0-9a-f]{64}$/', ProposalLinkResender::siteKey());
        $this->assertSame(LimitKey::for('my-lectures-resend-site'), ProposalLinkResender::siteKey());
    }
}
