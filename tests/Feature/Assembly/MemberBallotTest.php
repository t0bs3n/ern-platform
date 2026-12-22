<?php

namespace Tests\Feature\Assembly;

use App\Assembly\BallotNotStored;
use App\Assembly\CastBallot;
use App\Assembly\Eligibility;
use App\Assembly\PageState;
use App\Assembly\Tally;
use App\Models\Assembly;
use App\Models\AssemblyAttendance;
use App\Models\AssemblyBallot;
use App\Models\AssemblyCandidate;
use App\Models\AssemblyVote;
use App\Models\AssemblyVoter;
use App\Models\User;
use App\Support\LimitKey;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R8-13: voting on the member's page. Invented members only. */
class MemberBallotTest extends TestCase
{
    use MakesAssemblies;
    use RefreshDatabase;

    private Assembly $assembly;

    private AssemblyVote $question;

    private AssemblyVote $election;

    /** @var list<AssemblyCandidate> */
    private array $candidates = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assembly = $this->assembly(Assembly::OPEN);
        $this->question = $this->vote($this->assembly);
        $this->election = $this->vote($this->assembly, AssemblyVote::OPEN, ['kind' => AssemblyVote::ELECTION, 'places' => 2, 'position' => 2]);
        foreach ([1 => 'Ada Alpha (example)', 2 => 'Ben Beta (example)', 3 => 'Cy Gamma (example)'] as $i => $name) {
            $this->candidates[] = $this->candidate($this->election, null, $name, $i);
        }
    }

    private function url(?AssemblyVote $vote = null, ?Assembly $assembly = null): string
    {
        return '/members/assemblies/'.($assembly ?? $this->assembly)->id.'/votes/'.($vote ?? $this->question)->id.'/ballot';
    }

    private function page(User $member): TestResponse
    {
        return $this->actingAs($member)->get('/members/assemblies/'.$this->assembly->id);
    }

    private function ids(int ...$positions): array
    {
        return array_map(fn (int $p) => (string) $this->candidates[$p]->id, $positions);
    }

    private function counts(): array
    {
        return [AssemblyVoter::query()->count(), AssemblyBallot::query()->count()];
    }

    public function test_present_ordinary_member_votes_yes_and_sees_only_counted(): void
    {
        $member = $this->voter($this->assembly);

        $this->actingAs($member)->post($this->url(), ['ballot_answer' => 'yes'])
            ->assertRedirect('/members/assemblies/'.$this->assembly->id.'#vote-'.$this->question->id)
            ->assertSessionHas('status', 'Your vote is counted.');

        $this->assertSame([1, 1], $this->counts());
        $this->assertSame('yes', AssemblyBallot::query()->first()->answer);
        $this->assertTrue(AssemblyVoter::query()->where('user_id', $member->id)->exists());
        $this->page($member)->assertOk()->assertSee('<p class="x-small" role="status" style="margin:0">Your vote is counted.</p>', false);
    }

    public function test_candidates_appear_in_their_position_order(): void
    {
        $other = $this->assembly(Assembly::OPEN);
        $election = $this->vote($other, AssemblyVote::OPEN, ['kind' => AssemblyVote::ELECTION, 'places' => 1, 'position' => 1]);
        foreach ([1 => 'Zed Last (example)', 2 => 'Mia Middle (example)', 3 => 'Abe First (example)'] as $position => $name) {
            $this->candidate($election, null, $name, $position);
        }
        $member = $this->voter($other);

        $this->actingAs($member)->get('/members/assemblies/'.$other->id)->assertOk()
            ->assertSeeInOrder(['Zed Last (example)', 'Mia Middle (example)', 'Abe First (example)']);
    }

    public function test_present_ordinary_member_casts_an_election_ballot_with_two_names(): void
    {
        $member = $this->voter($this->assembly);

        $this->actingAs($member)->post($this->url($this->election), ['ballot_candidates' => $this->ids(0, 2)])
            ->assertRedirect()->assertSessionHas('status', 'Your vote is counted.');

        $this->assertSame(implode(',', [$this->candidates[0]->id, $this->candidates[2]->id]), AssemblyBallot::query()->first()->choices);
    }

    public function test_election_abstain_button_stores_an_empty_ballot_and_ignores_ticks(): void
    {
        $member = $this->voter($this->assembly);

        $this->actingAs($member)->post($this->url($this->election), ['ballot_candidates' => $this->ids(0, 1), 'ballot_abstain' => '1'])->assertRedirect();

        $this->assertSame('', AssemblyBallot::query()->first()->choices);
        $this->assertSame([1, 1], $this->counts());
    }

    public function test_member_votes_once_in_each_of_two_open_votes(): void
    {
        $member = $this->voter($this->assembly);

        $this->actingAs($member)->post($this->url(), ['ballot_answer' => 'no'])->assertRedirect();
        $this->actingAs($member)->post($this->url($this->election), ['ballot_candidates' => $this->ids(1)])->assertRedirect();

        $this->assertSame([2, 2], $this->counts());
    }

    public function test_second_try_stores_nothing_and_shows_voted_card(): void
    {
        $member = $this->voter($this->assembly);
        $this->actingAs($member)->post($this->url(), ['ballot_answer' => 'yes'])->assertRedirect();

        $this->actingAs($member)->post($this->url(), ['ballot_answer' => 'no'])
            ->assertRedirect('/members/assemblies/'.$this->assembly->id.'#vote-'.$this->question->id)
            ->assertSessionMissing('status');

        $this->assertSame([1, 1], $this->counts());
        $this->assertSame('yes', AssemblyBallot::query()->first()->answer);
        $this->page($member)->assertSee('You have voted already in this vote. Your vote is counted.');
    }

    /** @return array<string, array{string}> */
    public static function reasons(): array
    {
        return [
            'not present' => ['absent'], 'left' => ['left'], 'subject' => ['subject'], 'left out' => ['excluded'],
            'not set' => ['notset'], 'end requested' => ['endrequested'], 'voted' => ['voted'],
        ];
    }

    #[DataProvider('reasons')]
    public function test_each_eligibility_reason_shows_instead_of_the_form(string $case): void
    {
        $this->election->forceFill(['status' => AssemblyVote::DRAFT])->save();
        $member = User::factory()->ordinary()->create();
        $text = match ($case) {
            'absent' => 'You are not on the attendance list.',
            'left' => 'You are not on the attendance list.',
            'subject' => 'You are the subject of this vote',
            'excluded' => 'You are left out of this vote.',
            'notset' => 'Only ordinary members vote (statutes § 15).',
            'endrequested' => 'Only ordinary members vote (statutes § 15).',
            'voted' => 'You have voted already in this vote. Your vote is counted.',
        };
        if ($case !== 'absent') {
            $this->attend($this->assembly, $member);
        }
        match ($case) {
            'left' => AssemblyAttendance::query()->where('user_id', $member->id)->update(['left_at' => now()]),
            'subject' => $this->question->forceFill(['subject_user_id' => $member->id])->save(),
            'excluded' => DB::table('assembly_vote_exclusions')->insert(['vote_id' => $this->question->id, 'user_id' => $member->id]),
            'notset' => $member->forceFill(['membership_kind' => null])->save(),
            'endrequested' => $member->forceFill(['membership_end_requested_at' => now()])->save(),
            default => null,
        };
        if ($case === 'voted') {
            $this->actingAs($member)->post($this->url(), ['ballot_answer' => 'yes']);
        }

        $this->page($member)->assertOk()->assertSee($text)->assertDontSee('Cast my vote');
    }

    public function test_extraordinary_member_sees_you_may_speak_and_no_form(): void
    {
        $member = User::factory()->extraordinary()->create();
        $this->attend($this->assembly, $member);

        $this->page($member)->assertSee('Only ordinary members vote (statutes § 15). You may speak.')->assertDontSee('Cast my vote')->assertDontSee('Ada Alpha');
    }

    public function test_forged_post_for_closed_vote_stores_nothing(): void
    {
        $this->question->forceFill(['status' => AssemblyVote::CLOSED])->save();

        $this->actingAs($this->voter($this->assembly))->post($this->url(), ['ballot_answer' => 'yes'])->assertStatus(422)->assertSee('This vote is not open.');
        $this->assertSame([0, 0], $this->counts());
    }

    public function test_forged_post_for_draft_and_canceled_vote_stores_nothing(): void
    {
        $member = $this->voter($this->assembly);
        foreach ([AssemblyVote::DRAFT, AssemblyVote::CANCELED] as $status) {
            $vote = $this->vote($this->assembly, $status, ['position' => 5]);
            $this->actingAs($member)->post($this->url($vote), ['ballot_answer' => 'yes'])->assertStatus(422);
        }
        $this->assertSame([0, 0], $this->counts());
    }

    public function test_vote_of_another_assembly_answers_404_and_stores_nothing(): void
    {
        $other = $this->assembly(Assembly::OPEN);
        $foreign = $this->vote($other);

        $this->actingAs($this->voter($this->assembly))->post($this->url($foreign), ['ballot_answer' => 'yes'])->assertNotFound();
        $this->assertSame([0, 0], $this->counts());
    }

    public function test_draft_canceled_and_unknown_assembly_answer_404(): void
    {
        $member = $this->voter($this->assembly);
        foreach ([Assembly::DRAFT, Assembly::CANCELED] as $status) {
            $hidden = $this->assembly($status);
            $vote = $this->vote($hidden);
            $this->actingAs($member)->post($this->url($vote, $hidden), ['ballot_answer' => 'yes'])->assertNotFound();
        }
        $this->actingAs($member)->post('/members/assemblies/999999/votes/1/ballot', ['ballot_answer' => 'yes'])->assertNotFound();
        $this->assertSame([0, 0], $this->counts());
    }

    public function test_forged_post_by_extraordinary_member_stores_nothing(): void
    {
        $member = User::factory()->extraordinary()->create();
        $this->attend($this->assembly, $member);

        $this->actingAs($member)->post($this->url(), ['ballot_answer' => 'yes'])->assertStatus(422)->assertSee('Not counted.');
        $this->assertSame([0, 0], $this->counts());
    }

    public function test_forged_post_by_absent_member_stores_nothing(): void
    {
        $this->actingAs(User::factory()->ordinary()->create())->post($this->url(), ['ballot_answer' => 'yes'])->assertStatus(422);
        $this->assertSame([0, 0], $this->counts());
    }

    public function test_question_post_to_election_and_election_post_to_question_are_refused(): void
    {
        $member = $this->voter($this->assembly);

        $this->actingAs($member)->post($this->url($this->election), ['ballot_answer' => 'yes'])->assertStatus(422);
        $this->actingAs($member)->post($this->url($this->question), ['ballot_candidates' => $this->ids(0)])->assertStatus(422);
        $this->actingAs($member)->post($this->url($this->question), ['ballot_abstain' => '1'])->assertStatus(422);
        $this->assertSame([0, 0], $this->counts());
    }

    public function test_too_many_names_shows_page_again_with_ticks_status_422_no_store(): void
    {
        $member = $this->voter($this->assembly);

        $response = $this->actingAs($member)->post($this->url($this->election), ['ballot_candidates' => $this->ids(0, 1, 2)]);

        $response->assertStatus(422)->assertSee('Not counted.')->assertSee('You have 2 votes. Choose at most 2 candidates.');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame(3, substr_count($response->getContent(), ' checked'));
        $this->assertSame([0, 0], $this->counts());
    }

    public function test_refused_ballot_writes_nothing_to_session(): void
    {
        $member = $this->voter($this->assembly);
        $this->actingAs($member)->post($this->url($this->election), ['ballot_candidates' => $this->ids(0, 1, 2)])->assertStatus(422);

        $all = session()->all();
        $this->assertArrayNotHasKey('_old_input', $all);
        $this->assertArrayNotHasKey('errors', $all);
        foreach (array_keys($all) as $key) {
            $this->assertStringNotContainsString('ballot', (string) $key);
        }
        $this->assertSame([], (array) ($all['_flash']['new'] ?? []));
        $this->assertStringNotContainsString($this->ids(0)[0].',', json_encode($all));
    }

    public function test_refused_ticks_only_include_candidates_of_this_vote(): void
    {
        $other = $this->vote($this->assembly, AssemblyVote::OPEN, ['kind' => AssemblyVote::ELECTION, 'places' => 1, 'position' => 3]);
        $foreign = $this->candidate($other, null, 'Foreign Name (example)', 1);
        $member = $this->voter($this->assembly);

        $response = $this->actingAs($member)->post($this->url($this->election), ['ballot_candidates' => [...$this->ids(0), (string) $foreign->id]]);

        $response->assertStatus(422)->assertSee('This candidate is not on this ballot.');
        $this->assertSame(1, substr_count($response->getContent(), ' checked'));
        $this->assertStringNotContainsString('value="'.$foreign->id.'" checked', $response->getContent());
    }

    public function test_missing_answer_shows_choose_yes_no_or_abstain(): void
    {
        $this->actingAs($this->voter($this->assembly))->post($this->url(), [])->assertStatus(422)->assertSee('Choose Yes, No or Abstain.');
        $this->assertSame([0, 0], $this->counts());
    }

    public function test_closed_while_choosing_shows_not_counted_notice(): void
    {
        $member = $this->voter($this->assembly);
        $this->election->forceFill(['status' => AssemblyVote::DRAFT])->save();
        $this->question->forceFill(['status' => AssemblyVote::CLOSED])->save();

        $this->actingAs($member)->post($this->url(), ['ballot_answer' => 'yes'])->assertStatus(422)
            ->assertSee('Not counted.')->assertSee('This vote is not open.')->assertDontSee('Cast my vote');
    }

    public function test_ballot_not_stored_shows_message_and_logs_no_member_vote_or_choice(): void
    {
        $this->mock(CastBallot::class, fn ($mock) => $mock->shouldReceive('question')->andThrow(new BallotNotStored));
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
            $logged[] = [$e->level, $e->message, $e->context];
        });
        $member = $this->voter($this->assembly);

        $response = $this->actingAs($member)->post($this->url(), ['ballot_answer' => 'yes']);

        $response->assertStatus(503)->assertSee('Not counted.')->assertSee('Your vote was not stored. Please press &quot;Cast my vote&quot; again.', false);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame([['warning', 'A ballot could not be stored.', []]], $logged);
    }

    /** R8-41: the database fails during the ballot and again for the page after it. The log then names the member, so never the choice. */
    public function test_a_database_that_stays_away_writes_no_choice_of_an_election_into_the_log(): void
    {
        $this->mock(CastBallot::class, fn ($mock) => $mock->shouldReceive('election')->andThrow(new BallotNotStored));
        foreach ($this->candidates as $i => $candidate) {
            DB::table('assembly_candidates')->where('id', $candidate->id)->update(['id' => 7700 + $i]);
        }
        $logged = '';
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
            $logged .= $e->message.json_encode($e->context, JSON_PARTIAL_OUTPUT_ON_ERROR).($e->context['exception'] ?? '')."\n";
        });
        $member = $this->voter($this->assembly);
        Schema::rename('assembly_candidates', 'assembly_candidates_away');

        try {
            $this->actingAs($member)->post($this->url($this->election), ['ballot_candidates' => ['7700', '7702']])->assertStatus(500);
        } finally {
            Schema::rename('assembly_candidates_away', 'assembly_candidates');
        }

        $this->assertStringContainsString('assembly_candidates', $logged, 'the second failure is logged');
        $this->assertDoesNotMatchRegularExpression('/770[0-2]/', $logged);
    }

    public function test_success_flash_is_exactly_your_vote_is_counted(): void
    {
        $this->actingAs($this->voter($this->assembly))->post($this->url(), ['ballot_answer' => 'yes']);

        $this->assertSame('Your vote is counted.', session('status'));
        $this->assertNull(session('_old_input'));
    }

    public function test_voted_card_shows_no_option_and_no_checked_input(): void
    {
        $member = $this->voter($this->assembly);
        $this->actingAs($member)->post($this->url($this->election), ['ballot_candidates' => $this->ids(0)]);
        $this->actingAs($member)->post($this->url(), ['ballot_answer' => 'no']);

        $response = $this->page($member)->assertOk()->assertSee('Your vote is counted.')->assertDontSee('Ada Alpha');
        $this->assertStringNotContainsString(' checked', $response->getContent());
        $this->assertStringNotContainsString('type="radio"', $response->getContent());
    }

    public function test_page_html_holds_no_count_while_open(): void
    {
        $this->app->bind(Tally::class, fn () => throw new \LogicException('Tally must not run on the member page.'));
        $member = $this->voter($this->assembly);
        $this->actingAs($member)->post($this->url(), ['ballot_answer' => 'yes']);
        $queries = [];
        DB::listen(function (QueryExecuted $q) use (&$queries) {
            $queries[] = $q->sql;
        });

        $html = $this->page($member)->assertOk()->getContent();

        foreach ($queries as $sql) {
            $this->assertStringNotContainsString('assembly_ballots', $sql);
        }
        $this->assertDoesNotMatchRegularExpression('/\b\d+\s+of\s+\d+\b/', strip_tags($html));
    }

    public function test_candidate_names_only_in_form_of_open_election_for_entitled_member(): void
    {
        $this->assertStringContainsString('Ada Alpha (example)', $this->page($this->voter($this->assembly))->getContent());

        $absent = User::factory()->ordinary()->create();
        $extraordinary = User::factory()->extraordinary()->create();
        $this->attend($this->assembly, $extraordinary);
        $voted = $this->voter($this->assembly);
        $this->actingAs($voted)->post($this->url($this->election), ['ballot_candidates' => $this->ids(0)]);
        foreach ([$absent, $extraordinary, $voted] as $member) {
            $this->page($member)->assertOk()->assertDontSee('Ada Alpha');
        }

        $member = $this->voter($this->assembly);
        // Closed: the names stand in the result (R8-14), inside the member area, and not in the voting form.
        $this->election->forceFill(['status' => AssemblyVote::CLOSED])->save();
        $html = $this->page($member)->getContent();
        $this->assertStringContainsString('Ada Alpha', $html);
        $this->assertStringNotContainsString('ballot_candidates', $html);
        $this->election->forceFill(['status' => AssemblyVote::DRAFT])->save();
        $this->page($member)->assertDontSee('Ada Alpha');
    }

    public function test_candidates_not_on_any_public_page(): void
    {
        foreach (['/', '/about', '/news', '/events', '/database', '/members/assemblies/'.$this->assembly->id] as $address) {
            $response = $this->get($address);
            $this->assertStringNotContainsString('Ada Alpha', (string) $response->getContent(), $address);
        }
        foreach (['/feed', '/news/feed', '/events/feed', '/database/feed'] as $address) {
            $this->assertStringNotContainsString('Ada Alpha', (string) $this->get($address)->getContent(), $address);
        }
    }

    public function test_form_carries_no_member_id_and_candidate_values_are_candidate_ids(): void
    {
        $member = $this->voter($this->assembly);
        $html = $this->page($member)->getContent();

        foreach ($this->candidates as $candidate) {
            $this->assertStringContainsString('name="ballot_candidates[]" value="'.$candidate->id.'"', $html);
        }
        $this->assertStringNotContainsString('name="user_id"', $html);
        $this->assertStringNotContainsString('name="member', $html);
        $this->assertStringContainsString('autocomplete="off"', $html);
        $this->assertStringContainsString('data-ballot', $html);
        $this->assertStringContainsString('action="'.url($this->url()).'"', $html);
        $this->assertSame(0, substr_count($html, ' checked'));
        $this->assertStringContainsString('Your vote is secret. You cannot change it after casting it.', $html);
        $this->assertStringContainsString('You have up to 2 votes, at most one per candidate. You may give fewer.', $html);
    }

    public function test_cast_writes_no_log_job_mail_or_cache_key_with_choice(): void
    {
        Queue::fake();
        Mail::fake();
        $logged = [];
        $keys = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
            $logged[] = $e->message;
        });
        Event::listen(KeyWritten::class, function (KeyWritten $e) use (&$keys) {
            $keys[] = [$e->key, $e->value];
        });
        $member = $this->voter($this->assembly);

        $this->actingAs($member)->post($this->url(), ['ballot_answer' => 'no']);
        $this->actingAs($member)->post($this->url($this->election), ['ballot_candidates' => $this->ids(1)]);

        $this->assertSame([], $logged);
        Queue::assertNothingPushed();
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        foreach ($keys as [$key, $value]) {
            $this->assertStringNotContainsString('ballot_', (string) $key);
            $this->assertTrue(is_int($value) || is_float($value) || is_numeric($value), 'a cache value that is not a counter: '.$key);
        }
    }

    public function test_cast_does_not_change_page_state(): void
    {
        $member = $this->voter($this->assembly);
        $before = PageState::of($this->assembly);

        $this->actingAs($member)->post($this->url(), ['ballot_answer' => 'yes'])->assertRedirect();

        $this->assertSame($before, PageState::of($this->assembly->fresh()));
    }

    public function test_throttle_eleventh_post_in_a_minute_is_refused_and_other_member_is_not(): void
    {
        $member = $this->voter($this->assembly);
        $other = $this->voter($this->assembly);
        for ($i = 0; $i < 10; $i++) {
            $this->actingAs($member)->post($this->url(), [])->assertStatus(422);
        }

        $this->actingAs($member)->post($this->url(), ['ballot_answer' => 'yes'])->assertStatus(429);
        $this->assertSame([0, 0], $this->counts());
        $this->actingAs($other)->post($this->url(), ['ballot_answer' => 'yes'])->assertRedirect();
    }

    public function test_throttle_key_is_built_by_limitkey(): void
    {
        $member = $this->voter($this->assembly);
        $this->actingAs($member)->post($this->url(), []);

        $key = LimitKey::for('ballot', (string) $member->id);
        $this->assertSame(1, RateLimiter::attempts(md5('assembly-ballot'.$key)));
    }

    public function test_ballot_fields_are_in_dont_flash(): void
    {
        $flashed = (fn () => $this->dontFlash)->call(app(ExceptionHandler::class));

        foreach (['ballot_answer', 'ballot_candidates', 'ballot_abstain'] as $field) {
            $this->assertContains($field, $flashed);
        }
    }

    public function test_text_is_escaped(): void
    {
        $this->question->forceFill(['title' => '<script>alert(1)</script>'])->save();
        $this->candidates[0]->forceFill(['name' => '<b onclick=x>Evil</b>'])->save();

        $html = $this->page($this->voter($this->assembly))->getContent();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<b onclick=x>', $html);
    }

    public function test_cast_too_many_message_singular_for_one_place(): void
    {
        $this->election->forceFill(['places' => 1])->save();
        $member = $this->voter($this->assembly);

        $this->actingAs($member)->post($this->url($this->election), ['ballot_candidates' => $this->ids(0, 1)])
            ->assertStatus(422)->assertSee('You have 1 vote. Choose at most 1 candidate.');
        $this->page($member)->assertSee('You have 1 vote. You may also give none.');
    }

    private function solo(?User $member = null): AssemblyVote
    {
        return $this->unopposed($this->assembly, AssemblyVote::OPEN, $member, 'Una Solo (example)', ['position' => 3]);
    }

    public function test_unopposed_form_names_candidate_for_entitled_member(): void
    {
        $solo = $this->solo();

        $html = $this->page($this->voter($this->assembly))->assertOk()->getContent();

        $this->assertStringContainsString('Do you elect Una Solo (example) as Auditor (example)?', $html);
        $this->assertStringContainsString('<h3 class="x-card-h" style="margin:0">Auditor (example)</h3>', $html);
        $start = strpos($html, 'id="vote-'.$solo->id.'"');
        $this->assertNotFalse($start);
        $next = strpos($html, 'id="vote-', $start + 1);
        $card = $next === false ? substr($html, $start) : substr($html, $start, $next - $start);
        $this->assertSame(3, preg_match_all('/<input[^>]*name="ballot_answer"[^>]*>/', $card, $inputs));
        foreach ($inputs[0] as $input) {
            $this->assertStringContainsString('type="radio"', $input);
        }
        $this->assertStringNotContainsString('ballot_candidates', $card);
        $this->assertStringContainsString('id="a-'.$solo->id.'-yes"', $html);
        $this->assertStringContainsString('id="a-'.$solo->id.'-abstain"', $html);
    }

    public function test_unopposed_name_hidden_from_members_who_may_not_vote_and_public_pages(): void
    {
        $this->solo();
        $absent = User::factory()->ordinary()->create();
        $extraordinary = User::factory()->extraordinary()->create();
        $this->attend($this->assembly, $extraordinary);
        $voted = $this->voter($this->assembly);
        $this->actingAs($voted)->post($this->url($this->question), ['ballot_answer' => 'yes']);
        $other = $this->voter($this->assembly);
        $this->actingAs($other)->post($this->url(AssemblyVote::query()->where('topic', 'election')->where('kind', 'question')->firstOrFail()), ['ballot_answer' => 'yes']);

        foreach ([$absent, $extraordinary, $other] as $member) {
            $this->page($member)->assertOk()->assertDontSee('Una Solo')->assertSee('Auditor (example)');
        }
        auth()->logout();
        $this->flushSession();
        $this->get('/members/assemblies/'.$this->assembly->id)->assertRedirect('/members/sign-in');
        foreach (['/', '/about', '/news', '/events', '/database', '/feed'] as $address) {
            $this->assertStringNotContainsString('Una Solo', (string) $this->get($address)->getContent(), $address);
        }
    }

    public function test_unopposed_yes_no_abstain_are_counted(): void
    {
        $solo = $this->solo();
        foreach (['yes', 'no', 'abstain'] as $answer) {
            $this->actingAs($this->voter($this->assembly))->post($this->url($solo), ['ballot_answer' => $answer])
                ->assertSessionHas('status', 'Your vote is counted.');
        }

        $tally = app(Tally::class)->forVote($solo);

        $this->assertSame([1, 1, 1], [$tally['yes'], $tally['no'], $tally['abstain']]);
        $this->assertSame(3, AssemblyVoter::query()->where('vote_id', $solo->id)->count());
    }

    public function test_candidate_ids_posted_to_unopposed_vote_store_nothing(): void
    {
        $solo = $this->solo();
        $candidate = $solo->candidates()->first();
        $member = $this->voter($this->assembly);

        $this->actingAs($member)->post($this->url($solo), ['ballot_candidates' => [(string) $candidate->id]])->assertStatus(422);
        $this->assertSame(0, AssemblyVoter::query()->where('vote_id', $solo->id)->count() + AssemblyBallot::query()->where('vote_id', $solo->id)->count());
        $this->actingAs($member)->post($this->url($solo), ['ballot_answer' => 'yes'])->assertRedirect();

        $this->assertNull(AssemblyBallot::query()->where('vote_id', $solo->id)->value('choices'));
        $this->assertSame('yes', AssemblyBallot::query()->where('vote_id', $solo->id)->value('answer'));
        $this->assertSame(1, AssemblyBallot::query()->where('vote_id', $solo->id)->count());
    }

    public function test_candidate_may_vote_in_own_unopposed_election(): void
    {
        $candidate = $this->voter($this->assembly);
        $solo = $this->solo($candidate);

        $this->actingAs($candidate)->post($this->url($solo), ['ballot_answer' => 'yes'])->assertSessionHas('status', 'Your vote is counted.');

        $this->assertTrue(AssemblyVoter::query()->where('vote_id', $solo->id)->where('user_id', $candidate->id)->exists());
    }

    public function test_election_cast_on_converted_vote_is_refused(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $vote = $this->vote($assembly, AssemblyVote::OPEN, ['kind' => AssemblyVote::ELECTION, 'topic' => 'election', 'places' => 1, 'title' => 'Auditor (example)']);
        $candidate = $this->candidate($vote, null, 'Una Solo (example)');
        $stale = AssemblyVote::query()->find($vote->id);
        AssemblyVote::query()->whereKey($vote->id)->update(['kind' => AssemblyVote::QUESTION]);
        $member = $this->voter($assembly);

        $result = app(CastBallot::class)->election($member, $stale, [(string) $candidate->id]);

        $this->assertSame(Eligibility::NOT_OPEN, $result);
        $this->assertSame(0, AssemblyVoter::query()->where('vote_id', $vote->id)->count());
        $this->assertSame(0, AssemblyBallot::query()->where('vote_id', $vote->id)->count());
    }
}
