<?php

namespace Tests\Feature\Admin;

use App\Admin\LogLines;
use App\Assembly\CastBallot;
use App\Assembly\PageState;
use App\Assembly\Tally;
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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R8-12: opening, closing and canceling votes, and what an admin sees while one is open. Invented members only. */
class AssemblyVoteControlTest extends TestCase
{
    use RefreshDatabase;
    use VoteTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdmin();
    }

    /** An open assembly with a draft question, and a draft election with two ordinary candidates. */
    private function election(Assembly $assembly, int $places = 2, int $candidates = 2): AssemblyVote
    {
        $vote = $this->addElection($assembly, ['places' => $places]);
        foreach (range(1, $candidates) as $i) {
            $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/candidates'), ['member' => $this->named('Candi'.$i, 'Name'.$i)->id])->assertSessionHasNoErrors();
        }

        return $vote;
    }

    public function test_single_candidate_draft_shows_the_question_notice(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $vote = $this->addElection($assembly, ['title' => 'Auditor (invented)', 'places' => 1]);
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/candidates'), ['member' => $this->named('Anna', 'Auditor')->id]);

        $this->actingAs($this->admin)->get($this->path($assembly, $vote))
            ->assertSee('One candidate for one place: members will be asked "Do you elect Anna Auditor as Auditor (invented)?" and answer Yes, No or Abstain. Anna Auditor is elected when more than half of the votes cast are Yes.', false)
            ->assertDontSee('Hold this as a question instead');
    }

    public function test_opening_single_candidate_election_holds_it_as_question_with_candidate(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $vote = $this->addElection($assembly, ['title' => 'Auditor (invented)', 'places' => 1]);
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/candidates'), ['member' => $this->named('Anna', 'Auditor')->id]);

        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/open'))->assertSessionHasNoErrors();

        $vote = $vote->fresh();
        $this->assertSame(['question', 'election', 'simple', 1, 'Auditor (invented)', 'open'], [$vote->kind, $vote->topic, $vote->majority, (int) $vote->places, $vote->title, $vote->status]);
        $this->assertTrue($vote->isUnopposed());
        $this->assertSame(['Anna Auditor'], $vote->candidates()->pluck('name')->all());
        $log = MemberAdminLog::query()->where('action', MemberAdminLog::VOTE_OPENED)->get();
        $this->assertCount(1, $log);
        $this->assertSame('vote:'.$vote->id, $log[0]->detail);
        $this->assertStringNotContainsString('Anna', json_encode($log->toArray()));
        $this->actingAs($this->admin)->get($this->path($assembly, $vote))
            ->assertSee('Office: Auditor (invented). Candidate: Anna Auditor. Held as a question with Yes, No and Abstain.', false);
    }

    public function test_one_candidate_for_two_places_stays_an_election(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $vote = $this->election($assembly, 2, 1);

        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/open'))->assertSessionHasNoErrors();

        $vote = $vote->fresh();
        $this->assertSame(['election', 'open'], [$vote->kind, $vote->status]);
        $this->assertFalse($vote->isUnopposed());
        $this->actingAs($this->admin)->get($this->path($assembly, $vote))->assertDontSee('One candidate for one place');
    }

    public function test_two_candidates_for_one_place_stay_an_election(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $vote = $this->election($assembly, 1, 2);

        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/open'))->assertSessionHasNoErrors();

        $this->assertSame(['election', 'open'], [$vote->fresh()->kind, $vote->fresh()->status]);
        $this->actingAs($this->admin)->get($this->path($assembly, $vote))->assertDontSee('One candidate for one place');
    }

    /** @return array<string, array{0: string}> */
    public static function changedCandidates(): array
    {
        return [
            'extraordinary' => ['extraordinary'], 'end requested' => ['end_requested'], 'ended' => ['ended'], 'unlinked' => ['unlinked'],
        ];
    }

    #[DataProvider('changedCandidates')]
    public function test_single_candidate_no_longer_ordinary_is_refused_at_open(string $change): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $vote = $this->election($assembly, 1, 1);
        $member = User::query()->whereKey(AssemblyCandidate::query()->where('vote_id', $vote->id)->value('user_id'))->firstOrFail();
        $candidate = AssemblyCandidate::query()->where('vote_id', $vote->id)->firstOrFail();
        match ($change) {
            'extraordinary' => $member->forceFill(['membership_kind' => 'extraordinary'])->save(),
            'end_requested' => $member->forceFill(['membership_end_requested_at' => now()])->save(),
            'ended' => $member->forceFill(['membership_ended_at' => now()])->save(),
            'unlinked' => $candidate->forceFill(['user_id' => null])->save(),
        };

        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/open'))->assertSessionHasErrors('vote');

        $this->assertStringContainsString('can no longer be elected', session('errors')->first('vote'));
        $vote = $vote->fresh();
        $this->assertSame(['election', 'draft'], [$vote->kind, $vote->status]);
    }

    public function test_an_election_without_candidates_cannot_be_opened(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $vote = $this->addElection($assembly);
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/open'))->assertSessionHasErrors(['vote' => 'Add at least one candidate.']);
        $this->assertSame('draft', $vote->fresh()->status);
        $this->assertSame(0, MemberAdminLog::count());
    }

    public function test_a_candidate_who_is_no_longer_ordinary_stops_the_opening(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $vote = $this->election($assembly);
        $first = AssemblyCandidate::query()->orderBy('position')->first();
        User::query()->whereKey($first->user_id)->update(['membership_kind' => 'extraordinary']);
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/open'))->assertSessionHasErrors(['vote' => $first->name.' can no longer be elected. Remove the name first.']);
        $this->assertSame('draft', $vote->fresh()->status);
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/candidates/'.$first->id.'/remove'));
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/candidates'), ['member' => $this->named('Eve', 'Third')->id]);
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/open'))->assertSessionHasNoErrors();
        $this->assertSame('open', $vote->fresh()->status);

        // A candidate whose membership ended (the row is unlinked) also stops it.
        $other = $this->election($assembly);
        AssemblyCandidate::query()->where('vote_id', $other->id)->first()->forceFill(['user_id' => null])->save();
        $this->actingAs($this->admin)->post($this->path($assembly, $other, '/open'))->assertSessionHasErrors('vote');
    }

    public function test_the_agenda_box_and_the_subject_are_checked_again_when_opening(): void
    {
        $assembly = $this->assembly(Assembly::OPEN, attributes: ['names_statutes' => true]);
        $vote = $this->addQuestion($assembly, ['topic' => 'statutes']);
        $assembly->forceFill(['names_statutes' => false])->save();
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/open'))->assertSessionHasErrors(['vote' => 'The agenda does not name this topic, so the assembly cannot decide on it (statutes § 13 (5)).']);
        $subject = $this->named('Emil', 'Extra', 'extraordinary');
        $ordinary = $this->addQuestion($assembly, ['topic' => 'make_ordinary']);
        $this->actingAs($this->admin)->put($this->path($assembly, $ordinary, '/subject'), ['member' => $subject->id]);
        $subject->forceFill(['membership_kind' => 'ordinary'])->save();
        $this->actingAs($this->admin)->post($this->path($assembly, $ordinary, '/open'))->assertSessionHasErrors(['vote' => 'Only an extraordinary member can be made ordinary.']);
        $this->assertSame('draft', $ordinary->fresh()->status);
    }

    public function test_open_close_and_cancel_work_only_while_the_assembly_is_open(): void
    {
        $assembly = $this->assembly(Assembly::INVITED);
        $draft = $this->addQuestion($assembly);
        $message = 'Votes can be opened, closed or canceled only while the assembly is in session.';
        foreach (['/open', '/close', '/cancel'] as $tail) {
            $this->actingAs($this->admin)->post($this->path($assembly, $draft, $tail))->assertSessionHasErrors(['vote' => $message]);
        }
        $this->assertSame('draft', $draft->fresh()->status);

        $assembly->forceFill(['status' => Assembly::OPEN])->save();
        $open = $this->addQuestion($assembly);
        $this->actingAs($this->admin)->post($this->path($assembly, $open, '/open'))->assertSessionHasNoErrors();
        foreach ([Assembly::ENDED, Assembly::CANCELED, Assembly::INVITED] as $status) {
            $assembly->forceFill(['status' => $status])->save();
            foreach (['/open', '/close', '/cancel'] as $tail) {
                $this->actingAs($this->admin)->post($this->path($assembly, $open, $tail))->assertSessionHasErrors(['vote' => $message]);
                $this->actingAs($this->admin)->post($this->path($assembly, $draft, $tail))->assertSessionHasErrors(['vote' => $message]);
            }
            $this->assertSame('open', $open->fresh()->status);
            $this->assertSame('draft', $draft->fresh()->status);
        }
        $this->assertSame(['vote_opened'], MemberAdminLog::pluck('action')->all());
    }

    public function test_several_votes_can_be_open_at_once(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $one = $this->addQuestion($assembly);
        $two = $this->election($assembly);
        foreach ([$one, $two] as $vote) {
            $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/open'))->assertSessionHas('status', 'The vote is open.');
        }
        $this->assertSame(['open', 'open'], AssemblyVote::orderBy('id')->pluck('status')->all());
        $row = $one->fresh();
        $this->assertSame($this->admin->id, (int) $row->opened_by);
        $this->assertNotNull($row->opened_at);
        $this->actingAs($this->admin)->post($this->path($assembly, $one, '/open'))->assertSessionHasErrors(['vote' => 'Only a draft vote can be opened.']);
    }

    public function test_close_sets_closed_and_a_ballot_after_closing_is_refused(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $member = $this->voter($assembly);
        $late = $this->voter($assembly);
        $vote = $this->addQuestion($assembly);
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/close'))->assertSessionHasErrors(['vote' => 'This vote is not open.']);
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/open'));
        $this->assertNull(app(CastBallot::class)->question($member, $vote->fresh(), 'yes'));
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/close'))->assertSessionHas('status', 'The vote is closed.');
        $row = $vote->fresh();
        $this->assertSame('closed', $row->status);
        $this->assertSame($this->admin->id, (int) $row->closed_by);
        $this->assertNotNull($row->closed_at);
        $this->assertSame('This vote is not open.', app(CastBallot::class)->question($late, $row, 'yes'));
        $this->assertSame(1, AssemblyBallot::count());
        $this->assertSame(1, AssemblyVoter::count());
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/close'))->assertSessionHasErrors(['vote' => 'This vote is not open.']);
        // The assembly cannot end while the vote is closed and not confirmed.
        $this->actingAs($this->admin)->post('/admin/assembly/'.$assembly->id.'/end')->assertSessionHasErrors('assembly');
    }

    public function test_cancel_deletes_voters_ballots_and_exclusions_and_keeps_candidates(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $voters = [$this->voter($assembly), $this->voter($assembly)];
        $election = $this->election($assembly, 2, 2);
        $question = $this->addQuestion($assembly, ['title' => 'Other question']);
        $out = $this->named('Lina', 'Leftout');
        $this->actingAs($this->admin)->post($this->path($assembly, $election, '/open'));
        $this->actingAs($this->admin)->post($this->path($assembly, $question, '/left-out'), ['member' => $out->id]);
        $this->actingAs($this->admin)->post($this->path($assembly, $question, '/open'));
        $ids = AssemblyCandidate::query()->orderBy('position')->pluck('id')->all();
        $cast = app(CastBallot::class);
        $this->assertNull($cast->election($voters[0], $election->fresh(), [$ids[0]]));
        $this->assertNull($cast->question($voters[0], $question->fresh(), 'yes'));
        $this->assertNull($cast->question($voters[1], $question->fresh(), 'no'));
        $this->assertSame(3, AssemblyBallot::count());

        $this->actingAs($this->admin)->post($this->path($assembly, $question, '/cancel'))->assertSessionHas('status', 'The vote was canceled.');
        $this->assertSame('canceled', $question->fresh()->status);
        $this->assertSame(0, AssemblyVoter::query()->where('vote_id', $question->id)->count());
        $this->assertSame(0, AssemblyBallot::query()->where('vote_id', $question->id)->count());
        $this->assertSame(0, AssemblyVoteExclusion::query()->where('vote_id', $question->id)->count());
        // The other vote is untouched.
        $this->assertSame(1, AssemblyVoter::query()->where('vote_id', $election->id)->count());
        $this->assertSame(1, AssemblyBallot::query()->where('vote_id', $election->id)->count());

        $this->actingAs($this->admin)->post($this->path($assembly, $election, '/cancel'))->assertSessionHasNoErrors();
        $this->assertSame(0, AssemblyVoter::count());
        $this->assertSame(0, AssemblyBallot::count());
        $this->assertSame(2, AssemblyCandidate::count());
        $this->assertSame('canceled', $election->fresh()->status);
        $this->assertSame('This vote is not open.', $cast->question($voters[1], $question->fresh(), 'yes'));
        // A draft can be canceled too, and a canceled vote cannot be opened or canceled again.
        $draft = $this->addQuestion($assembly, ['title' => 'Draft']);
        $this->actingAs($this->admin)->post($this->path($assembly, $draft, '/cancel'))->assertSessionHasNoErrors();
        $this->assertSame('canceled', $draft->fresh()->status);
        $this->actingAs($this->admin)->post($this->path($assembly, $draft, '/open'))->assertSessionHasErrors(['vote' => 'Only a draft vote can be opened.']);
        $this->actingAs($this->admin)->post($this->path($assembly, $draft, '/cancel'))->assertSessionHasErrors(['vote' => 'Only a draft or an open vote can be canceled.']);
    }

    public function test_a_closed_vote_cannot_be_canceled(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $member = $this->voter($assembly);
        $vote = $this->addQuestion($assembly);
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/open'));
        app(CastBallot::class)->question($member, $vote->fresh(), 'abstain');
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/close'));
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/cancel'))->assertSessionHasErrors(['vote' => 'Only a draft or an open vote can be canceled.']);
        $this->actingAs($this->admin)->get($this->path($assembly, $vote, '/cancel'))->assertRedirect($this->path($assembly, $vote));
        $this->assertSame('closed', $vote->fresh()->status);
        $this->assertSame(1, AssemblyBallot::count());
        $this->assertSame(1, AssemblyVoter::count());
        $this->actingAs($this->admin)->get($this->path($assembly, $vote))->assertDontSee('Cancel the vote');
    }

    public function test_the_cancel_page_asks_first(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $vote = $this->addQuestion($assembly);
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/open'));
        $this->actingAs($this->admin)->get($this->path($assembly, $vote, '/cancel'))->assertOk()
            ->assertSee('Cancel this vote? Every ballot cast so far is deleted and nothing is counted.')->assertSee('Back');
        $this->assertSame('open', $vote->fresh()->status);
        $this->assertSame(0, MemberAdminLog::where('action', 'vote_canceled')->count());
        $this->actingAs($this->admin)->get($this->path($assembly, $vote))->assertSee('Cancel the vote')->assertSee('Close the vote');
    }

    public function test_n_of_m_counts_voters_and_entitled_members(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $members = [$this->voter($assembly), $this->voter($assembly), $this->voter($assembly), $this->voter($assembly)];
        $extraordinary = User::factory()->extraordinary()->create();
        $this->attend($assembly, $extraordinary);
        $left = $this->voter($assembly);
        AssemblyAttendance::query()->where('user_id', $left->id)->update(['left_at' => now()]);
        $out = $members[3];
        $subject = $members[2];
        $vote = $this->addQuestion($assembly, ['topic' => 'expulsion']);
        $this->actingAs($this->admin)->put($this->path($assembly, $vote, '/subject'), ['member' => $subject->id]);
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/left-out'), ['member' => $out->id]);
        $this->actingAs($this->admin)->get($this->path($assembly, $vote))->assertSee('Members entitled to vote now: 2.');
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/open'));
        $this->actingAs($this->admin)->get($this->path($assembly, $vote))->assertSee('0 of 2 have voted');
        $this->assertNull(app(CastBallot::class)->question($members[0], $vote->fresh(), 'yes'));
        $this->actingAs($this->admin)->get($this->path($assembly, $vote))->assertSee('1 of 2 have voted');
        $this->actingAs($this->admin)->get('/admin/assembly/'.$assembly->id)->assertSee('1 of 2 have voted')->assertSee('Question')->assertSee('Open');
        $this->assertSame(['voted' => 1, 'entitled' => 2], app(VoteControl::class)->progress($vote->fresh()));
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/close'));
        $this->actingAs($this->admin)->get($this->path($assembly, $vote))->assertSee('1 of 2 have voted');
    }

    public function test_the_open_vote_pages_hold_no_count_per_answer_or_candidate(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $members = [$this->voter($assembly), $this->voter($assembly), $this->voter($assembly)];
        $question = $this->addQuestion($assembly);
        $election = $this->election($assembly, 2, 3);
        foreach ([$question, $election] as $vote) {
            $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/open'));
        }
        $ids = AssemblyCandidate::query()->orderBy('position')->pluck('id')->all();
        $cast = app(CastBallot::class);
        $cast->question($members[0], $question->fresh(), 'yes');
        $cast->question($members[1], $question->fresh(), 'yes');
        $cast->question($members[2], $question->fresh(), 'no');
        $cast->election($members[0], $election->fresh(), [$ids[0], $ids[1]]);
        $cast->election($members[1], $election->fresh(), [$ids[0]]);
        // From here on nothing may count the ballots by answer or candidate.
        $this->app->bind(Tally::class, fn () => new class extends Tally
        {
            public function forVote(AssemblyVote $vote): array
            {
                throw new \LogicException('Tally was called on an admin page.');
            }
        });
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $pages = [
            '/admin/assembly/'.$assembly->id,
            $this->path($assembly, $question), $this->path($assembly, $election),
            $this->path($assembly, $question, '/cancel'), $this->path($assembly, $election, '/cancel'),
        ];
        foreach ($pages as $page) {
            $html = $this->actingAs($this->admin)->get($page)->assertOk()->getContent();
            $this->assertDoesNotMatchRegularExpression('/\b(Yes|No|Abstain)\s*:/i', $html, $page);
            $this->assertDoesNotMatchRegularExpression('/(votes?|ballots?)\s*:\s*\d/i', $html, $page);
            $this->assertStringNotContainsString('Votes cast', $html);
            $this->assertStringNotContainsString('Elected', $html);
        }
        $page = $this->actingAs($this->admin)->get($this->path($assembly, $election))->getContent();
        $this->assertSame(1, preg_match_all('/have voted/', $page));
        $this->assertStringContainsString('2 of 3 have voted', $page);
        foreach ($queries as $sql) {
            // The ballots are never read on these pages, not even to count them.
            $this->assertStringNotContainsString('assembly_ballots', $sql);
        }
        // Closing counts (R8-14), so the throwing Tally goes away before it.
        $this->app->offsetUnset(Tally::class);
        $this->actingAs($this->admin)->post($this->path($assembly, $election, '/close'))->assertSessionHasNoErrors();
        $this->assertSame('closed', $election->fresh()->status);
    }

    public function test_page_state_changes_on_open_and_close_but_not_on_a_cast(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $member = $this->voter($assembly);
        $vote = $this->addQuestion($assembly);
        $draft = PageState::of($assembly->fresh());
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/open'));
        $open = PageState::of($assembly->fresh());
        $this->assertNotSame($draft, $open);
        $this->assertNull(app(CastBallot::class)->question($member, $vote->fresh(), 'yes'));
        $this->assertSame($open, PageState::of($assembly->fresh()));
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/close'));
        $closed = PageState::of($assembly->fresh());
        $this->assertNotSame($open, $closed);
        $other = $this->addQuestion($assembly, ['title' => 'Second']);
        $this->actingAs($this->admin)->post($this->path($assembly, $other, '/open'));
        $this->actingAs($this->admin)->post($this->path($assembly, $other, '/cancel'));
        $this->assertNotSame($closed, PageState::of($assembly->fresh()));
    }

    public function test_the_log_lines_hold_ids_only(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $candidate = $this->named('Secret', 'Candidatename');
        $vote = $this->addElection($assembly, ['title' => 'Secret office wording']);
        $second = $this->addElection($assembly, ['title' => 'Second secret office']);
        foreach ([$vote, $second] as $row) {
            $this->actingAs($this->admin)->post($this->path($assembly, $row, '/candidates'), ['member' => $candidate->id]);
            $this->actingAs($this->admin)->post($this->path($assembly, $row, '/candidates'), ['member' => $this->named('Other', 'Person'.$row->id)->id]);
        }
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/open'));
        $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/close'));
        $this->actingAs($this->admin)->post($this->path($assembly, $second, '/open'));
        $this->actingAs($this->admin)->post($this->path($assembly, $second, '/cancel'));
        $lines = MemberAdminLog::orderBy('id')->get();
        $this->assertSame(['vote_opened', 'vote_closed', 'vote_opened', 'vote_canceled'], $lines->pluck('action')->all());
        $this->assertSame(['vote:'.$vote->id, 'vote:'.$vote->id, 'vote:'.$second->id, 'vote:'.$second->id], $lines->pluck('detail')->all());
        foreach ($lines as $line) {
            $this->assertSame($this->admin->id, (int) $line->actor_id);
            $this->assertNull($line->member_id);
            $this->assertNull($line->role);
            $this->assertStringNotContainsString('Secret', json_encode($line->toArray()));
        }
        $this->assertNotNull(LogLines::describe('members', $lines[0]));
        $this->assertSame('Opened a vote at a General Assembly', LogLines::describe('members', $lines[0]));
    }

    /** R1-83: a member left out of one vote stays left out of it when another vote is canceled. */
    public function test_canceling_a_vote_keeps_the_left_out_members_of_the_others(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $out = $this->named('Lina', 'Leftout');
        [$canceled, $kept] = [$this->addQuestion($assembly), $this->addQuestion($assembly, ['title' => 'Other question'])];
        foreach ([$canceled, $kept] as $vote) {
            $this->actingAs($this->admin)->post($this->path($assembly, $vote, '/left-out'), ['member' => $out->id])->assertSessionHasNoErrors();
        }

        $this->actingAs($this->admin)->post($this->path($assembly, $canceled, '/cancel'))->assertSessionHasNoErrors();

        $this->assertSame([$kept->id], AssemblyVoteExclusion::query()->pluck('vote_id')->all());
        $this->assertSame('draft', $kept->fresh()->status);
    }
}
