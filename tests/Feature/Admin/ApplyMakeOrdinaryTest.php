<?php

namespace Tests\Feature\Admin;

use App\Admin\LogLines;
use App\Assembly\VoteSetup;
use App\Members\AnonymizeMember;
use App\Members\MembershipKind;
use App\Models\Assembly;
use App\Models\AssemblyVote;
use App\Models\MemberAdminLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** R8-16: applying a passed, confirmed vote "Making an extraordinary member ordinary". Invented members only. */
class ApplyMakeOrdinaryTest extends TestCase
{
    use RefreshDatabase;
    use VoteTestHelpers;

    private Assembly $assembly;

    private User $member;

    private AssemblyVote $vote;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdmin();
        $this->assembly = $this->assembly(Assembly::OPEN);
        $this->member = $this->named('Mira', 'Falkenhain', 'extraordinary');
        $this->vote = $this->applicable();
    }

    /** @param  array<string, mixed>  $attributes */
    private function applicable(array $attributes = [], ?User $subject = null, ?Assembly $assembly = null): AssemblyVote
    {
        return $this->vote($assembly ?? $this->assembly, AssemblyVote::CONFIRMED, $attributes + [
            'topic' => 'make_ordinary', 'subject_user_id' => ($subject ?? $this->member)->id, 'title' => 'Make Mira Falkenhain ordinary (invented)',
            'passed' => true, 'confirmed_at' => now(), 'present_count' => 3, 'ballots_count' => 3, 'yes_count' => 3, 'no_count' => 0, 'abstain_count' => 0,
        ]);
    }

    private function apply(?AssemblyVote $vote = null, ?Assembly $assembly = null): TestResponse
    {
        $vote ??= $this->vote;

        return $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs($this->admin)
            ->post($this->path($assembly ?? $this->assembly, $vote, '/apply'));
    }

    private function refused(string $sentence, ?AssemblyVote $vote = null): void
    {
        $vote ??= $this->vote;
        $kind = $this->member->fresh()->membership_kind;
        $logs = MemberAdminLog::count();
        $this->apply($vote)->assertRedirect($this->path($this->assembly, $vote))->assertSessionHasErrors(['vote' => $sentence]);
        $this->assertNull($vote->fresh()->applied_at);
        $this->assertNull($vote->fresh()->applied_by);
        $this->assertSame($kind, $this->member->fresh()->membership_kind);
        $this->assertSame($logs, MemberAdminLog::count());
    }

    public function test_admin_applies_passed_confirmed_vote_sets_ordinary_applied_at_and_by(): void
    {
        $this->apply()->assertRedirect($this->path($this->assembly, $this->vote))->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Mira Falkenhain is now an ordinary member.');

        $this->assertSame(MembershipKind::Ordinary, $this->member->fresh()->membership_kind);
        $this->assertNotNull($this->vote->fresh()->applied_at);
        $this->assertSame($this->admin->id, $this->vote->fresh()->applied_by);
    }

    public function test_apply_writes_kind_set_with_detail_ordinary_vote_id_and_no_name(): void
    {
        $this->apply();

        $line = MemberAdminLog::where('action', MemberAdminLog::KIND_SET)->sole();
        $this->assertSame('ordinary vote:'.$this->vote->id, $line->detail);
        $this->assertSame($this->admin->id, $line->actor_id);
        $this->assertSame($this->member->id, $line->member_id);
        $this->assertStringNotContainsString('Mira', json_encode($line->toArray()));
    }

    public function test_apply_keeps_honorary_mark(): void
    {
        $this->member->forceFill(['honorary' => true])->save();
        $this->apply();

        $this->assertTrue((bool) $this->member->fresh()->honorary);
        $this->assertSame(MembershipKind::Ordinary, $this->member->fresh()->membership_kind);
    }

    public function test_refused_for_not_passed_vote_and_nothing_changes(): void
    {
        $vote = $this->applicable(['passed' => false, 'position' => 2]);
        $this->refused('The vote did not pass. Nothing changed.', $vote);
        $this->assertSame(MembershipKind::Extraordinary, $this->member->fresh()->membership_kind);
    }

    public function test_refused_for_closed_not_confirmed_vote(): void
    {
        $vote = $this->vote($this->assembly, AssemblyVote::CLOSED, [
            'topic' => 'make_ordinary', 'subject_user_id' => $this->member->id, 'passed' => true, 'position' => 2,
            'ballots_count' => 0, 'yes_count' => 0, 'no_count' => 0, 'abstain_count' => 0, 'present_count' => 0,
        ]);
        $this->refused('Confirm the result first.', $vote);
    }

    public function test_refused_for_other_topics(): void
    {
        $vote = $this->applicable(['topic' => 'general', 'position' => 2]);
        $this->refused('Only the result of a vote on making an extraordinary member ordinary can be applied.', $vote);
    }

    public function test_refused_when_applied_already_and_no_second_log_line(): void
    {
        $this->apply()->assertSessionHasNoErrors();
        $at = $this->vote->fresh()->applied_at;
        $this->member->fresh()->forceFill(['membership_kind' => MembershipKind::Extraordinary])->save();
        $logs = MemberAdminLog::count();

        $this->apply()->assertSessionHasErrors('vote');
        $this->assertStringContainsString('This result was applied on '.$at->setTimezone('Europe/Berlin')->format('j F Y').' already.', session('errors')->first('vote'));
        $this->assertSame(MembershipKind::Extraordinary, $this->member->fresh()->membership_kind);
        $this->assertSame($logs, MemberAdminLog::count());
        $this->assertTrue($at->equalTo($this->vote->fresh()->applied_at));
    }

    public function test_refused_when_subject_account_anonymized(): void
    {
        $gone = $this->named('Jonas', 'Wiese', 'extraordinary');
        $vote = $this->applicable(['position' => 2], $gone);
        app(AnonymizeMember::class)($gone, now());
        $this->assertNull($vote->fresh()->subject_user_id);

        $this->refused("The member's account no longer exists. Nothing changed.", $vote);
    }

    public function test_refused_when_member_ended_or_unapproved(): void
    {
        $this->member->forceFill(['membership_ended_at' => now()])->save();
        $this->refused('Mira Falkenhain is no longer a member. Nothing changed.');

        $other = User::factory()->extraordinary()->unapproved()->create(['first_name' => 'Ole', 'last_name' => 'Brandt']);
        $vote = $this->applicable(['position' => 2], $other);
        $logs = MemberAdminLog::count();
        $this->apply($vote)->assertSessionHasErrors(['vote' => 'Ole Brandt is no longer a member. Nothing changed.']);
        $this->assertSame(MembershipKind::Extraordinary, $other->fresh()->membership_kind);
        $this->assertNull($vote->fresh()->applied_at);
        $this->assertNull($vote->fresh()->applied_by);
        $this->assertSame($logs, MemberAdminLog::count());
    }

    public function test_refused_when_member_sent_end_my_membership(): void
    {
        $this->member->forceFill(['membership_end_requested_at' => now()])->save();
        $this->refused('Mira Falkenhain is no longer a member. Nothing changed.');
    }

    public function test_refused_when_already_ordinary(): void
    {
        $this->member->fresh()->forceFill(['membership_kind' => MembershipKind::Ordinary])->save();
        $this->refused('Mira Falkenhain is an ordinary member already. Nothing changed.');
    }

    public function test_refused_when_kind_not_set(): void
    {
        $this->member->forceFill(['membership_kind' => null])->save();
        $this->refused('The kind of membership of Mira Falkenhain is not set. Set it on the member page first.');
        $this->assertNull($this->member->fresh()->membership_kind);
    }

    public function test_vote_page_shows_button_only_when_applicable_and_applied_line_afterwards(): void
    {
        $page = fn (?AssemblyVote $v = null) => $this->actingAs($this->admin)->get($this->path($this->assembly, $v ?? $this->vote));

        $page()->assertOk()->assertSee('Make Mira Falkenhain an ordinary member')
            ->assertSee('Changes the kind of membership to Ordinary member. The member page and the log name this vote.')
            ->assertSee($this->path($this->assembly, $this->vote, '/apply'));

        $notPassed = $this->applicable(['passed' => false, 'position' => 2]);
        $page($notPassed)->assertOk()->assertDontSee('an ordinary member</button>', false)->assertDontSee('Applied on')->assertDontSee('Confirm the result first');

        $closed = $this->vote($this->assembly, AssemblyVote::CLOSED, [
            'topic' => 'make_ordinary', 'subject_user_id' => $this->member->id, 'passed' => true, 'position' => 3,
            'ballots_count' => 0, 'yes_count' => 0, 'no_count' => 0, 'abstain_count' => 0, 'present_count' => 0,
        ]);
        $page($closed)->assertOk()->assertSee('Confirm the result first, then the kind of membership can be changed here.')
            ->assertDontSee('Make Mira Falkenhain an ordinary member');

        $general = $this->applicable(['topic' => 'general', 'position' => 4]);
        $page($general)->assertOk()->assertDontSee('an ordinary member')->assertDontSee('Applied on');

        $this->apply();
        $page()->assertOk()->assertSee('Applied on '.now()->setTimezone('Europe/Berlin')->format('j F Y').'.')
            ->assertDontSee('Make Mira Falkenhain an ordinary member');

        $already = $this->named('Ida', 'Lorenz', 'ordinary');
        $page($this->applicable(['position' => 5], $already))->assertOk()
            ->assertSee('Ida Lorenz is an ordinary member already. Nothing changed.')
            ->assertDontSee('Make Ida Lorenz an ordinary member');
    }

    public function test_vote_page_escapes_member_name(): void
    {
        $this->member->forceFill(['first_name' => '<script>alert(1)</script>', 'last_name' => 'Falkenhain'])->save();

        $this->actingAs($this->admin)->get($this->path($this->assembly, $this->vote))->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;alert(1)&lt;/script&gt; Falkenhain', false);
    }

    public function test_member_page_shows_ordinary_since_line_with_both_dates(): void
    {
        $assembly = $this->assembly(Assembly::ENDED, '2027-03-12 18:00');
        $vote = $this->applicable([], null, $assembly);
        $this->travelTo(CarbonImmutable::parse('2027-04-02 10:00', 'Europe/Berlin'));
        $this->apply($vote, $assembly)->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->get('/admin/members/'.$this->member->id)->assertOk()
            ->assertSee('Ordinary member since 2 April 2027, by the General Assembly of 12 March 2027.');
    }

    public function test_member_page_hides_line_after_later_manual_kind_change(): void
    {
        $this->apply()->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->get('/admin/members/'.$this->member->id)->assertSee('Ordinary member since');

        $this->travel(1)->minutes();
        $this->setKind('extraordinary');
        $this->assertSame(MembershipKind::Extraordinary, $this->member->fresh()->membership_kind);
        $this->actingAs($this->admin)->get('/admin/members/'.$this->member->id)->assertDontSee('Ordinary member since');

        $this->travel(1)->minutes();
        $this->setKind('ordinary');
        $this->assertSame(MembershipKind::Ordinary, $this->member->fresh()->membership_kind);
        $this->actingAs($this->admin)->get('/admin/members/'.$this->member->id)->assertDontSee('Ordinary member since');
    }

    public function test_member_page_keeps_line_after_honorary_only_change(): void
    {
        $this->apply()->assertSessionHasNoErrors();

        $this->travel(1)->minutes();
        $this->setKind('ordinary', true);
        $this->assertTrue((bool) $this->member->fresh()->honorary);
        $this->actingAs($this->admin)->get('/admin/members/'.$this->member->id)->assertOk()->assertSee('Ordinary member since');
    }

    /** An admin changes the kind by hand through the real route (with a fresh password check). */
    private function setKind(string $kind, bool $honorary = false): void
    {
        $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs($this->admin)
            ->put('/admin/members/'.$this->member->id.'/kind', ['kind' => $kind] + ($honorary ? ['honorary' => '1'] : []))
            ->assertRedirect('/admin/members/'.$this->member->id)->assertSessionHasNoErrors();
    }

    public function test_member_page_has_no_line_without_an_applied_vote(): void
    {
        $other = $this->named('Ida', 'Lorenz', 'ordinary');
        $this->actingAs($this->admin)->get('/admin/members/'.$other->id)->assertOk()->assertDontSee('Ordinary member since');
    }

    public function test_log_list_shows_detail_text(): void
    {
        $this->apply();

        $this->actingAs($this->admin)->get('/admin/system/logs/members')->assertOk()
            ->assertSee('Set the kind of membership of')
            ->assertSee('(by a vote of a General Assembly, vote '.$this->vote->id.')');
        $this->assertSame('(by a vote of a General Assembly, vote 7)', LogLines::detail((new MemberAdminLog)->forceFill(['action' => 'kind_set', 'detail' => 'ordinary vote:7'])));
    }

    public function test_apply_works_after_assembly_ended(): void
    {
        $this->assembly->forceFill(['status' => Assembly::ENDED])->save();

        $this->apply()->assertSessionHasNoErrors();
        $this->assertSame(MembershipKind::Ordinary, $this->member->fresh()->membership_kind);
    }

    public function test_refused_when_assembly_canceled(): void
    {
        $this->assembly->forceFill(['status' => Assembly::CANCELED])->save();

        $this->refused(VoteSetup::GONE);
        $this->assertSame(MembershipKind::Extraordinary, $this->member->fresh()->membership_kind);
    }
}
