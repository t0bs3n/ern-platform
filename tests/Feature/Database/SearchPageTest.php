<?php

namespace Tests\Feature\Database;

use App\Http\Controllers\DatabaseController;
use App\Models\Publication;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Tests\TestCase;

/**
 * R2-03: the search page. DatabaseMigrations, because on MySQL the full-text index sees only
 * committed rows.
 */
class SearchPageTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-30 12:00');
        Publication::factory()->create(['title' => 'Esports psychology and stress', 'authors' => 'Scholz, T. M., & Brandt, L.', 'year' => 2022, 'type' => 'article', 'topic' => 'Psychology', 'open_access' => true, 'summary' => 'Stress among players.', 'doi' => '10.9999/stress', 'added_at' => '2026-11-20']);
        Publication::factory()->create(['title' => 'Managing esports teams', 'authors' => 'Brandt, L.', 'year' => 2019, 'type' => 'book', 'topic' => 'Business and management', 'open_access' => false, 'added_at' => '2025-01-10']);
        Publication::factory()->hidden()->create(['title' => 'A hidden esports study', 'authors' => 'Hidden, H.']);
    }

    public function test_the_page_lists_every_public_entry_with_the_mockup_wording(): void
    {
        $response = $this->get('/database')->assertOk()
            ->assertSee('Esports Research Database')
            ->assertSee('All 2 entries')
            ->assertSee('placeholder="Title, author, journal or topic"', false)->assertSee('Coverage')->assertSee('mostly in English')
            ->assertSee('Everything')->assertSee('Journal articles')->assertSee('Books and chapters')->assertSee('Reports and papers')
            ->assertSee('More filters')
            ->assertSee('What is in the database, and how current it is')
            ->assertSee('Esports psychology and stress')
            ->assertSee('Managing esports teams')
            ->assertDontSee('A hidden esports study')
            ->assertDontSee('ERNC abstract');

        $this->assertSame(1, substr_count((string) $response->getContent(), '<h1'));
        $response->assertSee('<li class="current-menu-item"><a href="'.url('/database').'" aria-current="page">Database</a>', false);
    }

    public function test_each_filter_narrows_the_results(): void
    {
        $this->get('/database?q=stress')->assertSee('1 of 2 entries')->assertSee('Esports psychology and stress')->assertDontSee('Managing esports teams');
        $this->get('/database?type=book')->assertSee('1 of 2 entries')->assertSee('Managing esports teams')->assertDontSee('Esports psychology and stress');
        $this->get('/database?topic=Psychology')->assertSee('Esports psychology and stress')->assertDontSee('Managing esports teams');
        $this->get('/database?oa=1')->assertSee('Esports psychology and stress')->assertDontSee('Managing esports teams');
        $this->get('/database?years=y10')->assertSee('Managing esports teams')->assertDontSee('Esports psychology and stress');
        $this->get('/database?author=Scholz')->assertSee('1 of 2 entries by Scholz')->assertDontSee('Managing esports teams');
        $this->get('/database?q=cricket')->assertSee('Nothing found. Try another word or remove a filter.')->assertSee('Clear search and filters');
        $this->get('/database?q=hidden')->assertDontSee('A hidden esports study');

        Publication::factory()->create(['title' => 'Bericht über Esport', 'type' => 'report', 'language' => 'de']);
        $this->get('/database?lang=de')->assertSee('1 of 3 entries')->assertSee('Bericht über Esport')->assertDontSee('Managing esports teams')->assertSee('German (1)');
        $this->get('/database?type=other')->assertSee('Bericht über Esport')->assertDontSee('Esports psychology and stress');
    }

    public function test_the_results_can_be_sorted_oldest_first(): void
    {
        $this->get('/database')->assertSeeInOrder(['Esports psychology and stress', 'Managing esports teams']);
        $this->get('/database?sort=old')->assertSeeInOrder(['Managing esports teams', 'Esports psychology and stress']);
        $this->get('/database?q=esports')->assertSee('Best match');
        $this->get('/database')->assertSee('Newest first');
    }

    public function test_an_entry_opens_in_place_with_its_citation_and_links(): void
    {
        $this->get('/database?q=stress')
            ->assertSee('<details class="x-pub">', false)
            ->assertSee('Stress among players.')
            ->assertSee('Scholz, T. M., &amp; Brandt, L. (2022). Esports psychology and stress.', false)
            ->assertSee('@article{scholz2022,', false)
            ->assertSee('href="https://doi.org/10.9999/stress" rel="noopener noreferrer"', false)
            ->assertSee('Open the page of this publication')
            ->assertSee('href="'.e(route('database.index', ['author' => 'Brandt'])).'"', false)
            ->assertSee('data-copy=', false)
            ->assertSee('and <mark>stress</mark>', false);
    }

    public function test_new_entries_are_marked_for_members_only(): void
    {
        $this->get('/database')->assertDontSee('added 20 November 2026')->assertDontSee('New since')->assertDontSee('>New<', false);
        $this->get('/database?new=1')->assertSee('All 2 entries')->assertSee('Managing esports teams');

        $unapproved = User::factory()->unapproved()->create();
        $this->actingAs($unapproved)->get('/database')->assertDontSee('New since')->assertDontSee('added 20 November 2026');
        $this->actingAs($unapproved)->get('/database?new=1')->assertSee('All 2 entries');
        auth()->logout();

        $member = User::factory()->create();
        $this->actingAs($member)->get('/database')->assertSee('added 20 November 2026')->assertSee('New since 1 October')->assertSee('>New<', false);
        $this->actingAs($member)->get('/database?new=1')->assertSee('1 of 2 entries')->assertDontSee('Managing esports teams');
    }

    public function test_show_more_loads_30_more(): void
    {
        Publication::factory()->count(60)->create();

        $this->get('/database')->assertSee('Show 30 more')->assertSee('more=1', false);
        $this->assertSame(20, substr_count((string) $this->get('/database')->getContent(), 'class="x-pub"'));
        $this->assertSame(50, substr_count((string) $this->get('/database?more=1')->getContent(), 'class="x-pub"'));
        $this->assertSame(62, substr_count((string) $this->get('/database?more=2')->getContent(), 'class="x-pub"'));
        $this->get('/database?more=2')->assertDontSee('more=3', false)->assertDontSee('Show ');
        $this->get('/database?more=999')->assertOk();
    }

    public function test_paging_stops_at_320_rows(): void
    {
        $this->assertSame([0, 20], DatabaseController::page(null));
        $this->assertSame([1, 50], DatabaseController::page('1'));
        $this->assertSame([10, 320], DatabaseController::page('10'));
        $this->assertSame([10, 320], DatabaseController::page('999'));
        $this->assertSame([0, 20], DatabaseController::page('-3'));
        $this->assertSame([0, 20], DatabaseController::page(['x']));
    }

    public function test_copy_buttons_appear_only_with_scripts(): void
    {
        $this->get('/database?q=stress')
            ->assertSee('data-blocked="Copying is blocked here. Select the citation and copy it." hidden>Copy citation</button>', false)
            ->assertSee('hidden>Copy BibTeX</button>', false);
    }

    public function test_titles_and_search_words_are_escaped(): void
    {
        Publication::factory()->create(['title' => '<script>alert(1)</script> study of esports', 'authors' => '<b>Bold</b>, A.']);

        $this->get('/database?q=script')
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;<mark>script</mark>&gt;alert(1)', false)
            ->assertDontSee('<b>Bold</b>', false);
        $this->get('/database?q=%3Cscript%3E&author=%3Cb%3E')->assertOk()->assertDontSee('<script>', false)->assertDontSee('value="<b>"', false);
    }

    public function test_unknown_filters_never_break_the_page(): void
    {
        $this->get('/database?type=video&topic=Cooking&years=x&lang=zz&sort=cited&more=-3')->assertOk()->assertSee('All 2 entries');
        $this->get('/database?q[]=x&author[]=y')->assertOk();
    }

    /** Second review of 4 December 2026: other scripts were cut away, so such a search found everything. */
    public function test_a_search_in_another_script_finds_what_it_asks_for_not_everything(): void
    {
        // Small letters: SQLite (tests only) compares capitals of Latin letters only; MySQL compares all.
        Publication::factory()->create(['title' => 'киберспорт и общество', 'slug' => 'cyr-2025']);
        Publication::factory()->create(['title' => 'Esports and society', 'slug' => 'lat-2025']);
        Publication::factory()->create(['title' => 'Weiss on esports law', 'slug' => 'weiss-2024']);

        $this->get('/database?q=Киберспорт')->assertOk()->assertSee('общество')->assertDontSee('Esports and society');
        $this->get('/database?q=Weiß')->assertOk()->assertSee('Weiss on esports law')->assertDontSee('Esports and society');
    }
}
