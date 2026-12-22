<?php

namespace Tests\Feature\Conference;

use App\Enums\Role;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceAbstractClaim;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MakesClaims;
use Tests\TestCase;

/** R4-35: where a confirmed claim shows: the link on the abstract page and "Abstracts and talks" on the researcher page. */
class AbstractClaimLinkTest extends TestCase
{
    use MakesClaims;
    use RefreshDatabase;

    private ConferenceAbstract $abstract;

    protected function setUp(): void
    {
        parent::setUp();
        $this->conference = $this->makeConference();
        $this->abstract = $this->makeAbstract($this->conference, 'Linked title', ['Anna Berg', 'Carl Dahl']);
    }

    private function page(): string
    {
        return '/conferences/claimconf/abstracts/'.$this->abstract->id;
    }

    public function test_the_link_shows_to_members_only_when_the_claimant_is_listed(): void
    {
        $author = $this->makeListedMember();
        $this->makeClaim($author, $this->abstract, 1, ConferenceAbstractClaim::CONFIRMED);
        $viewer = $this->makeMember();
        $link = 'href="'.route('members.show', $author->slug).'"';

        $this->actingAs($viewer)->get($this->page())->assertOk()->assertSee('Researcher page:')->assertSee($link, false)->assertSee('Carl Dahl');
        // The "More by" links stay as they are.
        $this->actingAs($viewer)->get($this->page())->assertSee('More by')->assertSee('/database?author=Dahl', false);
        // A guest sees names only.
        auth()->logout();
        $this->get($this->page())->assertOk()->assertDontSee('Researcher page:')->assertDontSee($link, false)->assertSee('Carl Dahl');
    }

    public function test_the_page_with_a_link_also_has_its_previous_and_next_abstract(): void
    {
        // R4-28: the links to the researcher pages must not break the links to the neighbors.
        $next = $this->makeAbstract($this->conference, 'The next title');
        $last = $this->makeAbstract($this->conference, 'The last title');
        $this->makeClaim($this->makeListedMember(), $next, 0, ConferenceAbstractClaim::CONFIRMED);

        $this->actingAs($this->makeMember())->get('/conferences/claimconf/abstracts/'.$next->id)->assertOk()->assertSee('Researcher page:')
            ->assertSee('/conferences/claimconf/abstracts/'.$this->abstract->id.'" class="btn btn-outline x-btn-sm" rel="prev"', false)
            ->assertSee('/conferences/claimconf/abstracts/'.$last->id.'" class="btn btn-outline x-btn-sm" rel="next"', false);
    }

    public function test_an_unlisted_claimant_shows_as_plain_text(): void
    {
        $author = $this->makeMember(['listed_in_directory' => false]);
        $this->makeClaim($author, $this->abstract, 0, ConferenceAbstractClaim::CONFIRMED);

        $this->actingAs($this->makeMember())->get($this->page())->assertOk()->assertDontSee('Researcher page:')->assertDontSee('/members/'.$author->slug)->assertSee('Anna Berg');

        // Listing the profile brings the link back at once.
        $author->forceFill(['listed_in_directory' => true])->save();
        $this->actingAs($this->makeMember())->get($this->page())->assertSee('Researcher page:')->assertSee('/members/'.$author->slug);
    }

    public function test_no_link_after_the_author_list_is_reordered(): void
    {
        $author = $this->makeListedMember();
        $this->makeClaim($author, $this->abstract, 0, ConferenceAbstractClaim::CONFIRMED);
        $this->abstract->authors = ['Carl Dahl', 'Anna Berg'];
        $this->abstract->save();

        $this->actingAs($this->makeMember())->get($this->page())->assertOk()->assertDontSee('Researcher page:')->assertDontSee('/members/'.$author->slug);
        $this->actingAs($this->makeMember())->get('/members/'.$author->slug)->assertOk()->assertDontSee('Abstracts and talks');

        // Put back, the link is back: it is worked out on every read.
        $this->abstract->authors = ['Anna Berg', 'Carl Dahl'];
        $this->abstract->save();
        $this->actingAs($this->makeMember())->get($this->page())->assertSee('Researcher page:');
    }

    public function test_an_open_or_refused_claim_gives_no_link(): void
    {
        $open = $this->makeListedMember();
        $refused = $this->makeListedMember('Rue', 'Fennimore');
        $this->makeClaim($open, $this->abstract, 0, ConferenceAbstractClaim::OPEN);
        $this->makeClaim($refused, $this->abstract, 1, ConferenceAbstractClaim::REFUSED);

        $this->actingAs($this->makeMember())->get($this->page())->assertDontSee('Researcher page:')->assertDontSee('/members/'.$open->slug)->assertDontSee('/members/'.$refused->slug);
        $this->actingAs($this->makeMember())->get('/members/'.$open->slug)->assertDontSee('Abstracts and talks');
        $this->actingAs($this->makeMember())->get('/members/'.$refused->slug)->assertDontSee('Abstracts and talks');
    }

