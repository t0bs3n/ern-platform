<?php

namespace Tests\Feature\Admin;

use App\Admin\Attention;
use App\Assembly\AssemblyAttention;
use App\Assembly\BoardUpdate;
use App\Members\MailingRecipients;
use App\Models\Assembly;
use App\Models\AssemblyCandidate;
use App\Models\AssemblyVote;
use App\Models\MemberMailing;
use App\Models\MemberMailingFailure;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** R8-21: the assembly lines of "Needs attention". Every member, candidate, institution and title is invented. */
class AssemblyAttentionTest extends TestCase
{
    use MakesAssemblyOverview;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixTime();
        $this->admin = $this->admin();
    }

    protected function tearDown(): void
    {
        $this->resetTime();
        parent::tearDown();
    }

    private function members(int $withoutKind, int $withKind = 0): void
    {
        User::factory()->count($withoutKind)->create();
        User::factory()->ordinary()->count($withKind)->create();
    }

    // The kinds line

    public function test_kinds_line_counts_members_without_kind_while_a_draft_exists(): void
    {
        $this->ahead(60);
        $this->members(3, 2);

        // The admin account has no kind either, so four of the five plain accounts count.
        $this->overview($this->admin)->assertOk()->assertSee('4 members have no kind of membership set')->assertSee('Open the member list')->assertSee('Owner: Admin');
    }

    public function test_kinds_line_shows_while_an_assembly_is_invited(): void
    {
        $this->ahead(40, Assembly::INVITED);
        $this->members(1);

        $this->overview($this->admin)->assertOk()->assertSee('members have no kind of membership set');
    }

    public function test_kinds_line_is_absent_without_a_draft_or_invited_assembly(): void
    {
        $this->members(2);
        $this->overview($this->admin)->assertOk()->assertDontSee('no kind of membership set');

        $this->ahead(40, Assembly::OPEN);
        $this->ahead(-40, Assembly::ENDED);
        $this->ahead(40, Assembly::CANCELED);
        $this->overview($this->admin)->assertOk()->assertDontSee('no kind of membership set');
    }

    public function test_kinds_line_leaves_out_ended_and_unapproved_accounts(): void
    {
        $this->ahead(60);
        User::factory()->ordinary()->create();
        User::factory()->unapproved()->create();
        User::factory()->create(['approved_at' => null, 'membership_ended_at' => now()->subDay()]);
        $this->admin->forceFill(['membership_kind' => 'ordinary'])->save();

        $this->overview($this->admin)->assertOk()->assertDontSee('no kind of membership set');
    }

    public function test_kinds_line_uses_the_singular_and_links_to_the_filtered_list(): void
    {
        $this->ahead(60);
        $this->admin->forceFill(['membership_kind' => 'ordinary'])->save();
        User::factory()->create();

        $this->overview($this->admin)->assertOk()->assertSee('1 member has no kind of membership set')
            ->assertSee(route('admin.members.index', ['kind' => 'not-set']), false);
    }

    public function test_kinds_line_goes_when_every_kind_is_set(): void
    {
        $this->ahead(60);
        $member = User::factory()->create();
        $this->admin->forceFill(['membership_kind' => 'ordinary'])->save();
        $this->overview($this->admin)->assertSee('1 member has no kind of membership set');

        $member->forceFill(['membership_kind' => 'extraordinary'])->save();
        $this->overview($this->admin)->assertDontSee('no kind of membership set');
    }

    // Invite by

    public function test_invite_by_line_shows_30_and_15_days_ahead_with_the_last_day(): void
    {
        $this->ahead(30, Assembly::DRAFT, 'Thirty Assembly');
        $this->ahead(15, Assembly::DRAFT, 'Fifteen Assembly');

        $this->overview($this->admin)->assertOk()
            ->assertSee('Invite to Thirty Assembly by 25 February 2027 at the latest')
            ->assertSee('Invite to Fifteen Assembly by 10 February 2027 at the latest')
            ->assertSee('Open the assembly');
    }

    public function test_invite_by_line_is_absent_31_and_14_days_ahead_and_for_an_invited_assembly(): void
    {
        $this->ahead(31, Assembly::DRAFT, 'Far Assembly');
        $this->ahead(14, Assembly::DRAFT, 'Near Assembly');
        $this->ahead(20, Assembly::INVITED, 'Invited Assembly');

        $this->overview($this->admin)->assertOk()->assertDontSee('Invite to');
    }

    public function test_invite_by_line_reads_the_date_in_the_assemblys_zone(): void
    {
        // 10 February 05:00 in New York. The assembly is at 23:30 New York time, which is the next day in UTC.
        $this->assembly(Assembly::DRAFT, '2027-02-25 23:30', 'America/New_York', ['title' => 'New York Assembly']);
        $this->assembly(Assembly::DRAFT, '2027-02-24 23:30', 'America/New_York', ['title' => 'Too Near Assembly']);

        $this->overview($this->admin)->assertOk()
            ->assertSee('Invite to New York Assembly by 10 February 2027 at the latest')
            ->assertDontSee('Too Near Assembly');
    }

    public function test_invite_by_line_uses_the_assemblys_date_when_it_is_still_yesterday_in_new_york(): void
    {
        // 03:00 UTC on 10 February is 22:00 on 9 February in New York: the assembly is 16 days ahead there, so the line shows.
        $this->resetTime();
        $this->fixTime('2027-02-10 03:00:00');
        $this->assembly(Assembly::DRAFT, '2027-02-25 18:00', 'America/New_York', ['title' => 'New York Assembly']);
        // 15 days ahead in New York (but 16 in UTC dates): the last day is 10 February in New York and the line shows too.
        $this->assembly(Assembly::DRAFT, '2027-02-24 18:00', 'America/New_York', ['title' => 'Near New York Assembly']);
        // 14 days ahead in New York: nothing.
        $this->assembly(Assembly::DRAFT, '2027-02-23 18:00', 'America/New_York', ['title' => 'Too Near Assembly']);

        $this->overview($this->admin)->assertOk()
            ->assertSee('Invite to New York Assembly by 10 February 2027 at the latest')
            ->assertSee('Invite to Near New York Assembly by 9 February 2027 at the latest')
            ->assertDontSee('Too Near Assembly');
    }

    // Invited in writing

    public function test_invited_in_writing_counts_by_post_and_unusable_rows(): void
    {
        $assembly = $this->ahead(30, Assembly::INVITED, 'Written Assembly');
        $mailing = $this->invitation($assembly);
        $this->failure($mailing, MemberMailingFailure::BY_POST);
        $this->failure($mailing, MemberMailingFailure::UNUSABLE);
        $this->failure($mailing, MemberMailingFailure::BY_POST);

        $this->overview($this->admin)->assertOk()->assertSee('3 members are invited in writing to Written Assembly')
            ->assertSee('Invite in writing')->assertSee(route('admin.members.by-post'), false);

        MemberMailingFailure::query()->where('mailing_id', $mailing->id)->limit(2)->get()->each(
            fn ($row) => MemberMailingFailure::query()->where('mailing_id', $row->mailing_id)->where('user_id', $row->user_id)->delete());
        $this->overview($this->admin)->assertSee('1 member is invited in writing to Written Assembly');
    }

    public function test_invited_in_writing_is_absent_with_no_rows_and_after_the_start(): void
    {
        $assembly = $this->ahead(30, Assembly::INVITED, 'Written Assembly');
        $mailing = $this->invitation($assembly);
        $this->overview($this->admin)->assertOk()->assertDontSee('invited in writing');

        $this->failure($mailing, MemberMailingFailure::BY_POST);
        $assembly->forceFill(['status' => Assembly::OPEN])->save();
        $this->overview($this->admin)->assertOk()->assertDontSee('invited in writing');
    }

    public function test_invited_in_writing_counts_members_approved_after_the_invitation_finished_like_the_page(): void
    {
        $assembly = $this->ahead(30, Assembly::INVITED, 'Written Assembly');
        $mailing = $this->invitation($assembly);
        $this->failure($mailing, MemberMailingFailure::BY_POST);
        // Approved after the invitation finished (yesterday): never invited. A member who left and an applicant do not count.
        User::factory()->ordinary()->create(['approved_at' => now()]);
        User::factory()->ordinary()->create(['approved_at' => now()->subHours(2), 'membership_ended_at' => now()]);
        User::factory()->unapproved()->create();
        // Approved before the invitation finished: not counted.
        User::factory()->ordinary()->create(['approved_at' => now()->subDays(3)]);

        $this->overview($this->admin)->assertOk()->assertSee('2 members are invited in writing to Written Assembly');
        // The page lists the same people: one by post and one who joined later.
        $this->actingAs($this->admin)->get(route('admin.members.by-post'))->assertOk();
        $this->assertSame(1, (new MailingRecipients)->joinedAfter($mailing)->count());
    }

    public function test_invited_in_writing_shows_for_a_late_member_alone_and_not_while_the_invitation_runs(): void
    {
        $assembly = $this->ahead(30, Assembly::INVITED, 'Written Assembly');
        $mailing = $this->invitation($assembly);
        User::factory()->ordinary()->create(['approved_at' => now()]);
        $this->overview($this->admin)->assertOk()->assertSee('1 member is invited in writing to Written Assembly');

        $mailing->forceFill(['status' => MemberMailing::SENDING, 'finished_at' => null])->save();
        $this->overview($this->admin)->assertOk()->assertDontSee('invited in writing');
    }

    // Paused mailings

    public function test_general_mailing_paused_31_minutes_shows_and_30_minutes_does_not(): void
    {
        $this->general(MemberMailing::PAUSED, 30);
        $this->overview($this->admin)->assertOk()->assertDontSee('has paused');

        $late = $this->general(MemberMailing::PAUSED, 31);
        $this->overview($this->admin)->assertOk()->assertSee('An e-mail to all members has paused for more than 30 minutes')
            ->assertSee('Open the e-mail')->assertSee(route('admin.members.mailings.edit', $late->id), false);
    }

    public function test_paused_line_goes_when_sending_resumes(): void
    {
        $mailing = $this->general(MemberMailing::PAUSED, 90);
        $this->overview($this->admin)->assertSee('has paused for more than 30 minutes');

        $mailing->forceFill(['status' => MemberMailing::SENDING, 'paused_at' => null])->save();
        $this->overview($this->admin)->assertDontSee('has paused');
    }

    public function test_invitation_paused_links_to_the_assembly_not_the_mailing_page(): void
    {
        $assembly = $this->ahead(30, Assembly::INVITED, 'Paused Assembly');
        $mailing = $this->invitation($assembly, MemberMailing::PAUSED, ['paused_at' => now()->subHour(), 'finished_at' => null]);

        $this->overview($this->admin)->assertOk()
            ->assertSee('The invitation to Paused Assembly has paused for more than 30 minutes')
            ->assertSee(route('admin.assembly.edit', $assembly->id), false)
            ->assertDontSee(route('admin.members.mailings.edit', $mailing->id), false)
            ->assertDontSee('An e-mail to all members has paused');
    }

    // Late, stopped, not started

    public function test_late_invitation_line_follows_invitation_late_and_goes_at_the_start(): void
    {
        $late = $this->ahead(10, Assembly::INVITED, 'Late Assembly');
        $this->invitation($late);
        $fine = $this->ahead(40, Assembly::INVITED, 'Fine Assembly');
        $this->invitation($fine);
        $this->assertTrue($late->fresh()->invitationLate());
        $this->assertFalse($fine->fresh()->invitationLate());

        $this->overview($this->admin)->assertOk()
            ->assertSee('Some invitations to Late Assembly went out fewer than 14 days ahead, so it is not properly called')
            ->assertDontSee('Fine Assembly');

        $late->forceFill(['status' => Assembly::OPEN])->save();
        $this->overview($this->admin)->assertDontSee('went out fewer than');
    }

    public function test_late_invitation_line_goes_when_the_assembly_is_canceled(): void
    {
        $late = $this->ahead(10, Assembly::INVITED, 'Late Assembly');
        $this->invitation($late);
        $this->overview($this->admin)->assertSee('Some invitations to Late Assembly went out fewer than 14 days ahead, so it is not properly called');

        $late->forceFill(['status' => Assembly::CANCELED])->save();
        $this->overview($this->admin)->assertOk()->assertDontSee('went out fewer than');
    }

    public function test_a_stopped_invitation_shows_a_line_until_the_assembly_starts_or_is_canceled(): void
    {
        $assembly = $this->ahead(40, Assembly::INVITED, 'Stopped Assembly');
        $this->invitation($assembly, MemberMailing::CANCELED, ['finished_at' => now()]);

        $this->overview($this->admin)->assertOk()
            ->assertSee('Sending the invitation to Stopped Assembly was stopped half way')
            ->assertSee(route('admin.assembly.edit', $assembly->id), false);

        $assembly->forceFill(['status' => Assembly::CANCELED])->save();
        $this->overview($this->admin)->assertDontSee('was stopped half way');
    }

    public function test_invited_assembly_after_its_date_shows_the_not_started_line(): void
    {
        $this->ahead(-1, Assembly::INVITED, 'Yesterday Assembly');
        $this->ahead(0, Assembly::INVITED, 'Today Assembly');
        $this->ahead(-1, Assembly::CANCELED, 'Canceled Assembly');
        $this->ahead(-1, Assembly::DRAFT, 'Draft Assembly');

        $this->overview($this->admin)->assertOk()
            ->assertSee('Yesterday Assembly was planned for 9 February 2027 and was not started')
            ->assertDontSee('Today Assembly was planned')
            ->assertDontSee('Canceled Assembly was planned')
            ->assertDontSee('Draft Assembly was planned');
    }

    // Results, minutes

    public function test_closed_vote_shows_the_confirmation_line_and_confirmed_does_not(): void
    {
        $assembly = $this->ahead(0, Assembly::OPEN, 'Voting Assembly');
        $vote = $this->vote($assembly, AssemblyVote::CLOSED);

        $this->overview($this->admin)->assertOk()->assertSee('A vote result of Voting Assembly waits for confirmation')->assertSee('Open the assembly');

        $vote->forceFill(['status' => AssemblyVote::CONFIRMED])->save();
        $this->overview($this->admin)->assertDontSee('waits for confirmation');
    }

    public function test_two_closed_votes_use_the_plural(): void
    {
        $assembly = $this->ahead(0, Assembly::OPEN, 'Voting Assembly');
        $this->vote($assembly, AssemblyVote::CLOSED);
        $this->vote($assembly, AssemblyVote::CLOSED, ['position' => 2]);
        $this->vote($assembly, AssemblyVote::OPEN, ['position' => 3]);

        $this->overview($this->admin)->assertOk()->assertSee('2 vote results of Voting Assembly wait for confirmation');
    }

    public function test_minutes_line_shows_30_days_after_the_end_and_goes_with_the_upload(): void
    {
        $this->ahead(-40, Assembly::ENDED, 'Recent Assembly', ['ended_at' => now()->subDays(29)]);
        $old = $this->ahead(-50, Assembly::ENDED, 'Old Assembly', ['ended_at' => now()->subDays(30)]);

        $this->overview($this->admin)->assertOk()
            ->assertSee('The signed minutes of Old Assembly are not uploaded yet')
            ->assertDontSee('Recent Assembly are not');

        $old->forceFill(['minutes_path' => 'minutes/old.pdf', 'minutes_uploaded_at' => now()])->save();
        $this->overview($this->admin)->assertDontSee('are not uploaded yet');
    }

    // The board list

    public function test_board_line_shows_for_a_recent_confirmed_election_with_an_elected_candidate(): void
    {
        $assembly = $this->endedWithBoard(5, 'Board Assembly');

        $this->overview($this->admin)->assertOk()
            ->assertSee('The board list waits for the election result of Board Assembly')
            ->assertSee('Open the assembly')->assertSee(route('admin.assembly.edit', $assembly->id), false);
    }

    public function test_board_line_counts_an_unopposed_election_that_passed(): void
    {
        $assembly = $this->ahead(-3, Assembly::ENDED, 'Unopposed Assembly', ['ended_at' => now()->subDays(2)]);
        $vote = $this->unopposed($assembly, AssemblyVote::CONFIRMED);
        $vote->forceFill(['board_part' => 'whole'])->save();
        AssemblyCandidate::query()->where('vote_id', $vote->id)->update(['outcome' => AssemblyCandidate::ELECTED]);

        $this->overview($this->admin)->assertOk()->assertSee('The board list waits for the election result of Unopposed Assembly');
    }

    public function test_board_line_is_absent_for_an_unopposed_election_that_failed_and_for_nobody_elected(): void
    {
        $failed = $this->ahead(-3, Assembly::ENDED, 'Failed Assembly', ['ended_at' => now()->subDays(2)]);
        $vote = $this->unopposed($failed, AssemblyVote::CONFIRMED);
        AssemblyCandidate::query()->where('vote_id', $vote->id)->update(['outcome' => AssemblyCandidate::NOT_ELECTED]);

        $tied = $this->ahead(-4, Assembly::ENDED, 'Tied Assembly', ['ended_at' => now()->subDays(2)]);
        $this->electionWith($tied, AssemblyVote::CONFIRMED, AssemblyCandidate::TIE);

        $this->overview($this->admin)->assertOk()->assertDontSee('The board list waits');
    }

    public function test_board_line_waits_for_the_confirmation_of_a_closed_election(): void
    {
        $assembly = $this->ahead(-3, Assembly::ENDED, 'Closed Assembly', ['ended_at' => now()->subDays(2)]);
        $this->electionWith($assembly, AssemblyVote::CLOSED);

        $this->overview($this->admin)->assertOk()
            ->assertSee('A vote result of Closed Assembly waits for confirmation')
            ->assertDontSee('The board list waits');
    }

    public function test_board_line_is_absent_for_questions_only(): void
    {
        $assembly = $this->ahead(-3, Assembly::ENDED, 'Questions Assembly', ['ended_at' => now()->subDays(2)]);
        $this->vote($assembly, AssemblyVote::CONFIRMED);

        $this->overview($this->admin)->assertOk()->assertDontSee('The board list waits');
    }

    public function test_board_line_goes_when_applied_and_after_30_days(): void
    {
        $assembly = $this->endedWithBoard(5, 'Board Assembly');
        $this->endedWithBoard(30, 'Old Board Assembly');
        $this->overview($this->admin)->assertSee('election result of Board Assembly')->assertDontSee('election result of Old Board Assembly');

        AssemblyVote::query()->where('assembly_id', $assembly->id)->update(['applied_at' => now()]);
        $this->overview($this->admin)->assertDontSee('The board list waits');
    }

    public function test_board_line_is_absent_when_a_later_assembly_was_applied(): void
    {
        $this->endedWithBoard(20, 'Earlier Assembly');
        $later = $this->endedWithBoard(5, 'Later Assembly');
        AssemblyVote::query()->where('assembly_id', $later->id)->update(['applied_at' => now()]);

        $this->overview($this->admin)->assertOk()->assertDontSee('The board list waits');
    }

    public function test_a_canceled_later_assembly_with_an_applied_election_does_not_hide_the_board_line(): void
    {
        $this->endedWithBoard(20, 'Earlier Assembly');
        $later = $this->ahead(10, Assembly::CANCELED, 'Canceled Later Assembly');
        $this->electionWith($later, AssemblyVote::CONFIRMED, AssemblyCandidate::ELECTED, ['applied_at' => now()]);

        $this->overview($this->admin)->assertOk()->assertSee('The board list waits for the election result of Earlier Assembly');
    }

    // What a line never holds

    public function test_no_line_holds_a_member_or_candidate_name(): void
    {
        User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Alpha', 'institution' => 'Alpha University (example)']);
        $this->ahead(20, Assembly::DRAFT, 'Draft Assembly');
        $invited = $this->ahead(40, Assembly::INVITED, 'Invited Assembly');
        $mailing = $this->invitation($invited);
        $member = $this->failure($mailing, MemberMailingFailure::BY_POST);
        $this->general(MemberMailing::PAUSED, 60);
        $vote = $this->vote($this->ahead(0, Assembly::OPEN, 'Open Assembly'), AssemblyVote::CLOSED);
        $this->candidate($vote, null, 'Ada Alpha (example)');
        $this->endedWithBoard(5, 'Board Assembly');
        $this->ahead(-60, Assembly::ENDED, 'Minutes Assembly', ['ended_at' => now()->subDays(40)]);

        $lines = [...app(AssemblyAttention::class)->memberLines(now()), ...app(AssemblyAttention::class)->assemblyLines(now())];
        $this->assertGreaterThanOrEqual(7, count($lines));
        $text = json_encode($lines);
        foreach (['Ada', 'Alpha', $member->first_name, $member->last_name, $member->email, 'example'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $text);
        }
        $page = $this->overview($this->admin)->assertOk()->getContent();
        $this->assertStringNotContainsString('Ada Alpha', $page);
    }

    public function test_the_title_is_escaped_in_a_line(): void
    {
        $this->ahead(20, Assembly::DRAFT, '<script>alert(1)</script>');

        $this->overview($this->admin)->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('Invite to &lt;script&gt;alert(1)&lt;/script&gt; by', false);
    }

    public function test_the_overview_reads_no_voter_or_ballot_table(): void
    {
        $assembly = $this->endedWithBoard(5, 'Board Assembly');
        $this->vote($assembly, AssemblyVote::CLOSED, ['position' => 2]);
        $this->ahead(20);

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $this->overview($this->admin)->assertOk()->assertSee('Needs attention');

        $this->assertNotEmpty($queries);
        foreach ($queries as $sql) {
            $this->assertStringNotContainsString('assembly_voters', $sql);
            $this->assertStringNotContainsString('assembly_ballots', $sql);
        }
    }

    public function test_the_class_gives_an_admin_the_lines_with_the_owner_admin(): void
    {
        $this->ahead(20);
        $this->actingAs($this->admin);

        $lines = app(Attention::class)->forCurrentUser();
        $mine = array_values(array_filter($lines, fn ($line) => str_starts_with($line['text'], 'Invite to ')));
        $this->assertCount(1, $mine);
        $this->assertSame('Admin', $mine[0]['owner']);
        $this->assertSame('Open the assembly', $mine[0]['action']);
        $this->assertSame(route('admin.assembly.edit', Assembly::query()->firstOrFail()->id), $mine[0]['url']);
    }

    public function test_board_line_and_link_are_absent_when_only_an_auditor_was_elected(): void
    {
        $assembly = $this->ahead(-3, Assembly::ENDED, 'Auditor Assembly', ['ended_at' => now()->subDays(2)]);
        $vote = $this->electionWith($assembly, AssemblyVote::CONFIRMED, AssemblyCandidate::ELECTED);
        $vote->forceFill(['board_part' => null])->save();

        $this->overview($this->admin)->assertOk()->assertDontSee('The board list waits');
        $this->actingAs($this->admin)->get(route('admin.assembly.edit', $assembly))->assertOk()->assertDontSee('Update the board list');

        // Marked as the whole board, or three elections that nobody marked: then it can be the board.
        $vote->forceFill(['board_part' => BoardUpdate::WHOLE])->save();
        $this->overview($this->admin)->assertSee('The board list waits');
        $vote->forceFill(['board_part' => null])->save();
        $this->electionWith($assembly, AssemblyVote::CONFIRMED, AssemblyCandidate::ELECTED);
        $this->electionWith($assembly, AssemblyVote::CONFIRMED, AssemblyCandidate::ELECTED);
        $this->overview($this->admin)->assertSee('The board list waits');
        $this->actingAs($this->admin)->get(route('admin.assembly.edit', $assembly))->assertSee('Update the board list');
    }
}
