<?php

namespace Tests\Feature\Members;

use App\Members\MembershipKind;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R8-01: who may vote follows from the kind of membership, nothing else. */
class MembershipKindRulesTest extends TestCase
{
    use RefreshDatabase;

    public function test_may_vote_is_true_only_for_an_approved_ordinary_member(): void
    {
        $this->assertTrue(MembershipKind::mayVote(User::factory()->ordinary()->create()));
    }

    public function test_may_vote_is_false_for_extraordinary_and_not_set(): void
    {
        $this->assertFalse(MembershipKind::mayVote(User::factory()->extraordinary()->create()));
        $this->assertFalse(MembershipKind::mayVote(User::factory()->create()));
    }

    public function test_may_vote_is_false_for_an_unapproved_account(): void
    {
        $this->assertFalse(MembershipKind::mayVote(User::factory()->unapproved()->ordinary()->create()));
    }

    public function test_may_vote_is_false_for_an_ended_account_even_with_kind_ordinary(): void
    {
        $member = User::factory()->ordinary()->create(['membership_ended_at' => now()]);

        $this->assertFalse(MembershipKind::mayVote($member));
    }

    public function test_may_vote_is_false_for_a_member_who_asked_to_end_the_membership(): void
    {
        $this->assertFalse(MembershipKind::mayVote(User::factory()->ordinary()->create(['membership_end_requested_at' => now()])));
        $this->assertTrue(MembershipKind::mayVote(User::factory()->ordinary()->create(['membership_end_requested_at' => null])));
    }

    public function test_honorary_does_not_change_may_vote(): void
    {
        $this->assertTrue(MembershipKind::mayVote(User::factory()->ordinary()->honorary()->create()));
        $this->assertFalse(MembershipKind::mayVote(User::factory()->extraordinary()->honorary()->create()));
        $this->assertFalse(MembershipKind::mayVote(User::factory()->honorary()->create()));
    }

    public function test_labels(): void
    {
        $this->assertSame('Ordinary member', MembershipKind::Ordinary->label());
        $this->assertSame('Extraordinary member', MembershipKind::Extraordinary->label());
        $this->assertSame('Ordinary', MembershipKind::Ordinary->short());
        $this->assertSame('Extraordinary', MembershipKind::Extraordinary->short());
        $this->assertSame('Not set', MembershipKind::labelOf(null));
        $this->assertSame('Ordinary member', MembershipKind::labelOf(MembershipKind::Ordinary));
    }
}