    public function test_the_researcher_page_lists_confirmed_public_abstracts_only(): void
    {
        $author = $this->makeListedMember();
        $this->makeClaim($author, $this->abstract, 0, ConferenceAbstractClaim::CONFIRMED);
        $this->makeClaim($author, $this->makeAbstract($this->conference, 'Waiting title', ['Q R']), 0, ConferenceAbstractClaim::OPEN);
        $this->makeClaim($author, $this->makeAbstract($this->conference, 'Draft title', ['Q R'], ConferenceAbstract::DRAFT), 0, ConferenceAbstractClaim::CONFIRMED);
        $older = $this->makeConference('oldconf');
        $older->forceFill(['start_date' => '2025-11-03', 'end_date' => '2025-11-05'])->save();
        $this->makeClaim($author, $this->makeAbstract($older, 'Older title', ['Q R'], ConferenceAbstract::PUBLISHED, ['format' => 'poster']), 0, ConferenceAbstractClaim::CONFIRMED);

        $response = $this->actingAs($this->makeMember())->get('/members/'.$author->slug)->assertOk()
            ->assertSee('Abstracts and talks')->assertSee('Linked title')->assertSee('CLAIMCONF · Presentation')
            ->assertSee('Older title')->assertSee('OLDCONF · Poster')
            ->assertDontSee('Waiting title')->assertDontSee('Draft title')
            ->assertSee('href="'.route('conferences.abstract', ['claimconf', $this->abstract->id]).'"', false);
        $response->assertSeeInOrder(['Linked title', 'Older title']);
    }

    public function test_the_researcher_page_has_no_section_without_claims_and_stays_closed_to_guests(): void
    {
        $author = $this->makeListedMember();
        $this->actingAs($this->makeMember())->get('/members/'.$author->slug)->assertOk()->assertDontSee('Abstracts and talks');
        auth()->logout();
        $this->makeClaim($author, $this->abstract, 0, ConferenceAbstractClaim::CONFIRMED);
        $this->get('/members/'.$author->slug)->assertRedirect('/members/sign-in');
    }

    public function test_the_researcher_page_of_an_unlisted_member_stays_closed(): void
    {
        $author = $this->makeMember(['listed_in_directory' => false]);
        $this->makeClaim($author, $this->abstract, 0, ConferenceAbstractClaim::CONFIRMED);

        $this->actingAs($this->makeMember())->get('/members/'.$author->slug)->assertNotFound();
    }

    public function test_a_hidden_abstract_leaves_the_researcher_page_and_comes_back_when_published(): void
    {
        $author = $this->makeListedMember();
        $this->makeClaim($author, $this->abstract, 0, ConferenceAbstractClaim::CONFIRMED);
        $viewer = $this->makeMember();

        $this->abstract->status = ConferenceAbstract::HIDDEN;
        $this->abstract->save();
        $this->actingAs($viewer)->get('/members/'.$author->slug)->assertDontSee('Linked title')->assertDontSee('Abstracts and talks');
        $this->assertSame(1, ConferenceAbstractClaim::count());

        $this->abstract->status = ConferenceAbstract::PUBLISHED;
        $this->abstract->save();
        $this->actingAs($viewer)->get('/members/'.$author->slug)->assertSee('Abstracts and talks')->assertSee('Linked title');
    }

    public function test_deleting_an_abstract_deletes_its_claims(): void
    {
        $claim = $this->makeClaim($this->makeListedMember(), $this->abstract, 0, ConferenceAbstractClaim::CONFIRMED);

        $this->abstract->delete();

        $this->assertModelMissing($claim);
    }

    public function test_the_delete_page_of_an_abstract_names_the_claims(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create();
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
            ->get('/admin/conference/claimconf/abstracts/'.$this->abstract->id.'/delete')->assertOk()->assertSee('Author claims and their links go with it.');
    }

    public function test_the_confirmation_of_a_conference_in_draft_shows_no_link(): void
    {
        $author = $this->makeListedMember();
        $draft = $this->makeConference('draftconf', 'draft');
        $abstract = $this->makeAbstract($draft, 'In a draft', ['Anna Berg']);
        $this->makeClaim($author, $abstract, 0, ConferenceAbstractClaim::CONFIRMED);

        $this->actingAs($this->makeMember())->get('/conferences/draftconf/abstracts/'.$abstract->id)->assertNotFound();
        $this->actingAs($this->makeMember())->get('/members/'.$author->slug)->assertDontSee('In a draft');
    }
}
