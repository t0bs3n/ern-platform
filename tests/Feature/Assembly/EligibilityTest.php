<?php

namespace Tests\Feature\Assembly;

use App\Assembly\Eligibility;
use App\Models\Assembly;
use App\Models\AssemblyAttendance;
use App\Models\AssemblyVote;
use App\Models\AssemblyVoter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** R8-11: who may vote, one test per reason. Invented members only. */
class EligibilityTest extends TestCase
{
    use MakesAssemblies;
    use RefreshDatabase;

    private Assembly $assembly;

    private AssemblyVote $vote;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assembly = $this->assembly(Assembly::OPEN);
        $this->vote = $this->vote($this->assembly);
    }

    private function check(User $member, ?AssemblyVote $vote = null): ?string
    {
        return (new Eligibility)->check($member, ($vote ?? $this->vote)->fresh());
    }

    public function test_a_present_ordinary_member_may_vote(): void
    {
        $this->assertNull($this->check($this->voter($this->assembly)));
    }

    public function test_a_vote_that_is_draft_closed_confirmed_or_canceled_is_not_open(): void
    {
        $member = $this->voter($this->assembly);
        foreach ([AssemblyVote::DRAFT, AssemblyVote::CLOSED, AssemblyVote::CONFIRMED, AssemblyVote::CANCELED] as $status) {
            $vote = $this->vote($this->assembly, $status);
            $this->assertSame('This vote is not open.', $this->check($member, $vote), $status);
        }
    }

    public function test_an_open_vote_of_an_assembly_that_is_not_open_is_refused(): void
    {
        $member = $this->voter($this->assembly);
        foreach ([Assembly::INVITED, Assembly::ENDED, Assembly::CANCELED, Assembly::DRAFT] as $status) {
            $this->assembly->forceFill(['status' => $status])->save();
            $this->assertSame('This vote is not open.', $this->check($member), $status);
        }
    }

    public function test_an_extraordinary_member_is_refused(): void
    {
        $member = User::factory()->extraordinary()->create();
        $this->attend($this->assembly, $member);
        $this->assertSame('Only ordinary members vote (statutes § 15).', $this->check($member));
    }

    public function test_a_member_whose_kind_is_not_set_is_refused(): void
    {
        $member = User::factory()->create();
        $this->attend($this->assembly, $member);
        $this->assertSame('Only ordinary members vote (statutes § 15).', $this->check($member));
    }

    public function test_a_member_who_sent_end_my_membership_is_refused_like_an_extraordinary_member(): void
    {
        $member = $this->voter($this->assembly);
        $this->assertNull($this->check($member));
        $member->forceFill(['membership_end_requested_at' => now()])->save();
        $this->assertSame('Only ordinary members vote (statutes § 15).', $this->check($member));
    }

    public function test_an_ended_account_is_refused(): void
    {
        $member = $this->voter($this->assembly);
        $member->forceFill(['membership_ended_at' => now()])->save();
        $this->assertSame('Only ordinary members vote (statutes § 15).', $this->check($member));
    }

    public function test_an_unapproved_account_is_refused(): void
    {
        $member = User::factory()->unapproved()->ordinary()->create();
        $this->attend($this->assembly, $member);
        $this->assertSame('Only ordinary members vote (statutes § 15).', $this->check($member));
    }

    public function test_a_member_who_never_checked_in_is_refused(): void
    {
        $member = User::factory()->ordinary()->create();
        $this->assertSame('You are not on the attendance list. Press "I am present" first.', $this->check($member));
    }

    public function test_a_member_who_left_is_refused_and_may_vote_after_coming_back(): void
    {
        $member = $this->voter($this->assembly);
        AssemblyAttendance::query()->where('user_id', $member->id)->update(['left_at' => now()]);
        $this->assertSame(Eligibility::NOT_PRESENT, $this->check($member));
        AssemblyAttendance::query()->where('user_id', $member->id)->update(['left_at' => null]);
        $this->assertNull($this->check($member));
    }

    public function test_a_member_an_admin_removed_is_refused(): void
    {
        $member = $this->voter($this->assembly);
        // "Remove" sets left_at; a row whose account link is gone (membership ended) does not count either.
        AssemblyAttendance::query()->where('user_id', $member->id)->update(['left_at' => now(), 'added_by' => User::factory()->create()->id]);
        $this->assertSame(Eligibility::NOT_PRESENT, $this->check($member));
        AssemblyAttendance::query()->where('user_id', $member->id)->update(['left_at' => null, 'user_id' => null]);
        $this->assertSame(Eligibility::NOT_PRESENT, $this->check($member));
    }

    public function test_presence_at_another_assembly_does_not_count(): void
    {
        $other = $this->assembly(Assembly::OPEN);
        $member = User::factory()->ordinary()->create();
        $this->attend($other, $member);
        $this->assertSame(Eligibility::NOT_PRESENT, $this->check($member));
    }

    public function test_the_subject_of_the_vote_is_refused(): void
    {
        $member = $this->voter($this->assembly);
        $vote = $this->vote($this->assembly, AssemblyVote::OPEN, ['subject_user_id' => $member->id, 'topic' => 'expulsion']);
        $this->assertSame('You are the subject of this vote and do not vote on it (statutes § 7, § 4).', $this->check($member, $vote));
        $this->assertNull($this->check($member));
    }

    public function test_an_excluded_member_is_refused(): void
    {
        $member = $this->voter($this->assembly);
        DB::table('assembly_vote_exclusions')->insert(['vote_id' => $this->vote->id, 'user_id' => $member->id]);
        $this->assertSame('You are left out of this vote.', $this->check($member));
        $this->assertNull($this->check($member, $this->vote($this->assembly)));
    }

    public function test_a_member_who_voted_is_refused_and_sees_voted_already_even_after_leaving(): void
    {
        $member = $this->voter($this->assembly);
        AssemblyVoter::query()->insert(['vote_id' => $this->vote->id, 'user_id' => $member->id]);
        $this->assertSame('You have voted already in this vote.', $this->check($member));
        AssemblyAttendance::query()->where('user_id', $member->id)->update(['left_at' => now()]);
        $member->forceFill(['membership_kind' => 'extraordinary'])->save();
        $this->assertSame('You have voted already in this vote.', $this->check($member));
    }

    public function test_the_kind_is_read_from_the_account_now_not_from_the_attendance_copy(): void
    {
        // Checked in as extraordinary, made ordinary during the meeting: may vote.
        $madeOrdinary = User::factory()->extraordinary()->create();
        $this->attend($this->assembly, $madeOrdinary);
        $madeOrdinary->forceFill(['membership_kind' => 'ordinary'])->save();
        $this->assertNull($this->check($madeOrdinary));

        // Checked in as ordinary, changed to extraordinary: refused, although the copy still says ordinary.
        $changed = $this->voter($this->assembly);
        $changed->forceFill(['membership_kind' => 'extraordinary'])->save();
        $this->assertSame('ordinary', AssemblyAttendance::query()->where('user_id', $changed->id)->value('kind'));
        $this->assertSame(Eligibility::NOT_ORDINARY, $this->check($changed));

        // The caller's copy of the account may be stale: the check reads the account again.
        $stale = $this->voter($this->assembly);
        User::query()->whereKey($stale->id)->update(['membership_kind' => 'extraordinary']);
        $this->assertSame(Eligibility::NOT_ORDINARY, $this->check($stale));
    }

    public function test_entitled_agrees_with_check_for_every_member(): void
    {
        $subject = $this->voter($this->assembly);
        $vote = $this->vote($this->assembly, AssemblyVote::OPEN, ['subject_user_id' => $subject->id, 'topic' => 'expulsion']);
        $members = [
            'fine' => $this->voter($this->assembly),
            'excluded' => $this->voter($this->assembly),
            'extraordinary' => User::factory()->extraordinary()->create(),
            'not set' => User::factory()->create(),
            'wants out' => User::factory()->ordinary()->create(['membership_end_requested_at' => now()]),
            'ended' => User::factory()->ordinary()->create(['membership_ended_at' => now()]),
            'unapproved' => User::factory()->unapproved()->ordinary()->create(),
            'absent' => User::factory()->ordinary()->create(),
            'left' => User::factory()->ordinary()->create(),
            'elsewhere' => User::factory()->ordinary()->create(),
            'subject' => $subject,
        ];
        foreach (['extraordinary', 'not set', 'wants out', 'ended', 'unapproved'] as $name) {
            $this->attend($this->assembly, $members[$name]);
        }
        $this->attend($this->assembly, $members['left']);
        AssemblyAttendance::query()->where('user_id', $members['left']->id)->update(['left_at' => now()]);
        $this->attend($this->assembly(Assembly::OPEN), $members['elsewhere']);
        DB::table('assembly_vote_exclusions')->insert(['vote_id' => $vote->id, 'user_id' => $members['excluded']->id]);

        $eligibility = new Eligibility;
        $entitled = $eligibility->entitled($vote)->pluck('id')->all();
        foreach ($members as $name => $member) {
            $allowed = $eligibility->check($member, $vote->fresh()) === null;
            $this->assertSame($allowed, in_array($member->id, $entitled, true), $name);
        }
        $this->assertSame([$members['fine']->id], $entitled);
    }
}
