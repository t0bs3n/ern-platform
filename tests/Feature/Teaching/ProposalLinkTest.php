<?php

namespace Tests\Feature\Teaching;

use App\Models\LectureProposal;
use App\Teaching\ProposalLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R3-14: the private link of a proposal. Only the sha256 of the token is stored. */
class ProposalLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_issue_returns_48_letters_and_digits_and_stores_the_sha256(): void
    {
        $proposal = LectureProposal::factory()->create();

        $token = ProposalLink::issue($proposal);

        $this->assertMatchesRegularExpression('/\A[A-Za-z0-9]{48}\z/', $token);
        $this->assertSame(hash('sha256', $token), $proposal->fresh()->token_hash);
        $this->assertDatabaseMissing('lecture_proposals', ['token_hash' => $token]);
    }

    public function test_find_returns_the_proposal_for_its_token(): void
    {
        $proposal = LectureProposal::factory()->create();
        LectureProposal::factory()->create();
        $token = ProposalLink::issue($proposal);

        $this->assertTrue(ProposalLink::find($token)?->is($proposal));
    }

    public function test_find_refuses_a_wrong_token_and_a_wrong_shape(): void
    {
        $proposal = LectureProposal::factory()->create();
        $token = ProposalLink::issue($proposal);
        $hash = $proposal->fresh()->token_hash;

        $this->assertNull(ProposalLink::find(str_repeat('a', 48)));
        $this->assertNull(ProposalLink::find(substr($token, 0, 47)));
        $this->assertNull(ProposalLink::find($token.'a'));
        $this->assertNull(ProposalLink::find($token."\n"));
        $this->assertNull(ProposalLink::find(substr($token, 0, 47).'-'));
        $this->assertNull(ProposalLink::find(''));
        // The stored hash itself is not a token.
        $this->assertNull(ProposalLink::find($hash));
    }

    public function test_a_new_token_makes_the_old_one_fail(): void
    {
        $proposal = LectureProposal::factory()->create();
        $old = ProposalLink::issue($proposal);
        $new = ProposalLink::issue($proposal);

        $this->assertNotSame($old, $new);
        $this->assertNull(ProposalLink::find($old));
        $this->assertTrue(ProposalLink::find($new)?->is($proposal));
    }

    public function test_the_address_is_built_on_the_configured_host(): void
    {
        config(['app.url' => 'https://staging.example.test/']);

        $this->assertSame('https://staging.example.test/teaching/my-lectures/'.str_repeat('a', 48), ProposalLink::url(str_repeat('a', 48)));
    }
}
