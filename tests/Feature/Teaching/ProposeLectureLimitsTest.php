<?php

namespace Tests\Feature\Teaching;

use App\Models\LectureProposal;
use App\Models\User;
use App\Support\LimitKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/** R3-14: the limits of the proposal form. All people and texts are invented. */
class ProposeLectureLimitsTest extends TestCase
{
    use RefreshDatabase;

    private int $count = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->travelTo('2027-03-01 10:00');
    }

    /** @return array<string, mixed> */
    private function valid(array $override = []): array
    {
        $this->count++;

        return $override + [
            'title' => 'Invented lecture number '.$this->count, 'description' => 'An invented description.',
            'level' => 'Master', 'format' => 'Other', 'name' => 'Ada Beispiel', 'email' => 'person'.$this->count.'@example.test',
        ];
    }

    private function send(string $ip, array $data, ?User $member = null)
    {
        $caller = $member !== null ? $this->actingAs($member) : $this;

        return $caller->withServerVariables(['REMOTE_ADDR' => $ip])->post('/teaching/propose', $data);
    }

    private function net(int $n): string
    {
        return '203.0.113.'.$n;
    }

    public function test_three_proposals_an_hour_per_network(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->send($this->net(7), $this->valid())->assertSessionHasNoErrors();
        }

        $fourth = $this->valid(['title' => 'The fourth one']);
        $this->send($this->net(7), $fourth)
            ->assertRedirect('/teaching/propose')
            ->assertSessionHasErrors(['limit' => 'You have sent several proposals already. Please try again tomorrow, or write to board@esportsresearch.net.'])
            ->assertSessionHas('_old_input.title', 'The fourth one');

        $this->assertSame(3, LectureProposal::count());
        Mail::assertSentCount(3);

        // Another network is fine, and so is the same network an hour later.
        $this->send($this->net(8), $this->valid())->assertSessionHasNoErrors();
        $this->travelTo('2027-03-01 11:01');
        $this->send($this->net(7), $this->valid())->assertSessionHasNoErrors();
        $this->assertSame(5, LectureProposal::count());
    }

    public function test_an_ipv6_network_counts_as_one(): void
    {
        $this->send('2001:db8:1:2::1', $this->valid());
        $this->send('2001:db8:1:2::ffff', $this->valid());
        $this->send('2001:db8:1:2:aaaa::5', $this->valid());

        $this->send('2001:db8:1:2:bbbb::9', $this->valid())->assertSessionHasErrors('limit');
        $this->send('2001:db8:1:300::1', $this->valid())->assertSessionHasNoErrors();
        $this->assertSame(4, LectureProposal::count());
    }

    public function test_three_proposals_a_day_per_address(): void
    {
        foreach ([1, 2, 3] as $n) {
            $this->send($this->net($n), $this->valid(['email' => 'same@example.test']))->assertSessionHasNoErrors();
        }

        $this->send($this->net(4), $this->valid(['email' => 'SAME@example.test']))->assertSessionHasErrors('limit');
        $this->assertSame(3, LectureProposal::count());

        $this->travelTo('2027-03-02 10:01');
        $this->send($this->net(4), $this->valid(['email' => 'same@example.test']))->assertSessionHasNoErrors();
    }

    public function test_three_proposals_a_day_per_member(): void
    {
        $member = User::factory()->create(['email' => 'noor@example.test']);
        foreach ([1, 2, 3] as $n) {
            $this->send($this->net($n), $this->valid(), $member)->assertSessionHasNoErrors();
        }

        $this->send($this->net(4), $this->valid(), $member)->assertSessionHasErrors('limit');
        $this->assertSame(3, LectureProposal::where('user_id', $member->id)->count());

        // Another member from the same new network is fine.
        $this->send($this->net(4), $this->valid(), User::factory()->create())->assertSessionHasNoErrors();
    }

    public function test_thirty_proposals_a_day_across_the_site(): void
    {
        for ($n = 1; $n <= 30; $n++) {
            $this->send('198.51.100.'.$n, $this->valid())->assertSessionHasNoErrors();
        }
        $this->assertSame(30, LectureProposal::count());

        $this->send('198.51.100.200', $this->valid(['title' => 'The thirty-first']))
            ->assertRedirect('/teaching/propose')
            ->assertSessionHasErrors(['limit' => 'We received many proposals today. Please try again tomorrow.'])
            ->assertSessionHas('_old_input.title', 'The thirty-first');
        $this->assertSame(30, LectureProposal::count());
        Mail::assertSentCount(30);

        $this->travelTo('2027-03-02 10:01');
        $this->send('198.51.100.200', $this->valid())->assertSessionHasNoErrors();
        $this->assertSame(31, LectureProposal::count());
    }

    public function test_robots_and_duplicates_do_not_count_toward_the_site_cap(): void
    {
        for ($n = 1; $n <= 40; $n++) {
            $this->send('198.51.100.'.$n, $this->valid(['website' => 'https://spam.example']))->assertSessionHasNoErrors();
        }
        $this->assertSame(0, LectureProposal::count());
        $this->assertSame(0, RateLimiter::attempts('proposal-site'));

        $first = $this->valid(['email' => 'dup@example.test']);
        $this->send($this->net(1), $first);
        foreach ([41, 42] as $n) {
            $this->send('198.51.100.'.$n, $first)->assertSessionHasNoErrors();
        }
        $this->assertSame(1, LectureProposal::count());
        $this->assertSame(1, RateLimiter::attempts('proposal-site'));
    }

    public function test_robots_and_duplicates_count_toward_the_personal_limits(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->send($this->net(9), $this->valid(['website' => 'x']));
        }

        $this->send($this->net(9), $this->valid())->assertSessionHasErrors('limit');
        $this->assertSame(0, LectureProposal::count());
    }

    public function test_validation_errors_do_not_use_up_the_three_sends(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->send($this->net(5), $this->valid(['title' => '']))->assertSessionHasErrors(['title' => 'This field is needed.']);
        }

        $this->send($this->net(5), $this->valid())->assertSessionHasNoErrors()->assertSessionMissing('errors');
        $this->assertSame(1, LectureProposal::count());
    }

    public function test_the_flood_guard_keeps_the_input(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->send($this->net(6), $this->valid(['title' => '']));
        }

        $response = $this->send($this->net(6), $this->valid(['title' => 'Kept after the guard']));

        $response->assertRedirect('/teaching/propose')->assertSessionHas('_old_input.title', 'Kept after the guard');
        $this->assertMatchesRegularExpression('/^Too many tries\. Please try again in \d+ minutes?\.$/', session('errors')->first('limit'));
        $this->assertSame(0, LectureProposal::count());

        // The 3-an-hour limit has not been used by the 20 refused posts.
        $this->travelTo('2027-03-01 11:01');
        $this->send($this->net(6), $this->valid())->assertSessionHasNoErrors();
        $this->assertSame(1, LectureProposal::count());
    }

    public function test_the_notice_at_the_top_shows_the_refusal(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->send($this->net(3), $this->valid());
        }
        $this->send($this->net(3), $this->valid(['title' => 'Kept title']));

        $html = $this->withServerVariables(['REMOTE_ADDR' => $this->net(3)])->get('/teaching/propose')->assertOk()->getContent();
        $this->assertStringContainsString('Not sent.', $html);
        $this->assertStringContainsString('You have sent several proposals already.', $html);
        $this->assertStringContainsString('value="Kept title"', $html);
    }

    public function test_the_keys_never_hold_an_address(): void
    {
        $this->send($this->net(7), $this->valid(['email' => 'nora@example.test']));

        $this->assertSame(1, RateLimiter::attempts(LimitKey::for('proposal-net', $this->net(7))));
        $this->assertSame(1, RateLimiter::attempts(LimitKey::for('proposal-mail', 'nora@example.test')));
    }

    public function test_the_site_cap_does_not_stop_a_signed_in_member(): void
    {
        for ($n = 0; $n < 30; $n++) {
            RateLimiter::hit('proposal-site', 86400);
        }
        $this->send($this->net(1), $this->valid())->assertSessionHasErrors('limit');
        $this->send($this->net(2), $this->valid(), User::factory()->create())->assertSessionHasNoErrors();
        $this->assertSame(1, LectureProposal::count());
    }
}
