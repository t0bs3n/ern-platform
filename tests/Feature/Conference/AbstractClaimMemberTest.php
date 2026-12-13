<?php

namespace Tests\Feature\Conference;

use App\Enums\Role;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceAbstractClaim;
use App\Models\ContentLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MakesClaims;
use Tests\TestCase;

/** R4-35: a member claims an abstract as its author, from the abstract page. Invented data only. */
class AbstractClaimMemberTest extends TestCase
{
    use MakesClaims;
    use RefreshDatabase;

    private ConferenceAbstract $abstract;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->conference = $this->makeConference();
        $this->abstract = $this->makeAbstract($this->conference);
        $this->member = $this->makeMember();
    }

    private function page(ConferenceAbstract $abstract): string
    {
        return '/conferences/'.$this->conference->slug.'/abstracts/'.$abstract->id;
    }

    /** @param array<string, mixed> $data */
    private function claim(array $data = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->member)->post('/members/profile/abstract-claims', $data + ['abstract' => $this->abstract->id, 'author' => '0', 'note' => '']);
    }

    public function test_a_guest_sees_no_claim_card_and_no_researcher_link(): void
    {
        $member = $this->makeListedMember();
        $this->makeClaim($member, $this->abstract, 0, ConferenceAbstractClaim::CONFIRMED);

        $this->get($this->page($this->abstract))->assertOk()
            ->assertDontSee('Is this your abstract?')->assertDontSee('This is my abstract')->assertDontSee('Researcher page')
            ->assertDontSee('/members/'.$member->slug);
    }

    public function test_a_member_sees_the_claim_form_with_only_this_abstracts_authors(): void
    {
        $this->makeAbstract($this->conference, 'Another one', ['Zed Other']);

        $this->actingAs($this->member)->get($this->page($this->abstract))->assertOk()
            ->assertSee('Is this your abstract?')
            ->assertSee('If you are one of the authors, tell the conference team which one.')
            ->assertSee('I am')->assertSee('Anna Berg')->assertSee('Carl Dahl')->assertDontSee('Zed Other')
            ->assertSee('A note to the conference team (optional)')
            ->assertSee('Anything that helps the team check it. At most 500 characters.')
            ->assertSee('This is my abstract');
    }

    public function test_no_card_for_an_abstract_without_authors(): void
    {
        $none = $this->makeAbstract($this->conference, 'No authors', []);

        $this->actingAs($this->member)->get($this->page($none))->assertOk()->assertDontSee('Is this your abstract?');
        $this->claim(['abstract' => $none->id])->assertSessionHasErrors(['author' => 'This abstract has no list of authors to choose from.']);
        $this->assertSame(0, ConferenceAbstractClaim::count());
    }

    public function test_a_member_claims_an_author_and_sees_the_waiting_state(): void
    {
        $this->claim(['author' => '1', 'note' => 'I wrote the second part.'])
            ->assertRedirect($this->page($this->abstract).'#author-claim')
            ->assertSessionHas('status', 'Thank you. The conference team checks your claim. You see the answer here and under My details.');

        $claim = ConferenceAbstractClaim::firstOrFail();
        $this->assertSame($this->member->id, $claim->user_id);
        $this->assertSame(1, $claim->author_position);
        $this->assertSame('Carl Dahl', $claim->author_name);
        $this->assertSame('I wrote the second part.', $claim->note);
        $this->assertSame('open', $claim->status);
        $this->assertNull($claim->confirmed_position);

        $this->actingAs($this->member)->get($this->page($this->abstract))->assertSee('You claimed this abstract as Carl Dahl. The conference team has not checked it yet.')
            ->assertSee('Withdraw my claim')->assertDontSee('This is my abstract');
        $this->assertSame(0, ContentLog::count());
    }

    public function test_the_author_name_is_copied_by_the_server_not_typed(): void
    {
        $this->claim(['author' => '0', 'author_name' => 'Somebody Else', 'status' => 'confirmed', 'confirmed_position' => '0', 'refusal_reason' => 'x'])->assertSessionHasNoErrors();

        $claim = ConferenceAbstractClaim::firstOrFail();
        $this->assertSame('Anna Berg', $claim->author_name);
        $this->assertSame('open', $claim->status);
        $this->assertNull($claim->confirmed_position);
        $this->assertNull($claim->refusal_reason);
    }

    public function test_a_position_outside_the_list_is_refused(): void
    {
        foreach (['2', '-1', '', 'abc', '99999', '0.5'] as $bad) {
            $this->claim(['author' => $bad])->assertRedirect($this->page($this->abstract).'#author-claim')
                ->assertSessionHasErrors(['author' => 'Choose which author you are.']);
        }
        $this->actingAs($this->member)->post('/members/profile/abstract-claims', ['abstract' => $this->abstract->id, 'author' => ['0']])
            ->assertSessionHasErrors(['author' => 'Choose which author you are.']);
        $this->actingAs($this->member)->post('/members/profile/abstract-claims', ['abstract' => $this->abstract->id])
            ->assertSessionHasErrors(['author' => 'Choose which author you are.']);
        $this->assertSame(0, ConferenceAbstractClaim::count());
    }

    public function test_the_card_shows_the_not_sent_notice_and_the_error_at_the_field(): void
    {
        $this->actingAs($this->member)->followingRedirects()->post('/members/profile/abstract-claims', ['abstract' => $this->abstract->id, 'author' => '', 'note' => 'Kept text'])
            ->assertOk()->assertSee('Not sent.')->assertSee('Choose which author you are.')->assertSee('Kept text');
    }

    public function test_a_second_claim_on_the_same_abstract_is_refused(): void
    {
        $this->claim()->assertSessionHasNoErrors();
        $this->claim(['author' => '1'])->assertSessionHasErrors(['claim' => 'You have already claimed this abstract.']);
        $this->assertSame(1, ConferenceAbstractClaim::count());
        // Another member may claim the same author: the team decides.
        $this->claim(['author' => '0'], $this->makeMember())->assertSessionHasNoErrors();
        $this->assertSame(2, ConferenceAbstractClaim::count());
    }

    public function test_a_claim_on_a_hidden_draft_foreign_or_unknown_abstract_answers_404(): void
    {
        $hidden = $this->makeAbstract($this->conference, 'Hidden one', ['A B'], ConferenceAbstract::HIDDEN);
        $draft = $this->makeAbstract($this->conference, 'Draft one', ['A B'], ConferenceAbstract::DRAFT);
        $draftConference = $this->makeConference('draftconf', 'draft');
        $inDraftConference = $this->makeAbstract($draftConference, 'In a draft conference', ['A B']);

        foreach ([$hidden->id, $draft->id, $inDraftConference->id, 999999, 'abc', ''] as $id) {
            $this->claim(['abstract' => $id])->assertNotFound();
        }
        $this->actingAs($this->member)->post('/members/profile/abstract-claims', ['author' => '0'])->assertNotFound();
        $this->assertSame(0, ConferenceAbstractClaim::count());
    }

    public function test_a_note_over_500_characters_is_refused(): void
    {
        $this->claim(['note' => str_repeat('a', 501)])->assertSessionHasErrors(['note' => 'The note can be at most 500 characters.']);
        $this->assertSame(0, ConferenceAbstractClaim::count());
        $this->claim(['note' => str_repeat('ä', 500)])->assertSessionHasNoErrors();
        $this->assertSame(1, ConferenceAbstractClaim::count());
    }

    public function test_twenty_open_claims_block_a_new_one(): void
    {
        foreach (range(1, 20) as $n) {
            $this->makeClaim($this->member, $this->makeAbstract($this->conference, 'Waiting '.$n, ['Q R']));
        }

        $this->claim()->assertSessionHasErrors(['claim' => 'You have 20 claims waiting. Withdraw one or wait for the conference team.']);
        $this->assertSame(20, ConferenceAbstractClaim::count());

        // A decided claim does not count.
        ConferenceAbstractClaim::first()->forceFill(['status' => 'refused'])->save();
        $this->claim()->assertSessionHasNoErrors();
    }

    public function test_the_eleventh_claim_in_an_hour_is_refused(): void
    {
        foreach (range(1, 10) as $n) {
            $this->claim(['abstract' => $this->makeAbstract($this->conference, 'Hourly '.$n, ['Q R'])->id])->assertSessionHasNoErrors();
        }
        $eleventh = $this->makeAbstract($this->conference, 'Hourly 11', ['Q R']);

        $this->claim(['abstract' => $eleventh->id])->assertRedirect($this->page($eleventh).'#author-claim')
            ->assertSessionHasErrors(['claim' => 'You sent ten claims in the last hour. Please try again later.']);
        $this->assertSame(10, ConferenceAbstractClaim::count());
        // Another member is not held back.
        $this->claim(['abstract' => $eleventh->id], $this->makeMember())->assertSessionHasNoErrors();
    }

    public function test_a_member_withdraws_an_open_claim(): void
    {
        $claim = $this->makeClaim($this->member, $this->abstract);

        $this->actingAs($this->member)->delete('/members/profile/abstract-claims/'.$claim->id, ['back' => 'abstract'])
            ->assertRedirect($this->page($this->abstract).'#author-claim')->assertSessionHas('status', 'Your claim is withdrawn.');
        $this->assertModelMissing($claim);
        $this->assertSame(0, ContentLog::count());
    }

    public function test_a_member_removes_a_confirmed_link(): void
    {
        $member = $this->makeListedMember();
        $claim = $this->makeClaim($member, $this->abstract, 0, ConferenceAbstractClaim::CONFIRMED);

        $this->actingAs($member)->get($this->page($this->abstract))->assertSee('Your name Anna Berg links to your researcher page.')->assertSee('Remove the link');
        $this->actingAs($member)->delete('/members/profile/abstract-claims/'.$claim->id, ['back' => 'abstract'])->assertSessionHas('status', 'The link is removed.');
        $this->assertModelMissing($claim);
        $this->actingAs($member)->get($this->page($this->abstract))->assertDontSee('Researcher page:');
    }

    public function test_an_unlisted_member_is_told_that_nobody_sees_the_link(): void
    {
        $this->makeClaim($this->member, $this->abstract, 0, ConferenceAbstractClaim::CONFIRMED);

        $this->actingAs($this->member)->get($this->page($this->abstract))
            ->assertSee('You are not listed in the member directory, so nobody sees the link.');
    }

    public function test_a_refused_claim_shows_the_reason_and_can_be_removed_and_claimed_again(): void
    {
        $claim = $this->makeClaim($this->member, $this->abstract, 0, ConferenceAbstractClaim::REFUSED);

        $this->actingAs($this->member)->get($this->page($this->abstract))
            ->assertSee('The conference team did not confirm your claim: Not enough to go on.')->assertSee('Remove my claim');
        $this->actingAs($this->member)->get('/members/profile')->assertSee('Abstracts I claimed')->assertSee('Not enough to go on.');

        $this->actingAs($this->member)->delete('/members/profile/abstract-claims/'.$claim->id, ['back' => 'abstract'])->assertSessionHas('status', 'Your claim is withdrawn.');
        $this->claim(['author' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(1, ConferenceAbstractClaim::count());
    }

    public function test_withdraw_redirects_to_the_profile_when_the_abstract_is_hidden(): void
    {
        $claim = $this->makeClaim($this->member, $this->abstract);
        $this->abstract->status = ConferenceAbstract::HIDDEN;
        $this->abstract->save();

        $this->actingAs($this->member)->delete('/members/profile/abstract-claims/'.$claim->id, ['back' => 'abstract'])
            ->assertRedirect(route('members.profile').'#abstract-claims');
        $this->assertModelMissing($claim);
    }

    public function test_the_profile_lists_claims_and_a_hidden_abstract_shows_as_not_public(): void
    {
        $claim = $this->makeClaim($this->member, $this->abstract, 1, ConferenceAbstractClaim::OPEN);

        $this->actingAs($this->member)->get('/members/profile')->assertSee('Abstracts I claimed')->assertSee('An invented claim title')
            ->assertSee('CLAIMCONF')->assertSee('as Carl Dahl')->assertSee('The conference team has not checked it yet.')->assertSee('Withdraw my claim');

        $this->abstract->status = ConferenceAbstract::HIDDEN;
        $this->abstract->save();
        $this->actingAs($this->member)->get('/members/profile')->assertSee('An abstract that is no longer public')->assertDontSee('An invented claim title');
        $this->actingAs($this->member)->delete('/members/profile/abstract-claims/'.$claim->id)->assertRedirect(route('members.profile').'#abstract-claims');
    }

    public function test_a_member_without_claims_sees_no_claims_card(): void
    {
        $this->actingAs($this->member)->get('/members/profile')->assertOk()->assertDontSee('Abstracts I claimed');
    }

    public function test_a_note_with_script_shows_as_text(): void
    {
        $this->makeClaim($this->member, $this->abstract, 0, ConferenceAbstractClaim::OPEN, '<script>alert(1)</script>');
        $this->claim(['author' => '1', 'note' => '<script>alert(2)</script>'], $this->makeMember())->assertSessionHasNoErrors();

        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();
        $this->actingAs($team)->get('/admin/conference/claimconf/claims')->assertOk()
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false);

        // The failed form keeps a typed note as text too.
        $this->actingAs($this->member)->followingRedirects()->post('/members/profile/abstract-claims', ['abstract' => $this->abstract->id, 'author' => '1', 'note' => '<script>alert(3)</script>'])
            ->assertSee('You have already claimed this abstract.')->assertDontSee('<script>alert(3)</script>', false);
    }
}
