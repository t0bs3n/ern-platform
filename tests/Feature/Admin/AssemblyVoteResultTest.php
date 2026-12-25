<?php

namespace Tests\Feature\Admin;

use App\Admin\LogLines;
use App\Assembly\Attendance;
use App\Assembly\CastBallot;
use App\Assembly\Confirm;
use App\Assembly\PageState;
use App\Assembly\VoteControl;
use App\Models\Assembly;
use App\Models\AssemblyAttendance;
use App\Models\AssemblyBallot;
use App\Models\AssemblyCandidate;
use App\Models\AssemblyVote;
use App\Models\AssemblyVoteExclusion;
use App\Models\AssemblyVoter;
use App\Models\MemberAdminLog;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R8-14: counting at closing, confirming, and the acceptance of an elected candidate. Invented members only. */
class AssemblyVoteResultTest extends TestCase
{
    use RefreshDatabase;
    use VoteTestHelpers;

    private Assembly $assembly;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdmin();
        $this->assembly = $this->assembly(Assembly::OPEN);
    }

    private function fresh(): \Illuminate\Foundation\Testing\TestCase|static
    {
        return $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs($this->admin);
    }

    /** @param  list<string>  $answers */
    private function question(array $answers, string $majority = 'simple'): AssemblyVote
    {
        $vote = $this->vote($this->assembly, AssemblyVote::OPEN, ['majority' => $majority]);
        foreach ($answers as $answer) {
            $this->assertNull(app(CastBallot::class)->question($this->voter($this->assembly), $vote, $answer));
        }

        return $vote;
    }

    /**
     * @param  list<int>  $votes  votes per candidate; each ballot gives one vote, so the first ballots go to the first candidates
     * @return array{AssemblyVote, list<AssemblyCandidate>}
     */
    private function election(array $votes, int $places, int $empty = 0): array
    {
        $vote = $this->vote($this->assembly, AssemblyVote::OPEN, ['kind' => AssemblyVote::ELECTION, 'places' => $places, 'position' => 2]);
        $candidates = [];
        foreach ($votes as $i => $n) {
            $candidates[] = $this->candidate($vote, null, 'Candidate '.($i + 1).' (example)', $i + 1);
        }
        foreach ($votes as $i => $n) {
            for ($k = 0; $k < $n; $k++) {
                $this->assertNull(app(CastBallot::class)->election($this->voter($this->assembly), $vote, [(string) $candidates[$i]->id]));
            }
        }
        for ($k = 0; $k < $empty; $k++) {
            $this->assertNull(app(CastBallot::class)->election($this->voter($this->assembly), $vote, []));
        }

        return [$vote, $candidates];
    }

    private function close(AssemblyVote $vote): TestResponse
    {
        return $this->actingAs($this->admin)->post($this->path($this->assembly, $vote, '/close'));
    }

    private function confirm(AssemblyVote $vote): TestResponse
    {
        return $this->fresh()->post($this->path($this->assembly, $vote, '/confirm'));
    }

    public function test_closing_a_question_writes_the_counts_and_passed(): void
    {
        $vote = $this->question(['yes', 'yes', 'yes', 'no', 'abstain', 'abstain']);

        $this->close($vote)->assertSessionHasNoErrors();

        $vote = $vote->fresh();
        $this->assertSame('closed', $vote->status);
        $this->assertSame([3, 1, 2, 6], [$vote->yes_count, $vote->no_count, $vote->abstain_count, $vote->ballots_count]);
        $this->assertTrue($vote->passed);
        $this->assertNull($vote->empty_count);
    }

    public function test_a_failed_question_and_a_three_quarters_question_are_judged_by_their_rule(): void
    {
        $lost = $this->question(['yes', 'no']);
        $statute = $this->question(['yes', 'yes', 'no'], 'three_quarters');
        $this->close($lost);
        $this->close($statute);

        $this->assertFalse($lost->fresh()->passed);
        $this->assertFalse($statute->fresh()->passed);
    }

    public function test_closing_an_election_writes_votes_rank_and_outcome(): void
    {
        [$vote, $c] = $this->election([3, 2, 2, 1], 2, 1);

        $this->close($vote)->assertSessionHasNoErrors();

        $vote = $vote->fresh();
        $this->assertSame([9, 1], [$vote->ballots_count, $vote->empty_count]);
        $this->assertNull($vote->passed);
        $rows = AssemblyCandidate::query()->orderBy('position')->get();
        $this->assertSame([3, 2, 2, 1], $rows->pluck('votes')->all());
        $this->assertSame([1, 2, 2, 4], $rows->pluck('rank')->all());
        $this->assertSame(['elected', 'tie', 'tie', 'not_elected'], $rows->pluck('outcome')->all());
    }

    public function test_closing_writes_present_count_from_entitled_members(): void
    {
        $vote = $this->question(['yes', 'no']);
        $extraordinary = User::factory()->extraordinary()->create();
        $this->attend($this->assembly, $extraordinary);
        $left = $this->voter($this->assembly);
        AssemblyAttendance::query()->where('user_id', $left->id)->update(['left_at' => now()]);
        $this->actingAs($this->admin);
        $subject = $this->voter($this->assembly);
        $vote->forceFill(['subject_user_id' => $subject->id])->save();
        $excluded = $this->voter($this->assembly);
        (new AssemblyVoteExclusion)->forceFill(['vote_id' => $vote->id, 'user_id' => $excluded->id])->save();

        $this->close($vote)->assertSessionHasNoErrors();

        // The two who voted are the only ones still entitled: the extraordinary member, the member who left without voting, the subject and the left-out member are not counted.
        $this->assertSame(2, $vote->fresh()->present_count);
    }

    public function test_a_member_who_voted_and_then_left_is_counted_in_present_count(): void
    {
        $vote = $this->question(['yes', 'no', 'yes']);
        $gone = AssemblyVoter::query()->where('vote_id', $vote->id)->orderBy('user_id')->value('user_id');
        AssemblyAttendance::query()->where('user_id', $gone)->update(['left_at' => now()]);
        $notVoted = $this->voter($this->assembly);
        // This one voted in another vote only, and does not count here (R1-84).
        $this->assertNull(app(CastBallot::class)->question($notVoted, $this->vote($this->assembly, AssemblyVote::OPEN, ['position' => 3]), 'yes'));
        AssemblyAttendance::query()->where('user_id', $notVoted->id)->update(['left_at' => now()]);

        $this->close($vote)->assertSessionHasNoErrors();

        // Two are still entitled, the one who voted and left is added; the one who left without voting is not.
        $this->assertSame(3, $vote->fresh()->present_count);
        $this->assertSame(3, $vote->fresh()->ballots_count);
    }

    public function test_closing_refuses_when_voters_and_ballots_differ(): void
    {
        $vote = $this->question(['yes', 'no', 'yes']);
        AssemblyBallot::query()->where('vote_id', $vote->id)->limit(1)->delete();
        $records = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$records) {
            $records[] = [$e->level, $e->message, $e->context];
        });

        $this->close($vote)->assertSessionHasErrors('vote');

        $this->assertSame(AssemblyVote::MISMATCH, session('errors')->first('vote'));
        $vote = $vote->fresh();
        $this->assertSame('open', $vote->status);
        $this->assertNull($vote->ballots_count);
        $this->assertNull($vote->yes_count);
        $this->assertNull($vote->passed);
        $this->assertNull($vote->closed_at);
        $this->assertSame(0, MemberAdminLog::query()->where('action', MemberAdminLog::VOTE_CLOSED)->count());
        $this->assertSame([['warning', 'Vote counts did not match.', ['vote' => $vote->id]]], $records);
    }

    public function test_the_mismatch_message_names_tobi(): void
    {
        $this->assertSame('The counts do not match. The vote stays open. Cancel it and hold it again, and tell Tobi.', AssemblyVote::MISMATCH);
    }

    public function test_closing_refuses_an_unknown_answer_or_candidate(): void
    {
        $question = $this->question(['yes']);
        $voter = $this->voter($this->assembly);
        (new AssemblyVoter)->forceFill(['vote_id' => $question->id, 'user_id' => $voter->id])->save();
        DB::table('assembly_ballots')->insert(['id' => bin2hex(random_bytes(16)), 'vote_id' => $question->id, 'answer' => 'maybe', 'choices' => null]);
        [$election, $c] = $this->election([1], 1);
        $other = $this->voter($this->assembly);
        (new AssemblyVoter)->forceFill(['vote_id' => $election->id, 'user_id' => $other->id])->save();
        DB::table('assembly_ballots')->insert(['id' => bin2hex(random_bytes(16)), 'vote_id' => $election->id, 'answer' => null, 'choices' => '999999']);

        $this->close($question)->assertSessionHasErrors('vote');
        $this->close($election)->assertSessionHasErrors('vote');

        $this->assertSame(['open', 'open'], [$question->fresh()->status, $election->fresh()->status]);
        $this->assertNull($election->fresh()->ballots_count);
        $this->assertNull($c[0]->fresh()->outcome);
    }

    public function test_closing_keeps_voters_and_ballots_until_confirmed(): void
    {
        $vote = $this->question(['yes', 'no']);
        $this->close($vote);

        $this->assertSame(2, AssemblyVoter::query()->where('vote_id', $vote->id)->count());
        $this->assertSame(2, AssemblyBallot::query()->where('vote_id', $vote->id)->count());
    }

    public function test_confirm_deletes_voters_ballots_and_exclusions_and_keeps_counts_and_candidates(): void
    {
        [$vote, $c] = $this->election([2, 1], 1, 1);
        $left = $this->named('Left', 'Out');
        (new AssemblyVoteExclusion)->forceFill(['vote_id' => $vote->id, 'user_id' => $left->id])->save();
        $other = $this->question(['yes']);
        (new AssemblyVoteExclusion)->forceFill(['vote_id' => $other->id, 'user_id' => $left->id])->save();
        $this->close($vote);
        $this->close($other);

        $this->confirm($vote)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(0, AssemblyVoter::query()->where('vote_id', $vote->id)->count());
        $this->assertSame(0, AssemblyBallot::query()->where('vote_id', $vote->id)->count());
        $this->assertSame(0, AssemblyVoteExclusion::query()->where('vote_id', $vote->id)->count());
        // The other vote is untouched.
        $this->assertSame(1, AssemblyVoter::query()->where('vote_id', $other->id)->count());
        $this->assertSame(1, AssemblyBallot::query()->where('vote_id', $other->id)->count());
        $this->assertSame(1, AssemblyVoteExclusion::query()->where('vote_id', $other->id)->count());
        $vote = $vote->fresh();
        $this->assertSame('confirmed', $vote->status);
        $this->assertSame($this->admin->id, $vote->confirmed_by);
        $this->assertNotNull($vote->confirmed_at);
        $this->assertSame([4, 1], [$vote->ballots_count, $vote->empty_count]);
        $this->assertSame([2, 1], $vote->candidates()->pluck('votes')->all());
        $this->assertSame(['elected', 'not_elected'], $vote->candidates()->pluck('outcome')->all());
    }

    public function test_confirm_refuses_when_stored_counts_differ_from_the_tally(): void
    {
        $vote = $this->question(['yes', 'yes', 'no']);
        $this->close($vote);
        $vote->forceFill(['yes_count' => 1])->save();

        $this->confirm($vote)->assertSessionHasErrors('vote');

        $this->assertSame(Confirm::MISMATCH, session('errors')->first('vote'));
        $this->assertSame('closed', $vote->fresh()->status);
        $this->assertSame(3, AssemblyVoter::query()->count());
        $this->assertSame(3, AssemblyBallot::query()->count());
    }

    public function test_the_mismatch_at_confirming_has_its_own_words_without_stays_open(): void
    {
        $this->assertSame('The counts do not match. Nothing was confirmed. Tell Tobi.', Confirm::MISMATCH);
        $this->assertStringNotContainsString('stays open', Confirm::MISMATCH);
    }

    /**
     * After "restore confirms it" a closed vote whose counts do not match can only come from a real fault (a ballot lost or changed
     * by hand). Then the vote stays closed, "Confirm the result" refuses with the words for Tobi, and "End the assembly" is refused with
     * "Close and confirm every vote first.": the assembly stays in session until Tobi has found the fault. Nothing is deleted meanwhile.
     */
    public function test_a_mismatch_at_confirming_keeps_the_assembly_from_ending(): void
    {
        $vote = $this->question(['yes', 'no']);
        $this->close($vote);
        AssemblyBallot::query()->where('vote_id', $vote->id)->limit(1)->delete();

        $this->confirm($vote)->assertSessionHasErrors(['vote' => Confirm::MISMATCH]);
        $this->actingAs($this->admin)->post('/admin/assembly/'.$this->assembly->id.'/end')
            ->assertSessionHasErrors(['assembly' => Attendance::OPEN_VOTES]);

        $this->assertSame('closed', $vote->fresh()->status);
        $this->assertSame('open', $this->assembly->fresh()->status);
        $this->assertSame(2, AssemblyVoter::query()->where('vote_id', $vote->id)->count());
        $this->assertSame(1, AssemblyBallot::query()->where('vote_id', $vote->id)->count());
        $this->assertSame(0, MemberAdminLog::query()->where('action', MemberAdminLog::VOTE_CONFIRMED)->count());
    }

    public function test_confirm_refuses_when_a_ballot_was_removed_after_closing(): void
    {
        $vote = $this->question(['yes', 'no']);
        $this->close($vote);
        AssemblyBallot::query()->where('vote_id', $vote->id)->limit(1)->delete();

        $this->confirm($vote)->assertSessionHasErrors('vote');

        $this->assertSame('closed', $vote->fresh()->status);
        $this->assertSame(2, AssemblyVoter::query()->count());
    }

    public function test_confirm_refuses_open_draft_canceled_and_confirmed_votes(): void
    {
        $open = $this->question(['yes']);
        $draft = $this->vote($this->assembly, AssemblyVote::DRAFT, ['position' => 3]);
        $canceled = $this->vote($this->assembly, AssemblyVote::CANCELED, ['position' => 4]);
        $done = $this->question(['no']);
        $this->close($done);
        $this->confirm($done)->assertSessionHasNoErrors();
        $log = MemberAdminLog::query()->count();

        foreach ([$open, $draft, $canceled, $done] as $vote) {
            $before = $vote->fresh()->status;
            $this->confirm($vote)->assertSessionHasErrors('vote');
            $this->assertSame(AssemblyVote::NOT_CLOSED, session('errors')->first('vote'));
            $this->assertSame($before, $vote->fresh()->status);
        }
        $this->assertSame($log, MemberAdminLog::query()->count());
        $this->assertSame(1, AssemblyVoter::query()->where('vote_id', $open->id)->count());
    }

    public function test_confirm_refused_when_the_assembly_is_not_in_session(): void
    {
        $vote = $this->question(['yes']);
        $this->close($vote);
        $this->assembly->forceFill(['status' => Assembly::ENDED])->save();

        $this->confirm($vote)->assertSessionHasErrors('vote');

        $this->assertSame(VoteControl::NOT_IN_SESSION, session('errors')->first('vote'));
        $this->assertSame('closed', $vote->fresh()->status);
        $this->assertSame(1, AssemblyVoter::query()->count());
    }

    public function test_confirm_writes_one_log_line_with_ids_only(): void
    {
        $vote = $this->question(['yes', 'no']);
        $this->close($vote);
        $records = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$records) {
            $records[] = $e->message;
        });

        $this->confirm($vote);

        $lines = MemberAdminLog::query()->where('action', MemberAdminLog::VOTE_CONFIRMED)->get();
        $this->assertCount(1, $lines);
        $this->assertSame('vote:'.$vote->id, $lines[0]->detail);
        $this->assertSame($this->admin->id, $lines[0]->actor_id);
        $this->assertSame([], $records);
        $this->assertStringNotContainsString('invented budget', json_encode($lines->toArray()));
    }

    public function test_the_log_page_reads_the_new_lines(): void
    {
        $vote = $this->question(['yes']);
        [$election, $c] = $this->election([1], 1);
        $this->close($vote);
        $this->close($election);
        $this->confirm($vote);
        $this->fresh()->post($this->path($this->assembly, $election, '/candidates/'.$c[0]->id.'/accepted'), ['accepted' => '1']);
        $this->fresh()->post($this->path($this->assembly, $election, '/candidates/'.$c[0]->id.'/accepted'), []);

        $texts = MemberAdminLog::query()->whereIn('action', [MemberAdminLog::VOTE_CONFIRMED, MemberAdminLog::ACCEPTANCE_SET, MemberAdminLog::ACCEPTANCE_REMOVED])
            ->orderBy('id')->get()->map(fn ($row) => LogLines::describe('members', $row))->all();

        $this->assertSame(['Confirmed a vote result at a General Assembly', 'Recorded that an elected candidate accepted', 'Removed the acceptance of an elected candidate'], $texts);
    }

    public function test_confirm_page_shows_the_result_and_asks_first(): void
    {
        $vote = $this->question(['yes', 'yes', 'no']);
        $this->close($vote);

        $page = $this->fresh()->get($this->path($this->assembly, $vote, '/confirm'))->assertOk();

        $page->assertSee('Confirm this result?')->assertSee('Yes: 2, No: 1, Abstain: 0.', false)->assertSee('Votes cast: 3.', false)->assertSee('Not confirmed yet.')
            ->assertSee('Confirming deletes the record of who has voted. The result cannot be changed afterwards.');
        $this->assertSame('closed', $vote->fresh()->status);
        $this->assertSame(3, AssemblyVoter::query()->count());
    }

    public function test_confirm_page_for_a_vote_that_is_not_closed_sends_back_with_the_reason(): void
    {
        $vote = $this->question(['yes']);

        $this->fresh()->get($this->path($this->assembly, $vote, '/confirm'))->assertRedirect($this->path($this->assembly, $vote))->assertSessionHasErrors('vote');
    }

    public function test_the_admin_page_shows_the_card_and_the_button_after_closing(): void
    {
        $vote = $this->question(['yes', 'yes', 'no', 'abstain']);
        $this->close($vote);

        $page = $this->actingAs($this->admin)->get($this->path($this->assembly, $vote))->assertOk();
        $page->assertSee('Yes: 2, No: 1, Abstain: 1.', false)->assertSee('Votes cast: 3.', false)->assertSee('Passed.')->assertSee('Not confirmed yet.')
            ->assertSee('Confirm the result')->assertSee('4 of 4 have voted', false)->assertDontSee('Needs three quarters');

        $this->confirm($vote);
        $page = $this->actingAs($this->admin)->get($this->path($this->assembly, $vote))->assertOk();
        $page->assertSee('Recorded who has voted, then deleted it when the result was confirmed. The ballots were never linked to anyone.')
            ->assertDontSee('Not confirmed yet.')->assertDontSee('Confirm the result')->assertDontSee('have voted');
    }

    public function test_a_three_quarters_card_says_so(): void
    {
        $vote = $this->question(['yes', 'yes', 'yes', 'no'], 'three_quarters');
        $this->close($vote);

        $this->actingAs($this->admin)->get($this->path($this->assembly, $vote))->assertSee('Needs three quarters of the votes cast.')->assertSee('Passed.');
    }

    public function test_the_election_card_has_the_table_the_tie_line_and_the_shared_rank_line(): void
    {
        [$tie, $c] = $this->election([3, 2, 2, 1], 2, 1);
        $this->close($tie);
        $page = $this->actingAs($this->admin)->get($this->path($this->assembly, $tie))->assertOk();
        $page->assertSee('Candidate')->assertSee('Rank')->assertSee('Tie')->assertSee('Not elected')->assertSee('Elected')
            ->assertSee('Empty ballots: 1. Ballots cast: 9.', false)->assertSee('Tie: nobody is elected for the tied places. Hold a new election between the tied candidates.')
            ->assertDontSee('Equal votes decide no order');

        [$shared, $d] = $this->election([3, 2, 2, 1], 3);
        $this->close($shared);
        $this->actingAs($this->admin)->get($this->path($this->assembly, $shared))->assertSee('Equal votes decide no order between Candidate 2 (example), Candidate 3 (example).')
            ->assertDontSee('Tie: nobody is elected');
    }

    public function test_the_assembly_can_end_after_every_vote_is_confirmed(): void
    {
        $vote = $this->question(['yes']);
        $this->close($vote);
        $this->actingAs($this->admin)->post('/admin/assembly/'.$this->assembly->id.'/end')->assertSessionHasErrors();
        $this->assertSame(Assembly::OPEN, $this->assembly->fresh()->status);

        $this->confirm($vote);
        $this->actingAs($this->admin)->post('/admin/assembly/'.$this->assembly->id.'/end')->assertSessionHasNoErrors();

        $this->assertSame(Assembly::ENDED, $this->assembly->fresh()->status);
    }

    public function test_accepted_sets_and_removes_the_mark_with_log_lines(): void
    {
        [$vote, $c] = $this->election([2, 1], 1);
        $this->close($vote);
        $url = $this->path($this->assembly, $vote, '/candidates/'.$c[0]->id.'/accepted');

        $this->actingAs($this->admin)->post($url, ['accepted' => '1'])->assertSessionHasNoErrors();
        $first = $c[0]->fresh()->accepted_at;
        $this->assertNotNull($first);
        // The same again changes nothing and writes no second line.
        $this->actingAs($this->admin)->post($url, ['accepted' => '1']);
        $this->assertEquals($first, $c[0]->fresh()->accepted_at);
        $this->assertSame(1, MemberAdminLog::query()->where('action', MemberAdminLog::ACCEPTANCE_SET)->count());
        $this->actingAs($this->admin)->get($this->path($this->assembly, $vote))->assertSee('Accepted the election on');

        $this->actingAs($this->admin)->post($url, [])->assertSessionHasNoErrors();
        $this->assertNull($c[0]->fresh()->accepted_at);
        $line = MemberAdminLog::query()->where('action', MemberAdminLog::ACCEPTANCE_REMOVED)->sole();
        $this->assertSame('vote:'.$vote->id.' candidate:'.$c[0]->id, $line->detail);
        $this->assertSame(1, MemberAdminLog::query()->where('action', MemberAdminLog::ACCEPTANCE_SET)->count());
        $this->assertNull($c[1]->fresh()->accepted_at);
    }

    public function test_accepted_refused_for_tie_and_not_elected_and_for_an_open_vote(): void
    {
        [$vote, $c] = $this->election([2, 2, 1], 1);
        $open = $this->election([1], 1);
        $this->actingAs($this->admin)->post($this->path($this->assembly, $open[0], '/candidates/'.$open[1][0]->id.'/accepted'), ['accepted' => '1'])->assertSessionHasErrors('vote');
        $this->assertNull($open[1][0]->fresh()->accepted_at);

        $this->close($vote);
        foreach ($c as $candidate) {
            $this->actingAs($this->admin)->post($this->path($this->assembly, $vote, '/candidates/'.$candidate->id.'/accepted'), ['accepted' => '1'])->assertSessionHasErrors('vote');
            $this->assertNull($candidate->fresh()->accepted_at);
        }
        $this->assertSame(Confirm::ONLY_ELECTED, session('errors')->first('vote'));
        $this->assertSame(0, MemberAdminLog::query()->where('action', MemberAdminLog::ACCEPTANCE_SET)->count());
    }

    public function test_accepted_works_after_the_assembly_ended_and_not_on_a_canceled_assembly(): void
    {
        [$vote, $c] = $this->election([2, 1], 1);
        $this->close($vote);
        $this->confirm($vote);
        $this->assembly->forceFill(['status' => Assembly::ENDED])->save();
        $url = $this->path($this->assembly, $vote, '/candidates/'.$c[0]->id.'/accepted');

        $this->actingAs($this->admin)->post($url, ['accepted' => '1'])->assertSessionHasNoErrors();
        $this->assertNotNull($c[0]->fresh()->accepted_at);

        $this->assembly->forceFill(['status' => Assembly::CANCELED])->save();
        $this->actingAs($this->admin)->post($url, [])->assertSessionHasErrors('vote');
        $this->assertNotNull($c[0]->fresh()->accepted_at);
    }

    public function test_the_acceptance_of_a_candidate_of_another_vote_is_404(): void
    {
        [$vote, $c] = $this->election([2, 1], 1);
        $other = $this->question(['yes']);
        $this->close($vote);

        $this->actingAs($this->admin)->post($this->path($this->assembly, $other, '/candidates/'.$c[0]->id.'/accepted'), ['accepted' => '1'])->assertNotFound();
        $this->assertNull($c[0]->fresh()->accepted_at);
    }

    public function test_confirmed_line_under_every_confirmed_result(): void
    {
        $a = $this->question(['yes']);
        [$b, $c] = $this->election([1], 1);
        foreach ([$a, $b] as $vote) {
            $this->close($vote);
            $this->confirm($vote);
        }
        $member = $this->voter($this->assembly);

        $html = $this->actingAs($member)->get('/members/assemblies/'.$this->assembly->id)->assertOk()->getContent();

        $this->assertSame(2, substr_count($html, 'Recorded who has voted, then deleted it when the result was confirmed. The ballots were never linked to anyone.'));
        $this->assertStringNotContainsString('Not confirmed yet.', $html);
    }

    public function test_result_text_is_escaped(): void
    {
        [$vote, $c] = $this->election([1], 1);
        $vote->forceFill(['title' => 'Board <script>alert(1)</script>'])->save();
        $c[0]->forceFill(['name' => 'Eve <b>Bold</b> (example)'])->save();
        $this->close($vote);

        $html = $this->actingAs($this->admin)->get($this->path($this->assembly, $vote))->getContent();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringNotContainsString('<b>Bold</b>', $html);
        $this->assertStringContainsString('Eve &lt;b&gt;Bold&lt;/b&gt; (example)', $html);
    }

    public function test_page_state_moves_on_close_and_confirm(): void
    {
        $vote = $this->question(['yes']);
        $open = PageState::of($this->assembly->fresh());
        $this->close($vote);
        $closed = PageState::of($this->assembly->fresh());
        $this->confirm($vote);
        $confirmed = PageState::of($this->assembly->fresh());

        $this->assertCount(3, array_unique([$open, $closed, $confirmed]));
    }

    public function test_closing_reads_ballots_only_by_grouped_counts(): void
    {
        $question = $this->question(['yes', 'no']);
        [$election] = $this->election([1], 1);
        $queries = [];
        DB::listen(function (QueryExecuted $q) use (&$queries) {
            if (str_contains($q->sql, 'assembly_ballots') || str_contains($q->sql, 'assembly_voters')) {
                $queries[] = strtolower($q->sql);
            }
        });

        $this->close($question);
        $this->close($election);

        $this->assertNotEmpty($queries);
        foreach ($queries as $sql) {
            if (str_contains($sql, 'assembly_ballots')) {
                $this->assertStringContainsString('count(', $sql);
                $this->assertStringNotContainsString('select *', $sql);
            } else {
                $this->assertStringContainsString('count(', $sql);
            }
        }
    }

    public function test_confirm_leaves_no_voter_ballot_or_exclusion_row(): void
    {
        $vote = $this->question(['yes', 'no']);
        $left = $this->named('Left', 'Out');
        (new AssemblyVoteExclusion)->forceFill(['vote_id' => $vote->id, 'user_id' => $left->id])->save();
        $this->close($vote);
        $this->confirm($vote);

        $this->assertSame([0, 0, 0], [DB::table('assembly_voters')->count(), DB::table('assembly_ballots')->count(), DB::table('assembly_vote_exclusions')->count()]);
    }

    /** @param  list<string>  $answers */
    private function unopposedVote(array $answers, string $name = 'Ada Alpha (example)'): AssemblyVote
    {
        $vote = $this->unopposed($this->assembly, AssemblyVote::OPEN, $this->named('Ada', 'Alpha'), $name);
        foreach ($answers as $answer) {
            $this->assertNull(app(CastBallot::class)->question($this->voter($this->assembly), $vote, $answer));
        }

        return $vote;
    }

    public function test_closing_passed_unopposed_elects_candidate(): void
    {
        $vote = $this->unopposedVote(['yes', 'yes', 'no', 'abstain']);

        $this->close($vote)->assertSessionHasNoErrors();

        $vote = $vote->fresh();
        $this->assertTrue($vote->passed);
        $row = $vote->candidates()->first();
        $this->assertSame([2, 1, 'elected'], [(int) $row->votes, (int) $row->rank, $row->outcome]);
    }

    /** @return array<string, array{0: list<string>}> */
    public static function failing(): array
    {
        return ['tie' => [['yes', 'no']], 'abstain only' => [['abstain', 'abstain']], 'none' => [[]], 'more no' => [['yes', 'no', 'no']]];
    }

    #[DataProvider('failing')]
    public function test_closing_failed_unopposed_elects_nobody(array $answers): void
    {
        $vote = $this->unopposedVote($answers);

        $this->close($vote)->assertSessionHasNoErrors();

        $this->assertFalse($vote->fresh()->passed);
        $row = $vote->candidates()->first();
        $this->assertSame([null, 'not_elected'], [$row->rank, $row->outcome]);
    }

    public function test_open_unopposed_page_shows_only_n_of_m(): void
    {
        $vote = $this->unopposedVote(['yes', 'no']);

        $page = $this->actingAs($this->admin)->get($this->path($this->assembly, $vote))->assertOk();

        $page->assertSee('2 of 2 have voted')->assertSee('Held as a question with Yes, No and Abstain.');
        $page->assertDontSee('Yes: 1')->assertDontSee('is elected.')->assertDontSee('Accepted the election');
        $this->assertNull($vote->fresh()->yes_count);
    }

    public function test_confirm_unopposed_deletes_voters_ballots(): void
    {
        $vote = $this->unopposedVote(['yes', 'yes', 'no']);
        $this->close($vote);

        $this->confirm($vote)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame([0, 0], [AssemblyVoter::query()->where('vote_id', $vote->id)->count(), AssemblyBallot::query()->where('vote_id', $vote->id)->count()]);
        $vote = $vote->fresh();
        $this->assertSame(['confirmed', 2, 1, 'elected'], [$vote->status, $vote->yes_count, $vote->no_count, $vote->candidates()->first()->outcome]);
    }

    public function test_confirm_refuses_when_unopposed_candidate_votes_differ(): void
    {
        $vote = $this->unopposedVote(['yes', 'yes', 'no']);
        $this->close($vote);
        $vote->candidates()->first()->forceFill(['votes' => 3])->save();

        $this->confirm($vote)->assertSessionHasErrors('vote');

        $this->assertSame(Confirm::MISMATCH, session('errors')->first('vote'));
        $this->assertSame('closed', $vote->fresh()->status);
        $this->assertSame(3, AssemblyVoter::query()->where('vote_id', $vote->id)->count());
    }

    public function test_confirm_refuses_when_unopposed_candidate_outcome_disagrees_with_passed(): void
    {
        $vote = $this->unopposedVote(['yes', 'yes', 'no']);
        $this->close($vote);
        $vote->candidates()->first()->forceFill(['outcome' => 'not_elected'])->save();

        $this->confirm($vote)->assertSessionHasErrors('vote');

        $this->assertSame(Confirm::MISMATCH, session('errors')->first('vote'));
        $this->assertSame('closed', $vote->fresh()->status);
    }

    public function test_confirm_refuses_when_failed_unopposed_candidate_is_marked_elected(): void
    {
        $vote = $this->unopposedVote(['yes', 'no', 'no']);
        $this->close($vote);
        $vote->candidates()->first()->forceFill(['outcome' => 'elected'])->save();

        $this->confirm($vote)->assertSessionHasErrors('vote');

        $this->assertSame(Confirm::MISMATCH, session('errors')->first('vote'));
        $this->assertSame('closed', $vote->fresh()->status);
    }

    public function test_acceptance_tick_for_elected_unopposed_candidate(): void
    {
        $vote = $this->unopposedVote(['yes', 'yes']);
        $this->close($vote);
        $candidate = $vote->candidates()->first();

        $this->actingAs($this->admin)->get($this->path($this->assembly, $vote))->assertSee('Accepted the election');
        $this->actingAs($this->admin)->post($this->path($this->assembly, $vote, '/candidates/'.$candidate->id.'/accepted'), ['accepted' => '1'])->assertSessionHasNoErrors();

        $this->assertNotNull($candidate->fresh()->accepted_at);
        $this->assertSame(1, MemberAdminLog::query()->where('action', MemberAdminLog::ACCEPTANCE_SET)->count());
    }

    public function test_acceptance_refused_for_not_elected_unopposed_candidate(): void
    {
        $vote = $this->unopposedVote(['yes', 'no']);
        $this->close($vote);
        $candidate = $vote->candidates()->first();

        $this->actingAs($this->admin)->get($this->path($this->assembly, $vote))->assertDontSee('Accepted the election');
        $this->actingAs($this->admin)->post($this->path($this->assembly, $vote, '/candidates/'.$candidate->id.'/accepted'), ['accepted' => '1'])->assertSessionHasErrors('vote');

        $this->assertNull($candidate->fresh()->accepted_at);
    }

    public function test_result_card_unopposed_wording_and_escaping(): void
    {
        $vote = $this->unopposedVote(['yes', 'yes', 'no'], 'Ada <b>Alpha</b> (example)');
        $vote->forceFill(['title' => 'Auditor <i>(example)</i>'])->save();
        $this->close($vote);

        $page = $this->actingAs($this->admin)->get($this->path($this->assembly, $vote))->assertOk();

        $page->assertSee('Do you elect Ada &lt;b&gt;Alpha&lt;/b&gt; (example) as Auditor &lt;i&gt;(example)&lt;/i&gt;?', false);
        $page->assertSee('Yes: 2, No: 1, Abstain: 0. Votes cast: 3.', false)->assertSee('Ada &lt;b&gt;Alpha&lt;/b&gt; (example) is elected.', false);
        $page->assertDontSee('<b>Alpha</b>', false)->assertDontSee('Passed.')->assertDontSee('<th>Rank</th>', false);
        $vote->forceFill(['passed' => false])->save();
        $this->actingAs($this->admin)->get($this->path($this->assembly, $vote))->assertSee('is not elected.', false);
    }

    /** R8-42 */
    public function test_confirm_refuses_when_the_votes_of_one_candidate_differ(): void
    {
        [$vote, $c] = $this->election([3, 2, 1], 1);
        $this->close($vote)->assertSessionHasNoErrors();
        $c[1]->fresh()->forceFill(['votes' => 1])->save();

        $this->confirm($vote)->assertSessionHasErrors(['vote' => Confirm::MISMATCH]);

        $this->assertSame('closed', $vote->fresh()->status);
        $this->assertSame(6, AssemblyVoter::query()->count());
        $this->assertSame(6, AssemblyBallot::query()->count());
    }

    /** R1-83: closing one election writes nothing into the candidates of another one. */
    public function test_closing_an_election_changes_no_candidate_of_another_election(): void
    {
        [$first, $mine] = $this->election([2, 1], 1);
        [$second, $others] = $this->election([1, 2], 1);
        $rows = fn (): array => AssemblyCandidate::query()->where('vote_id', $second->id)->orderBy('id')->get()->toArray();
        $before = $rows();

        $this->close($first)->assertSessionHasNoErrors();

        $this->assertSame([2, 1], array_map(fn (AssemblyCandidate $c) => (int) $c->fresh()->votes, $mine));
        $this->assertSame($before, $rows());
        $this->assertNull($others[0]->fresh()->outcome);
        $this->assertSame(AssemblyVote::OPEN, $second->fresh()->status);
    }

    /** R1-87: the abstentions of an election are compared too. */
    public function test_confirm_refuses_when_the_empty_ballots_of_an_election_differ(): void
    {
        [$vote] = $this->election([1], 1, 2);
        $this->close($vote)->assertSessionHasNoErrors();
        $this->assertSame(2, $vote->fresh()->empty_count);
        $vote->fresh()->forceFill(['empty_count' => 1])->save();

        $this->confirm($vote)->assertSessionHasErrors(['vote' => Confirm::MISMATCH]);

        $this->assertSame(3, AssemblyBallot::query()->count());
    }
}
