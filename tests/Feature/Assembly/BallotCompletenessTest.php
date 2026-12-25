<?php

namespace Tests\Feature\Assembly;

use App\Assembly\CastBallot;
use App\Assembly\Eligibility;
use App\Http\Controllers\MemberBallotController;
use App\Models\Assembly;
use App\Models\AssemblyBallot;
use App\Models\AssemblyVote;
use App\Models\AssemblyVoter;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R1-86: a ballot counts only when the whole form arrived, "Cast my vote" without a name is no abstention, and the words fit the values. */
class BallotCompletenessTest extends TestCase
{
    use MakesAssemblies;
    use RefreshDatabase;

    private Assembly $assembly;

    private AssemblyVote $question;

    private AssemblyVote $election;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assembly = $this->assembly(Assembly::OPEN);
        $this->question = $this->vote($this->assembly, AssemblyVote::OPEN, ['position' => 1]);
        $this->election = $this->vote($this->assembly, AssemblyVote::OPEN, ['kind' => AssemblyVote::ELECTION, 'places' => 2, 'position' => 2]);
        foreach (['Ada Alpha (example)', 'Ben Beta (example)', 'Cy Gamma (example)'] as $i => $name) {
            $this->candidate($this->election, null, $name, $i + 1);
        }
        $this->member = $this->voter($this->assembly);
    }

    private function url(AssemblyVote $vote): string
    {
        return '/members/assemblies/'.$this->assembly->id.'/votes/'.$vote->id.'/ballot';
    }

    private function assertNothingStored(): void
    {
        $this->assertSame([0, 0], [AssemblyVoter::query()->count(), AssemblyBallot::query()->count()]);
    }

    public function test_a_form_that_was_cut_off_is_not_counted_and_the_member_can_vote_again(): void
    {
        $names = $this->election->candidates()->pluck('id')->map(fn ($id) => (string) $id)->all();
        foreach ([[], ['ballot_end' => ''], ['ballot_end' => str_repeat('.', 300).'en'], ['ballot_end' => ['end']]] as $end) {
            $this->actingAs($this->member)->post($this->url($this->question), ['ballot_answer' => 'yes'] + $end)
                ->assertStatus(422)->assertSee(CastBallot::NOT_COMPLETE);
            $this->travel(2)->minutes();
            $this->actingAs($this->member)->post($this->url($this->election), ['ballot_candidates' => [$names[0]]] + $end)
                ->assertStatus(422)->assertSee(CastBallot::NOT_COMPLETE);
            $this->assertNothingStored();
            $this->travel(2)->minutes();
        }

        $this->actingAs($this->member)->post($this->url($this->question), ['ballot_answer' => 'yes', 'ballot_end' => str_repeat('.', 700).MemberBallotController::END])->assertRedirect();
        $this->assertSame(1, AssemblyBallot::query()->where('vote_id', $this->question->id)->count());
    }

    public function test_cast_my_vote_without_a_name_is_no_abstention(): void
    {
        foreach ([[], ['ballot_candidates' => []], ['ballot_candidates' => '']] as $choice) {
            $this->actingAs($this->member)->post($this->url($this->election), $choice + ['ballot_end' => 'end'])
                ->assertStatus(422)->assertSee('Choose at least one candidate, or press "Abstain".');
            $this->assertNothingStored();
        }

        $this->actingAs($this->member)->post($this->url($this->election), ['ballot_abstain' => '1', 'ballot_end' => 'end'])->assertRedirect();
        $this->assertSame('', AssemblyBallot::query()->sole()->choices);
    }

    public function test_who_may_not_vote_or_has_voted_reads_that_and_not_that_the_form_was_cut_off(): void
    {
        $this->actingAs($this->voter($this->assembly))->post($this->url($this->question), ['ballot_answer' => 'no', 'ballot_end' => 'end'])->assertRedirect();
        $this->post($this->url($this->question), ['ballot_answer' => 'yes'])->assertRedirect();
        $this->assertSame('no', AssemblyBallot::query()->sole()->answer);

        $absent = User::factory()->ordinary()->create();
        $this->actingAs($absent)->post($this->url($this->question), ['ballot_answer' => 'yes'])
            ->assertStatus(422)->assertSee(Eligibility::NOT_PRESENT)->assertDontSee(CastBallot::NOT_COMPLETE);
    }

    /** The most important gap of the check of 25 December 2026: with Yes and No the wrong way round, no test failed. */
    public function test_each_answer_carries_its_own_word_and_each_name_its_own_number(): void
    {
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$this->actingAs($this->member)->get('/members/assemblies/'.$this->assembly->id)->assertOk()->getContent());
        $path = new DOMXPath($dom);
        $words = [];
        foreach ($path->query('//form[@data-ballot]//label') as $label) {
            $field = $path->query('.//input', $label)->item(0);
            $this->assertSame($field->getAttribute('id'), $label->getAttribute('for'));
            $words[$field->getAttribute('value')] = trim($label->textContent);
        }

        $names = $this->election->candidates()->pluck('name', 'id')->all();
        $this->assertSame(['yes' => 'Yes', 'no' => 'No', 'abstain' => 'Abstain'], array_diff_key($words, $names));
        $this->assertSame($names, array_intersect_key($words, $names));
    }

    public function test_the_mark_of_the_end_is_the_last_field_of_every_ballot(): void
    {
        $html = $this->actingAs($this->member)->get('/members/assemblies/'.$this->assembly->id)->assertOk()->getContent();

        $this->assertSame(2, preg_match_all('~<form[^>]*data-ballot[^>]*>(.*?)</form>~s', $html, $forms));
        foreach ($forms[1] as $form) {
            preg_match_all('/name="([^"]+)"/', $form, $fields);
            $this->assertSame('ballot_end', end($fields[1]));
        }
    }

    public function test_the_page_asks_for_no_candidate_when_the_member_may_not_vote(): void
    {
        $absent = User::factory()->ordinary()->create();
        $this->actingAs($absent)->get('/members/assemblies/'.$this->assembly->id)->assertOk()->assertDontSee('Ada Alpha (example)');
    }
}
