<?php

namespace Tests\Feature\Members;

use App\Enums\Role;
use App\Members\MembershipKind;
use App\Models\TeamMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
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

    private function adminView(User $member): TestResponse
    {
        $admin = User::factory()->withRoles(Role::Admin)->create();

        return $this->actingAs($admin)->get('/admin/members/'.$member->id)->assertOk();
    }

    private function boardEntry(?User $member, string $group = 'board', string $name = 'Someone Else'): TeamMember
    {
        $entry = TeamMember::create(['group' => $group, 'name' => $name, 'role_title' => 'Board Member']);
        if ($member !== null) {
            $entry->forceFill(['user_id' => $member->id])->save();
        }

        return $entry;
    }

    private const BOARD_WARNING = 'This member is on the board. The office ends with the ordinary membership (statutes § 9 (2)). Update About Us.';

    public function test_board_warning_for_extraordinary_and_not_set_with_linked_board_entry(): void
    {
        $extra = User::factory()->extraordinary()->create();
        $unset = User::factory()->create();
        $this->boardEntry($extra);
        $this->boardEntry($unset);

        $this->adminView($extra)->assertSee(self::BOARD_WARNING);
        $this->adminView($unset)->assertSee(self::BOARD_WARNING);
    }

    public function test_no_board_warning_for_ordinary_member(): void
    {
        $ordinary = User::factory()->ordinary()->create();
        $this->boardEntry($ordinary);

        $this->adminView($ordinary)->assertDontSee('This member is on the board');
    }

    public function test_no_board_warning_when_only_the_name_matches(): void
    {
        $member = User::factory()->extraordinary()->create(['first_name' => 'Rafael', 'last_name' => 'Monteiro']);
        $this->boardEntry(null, 'board', 'Rafael Monteiro');

        $this->adminView($member)->assertDontSee('This member is on the board');
    }

    public function test_no_board_warning_for_linked_volunteer_entry(): void
    {
        $member = User::factory()->extraordinary()->create();
        $this->boardEntry($member, 'governance');

        $this->adminView($member)->assertDontSee('This member is on the board');
    }

    public function test_board_warning_only_for_open_terms(): void
    {
        $open = User::factory()->extraordinary()->create();
        $today = User::factory()->extraordinary()->create();
        $ended = User::factory()->extraordinary()->create();
        $this->boardEntry($open)->forceFill(['term_from' => '2020-01-01', 'term_until' => null])->save();
        $this->boardEntry($today)->forceFill(['term_until' => TeamMember::today()])->save();
        $this->boardEntry($ended)->forceFill(['term_until' => now(config('ern.event_timezone'))->subDay()->toDateString()])->save();

        $this->adminView($open)->assertSee(self::BOARD_WARNING);
        $this->adminView($today)->assertSee(self::BOARD_WARNING);
        $this->adminView($ended)->assertDontSee('This member is on the board');
    }
}
