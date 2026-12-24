<?php

namespace Tests\Feature\Atlas;

use App\Atlas\BuildStatus;
use App\Atlas\Countries;
use App\Atlas\D3;
use App\Atlas\Topics;
use App\Http\Middleware\SecurityHeaders;
use App\Models\ConferenceAbstract;
use App\Models\Publication;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesAtlas;
use Tests\TestCase;

/** R9-18: the page of the atlas. What the script draws was tried in a browser, see docs/briefs/R9-18.md. */
class AtlasPageTest extends TestCase
{
    use MakesAtlas;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_guests_and_members_see_the_page_and_the_menu_marks_it(): void
    {
        foreach ([null, User::factory()->create()] as $user) {
            $html = ($user ? $this->actingAs($user) : $this)->get('/atlas')->assertOk()->getContent();
            $this->assertSame(1, substr_count($html, '<h1'));
            $this->assertSame(2, preg_match_all('#<li class="current-menu-item"><a href="[^"]*/atlas" aria-current="page">Atlas</a>#', $html));
        }
        preg_match('#<div class="main-navigation">.*?</div>#s', $html, $menu);
        $this->assertSame(9, substr_count($menu[0], '<li'));
        $this->assertStringContainsString('/atlas">Atlas</a>', $this->get('/news')->getContent());
    }

    public function test_the_topics_and_their_numbers_are_in_the_page_without_scripts(): void
    {
        [$first, $second] = Topics::keys();
        foreach ([['review' => Publication::REVIEWED], ['review' => Publication::OPEN], ['review' => Publication::UNCLEAR, 'status' => Publication::HIDDEN]] as $guarded) {
            $this->publication(guarded: $guarded)->setTopics([$first]);
        }
        $html = $this->get('/atlas')->assertOk()->getContent();

        foreach (Topics::keys() as $key) {
            $this->assertStringContainsString(e(Topics::label($key)), $html);
        }
        $item = fn (string $key): string => strstr(strstr($html, '<ul class="x-atlas-topics">'), e(Topics::label($key))) ?: '';
        // The hidden work does not count.
        $this->assertMatchesRegularExpression('#^[^<]*</a></h3>\s*<p[^>]*>2 works</p>#', $item($first));
        $this->assertMatchesRegularExpression('#^[^<]*</a></h3>\s*<p[^>]*>0 works</p>#', $item($second));
        // Every topic has its plain page (R9-22), also one without works.
        $this->assertStringContainsString('href="'.route('atlas.topic', $first).'"', $html);
        $this->assertStringContainsString('href="'.route('atlas.topic', $second).'"', $html);
        $this->assertStringContainsString('href="'.route('atlas.gaps').'"', $html);
        $this->assertStringContainsString('1 of 2 works are reviewed so far.', $html);
    }

    public function test_abstracts_count_and_the_page_says_so(): void
    {
        $this->publication(guarded: ['review' => Publication::REVIEWED]);
        $this->get('/atlas')->assertDontSee('from ERN conferences, which')->assertDontSee('reviewed so far');

        ConferenceAbstract::factory()->create(['status' => ConferenceAbstract::PUBLISHED]);
        $abstracts = ConferenceAbstract::public()->count();
        $this->assertSame(1, $abstracts);
        $this->get('/atlas')->assertSee('2 works from the ERN literature database.')->assertSee('includes 1 abstract from ERN conferences, which the Database does not count.')
            // An abstract was accepted by the conference: it counts as reviewed.
            ->assertDontSee('reviewed so far');

        ConferenceAbstract::factory()->create(['status' => ConferenceAbstract::DRAFT]);
        $this->get('/atlas')->assertSee('2 works from the ERN literature database.')->assertSee('includes 1 abstract from');
    }

    public function test_the_shares_count_public_works_only(): void
    {
        $code = Countries::codes()[0];
        $this->publication(['method' => 'survey'])->setTopics([Topics::keys()[0], Topics::keys()[1]]);
        $this->publication(['method' => 'survey'])->setCountries([$code]);
        $this->publication();
        $this->publication();
        $hidden = $this->publication(['method' => 'survey'], ['status' => Publication::HIDDEN]);
        $hidden->setTopics([Topics::keys()[0]]);
        $hidden->setCountries([$code]);

        $this->get('/atlas')->assertSee('25% of the works have a topic, 50% a recognized method, 25% a known country.');
    }

    public function test_an_empty_atlas_shows_its_page(): void
    {
        $this->get('/atlas')->assertOk()->assertSee('0% of the works have a topic')->assertDontSee('reviewed so far');
    }

    public function test_before_the_first_build_the_page_says_so_and_loads_no_script(): void
    {
        $this->get('/atlas')->assertOk()->assertSee('The drawings are being made. Try again in a few minutes.')
            ->assertSee('<ul class="x-atlas-topics">', false)->assertDontSee('id="atlas"', false)
            ->assertDontSee('js/atlas.js')->assertDontSee(D3::scriptUrl());
    }

    public function test_the_page_names_the_open_build_and_loads_the_scripts_only_here(): void
    {
        $person = $this->person('Alex Example');
        $build = $this->built();
        $response = $this->get('/atlas')->assertOk()->assertDontSee('The drawings are being made')->assertDontSee($person->name);
        $html = $response->getContent();
        foreach (['meta', 'works', 'links'] as $file) {
            $this->assertStringContainsString('data-'.$file.'="/atlas/data/'.$build.'/'.$file.'.json"', $html);
            $this->get('/atlas/data/'.$build.'/'.$file.'.json')->assertOk();
        }
        $this->assertMatchesRegularExpression('/data-size="[1-9][0-9]*"/', $html);
        $this->assertMatchesRegularExpression('#<script src="'.preg_quote(D3::scriptUrl(), '#').'" defer></script>\s*<script src="[^"]*/js/atlas\.js\?v=\d+" defer>#', $html);
        $response->assertHeader('Content-Security-Policy', SecurityHeaders::CSP);
        foreach (['/', '/database', '/news'] as $other) {
            $this->get($other)->assertDontSee('js/atlas.js')->assertDontSee('/vendor/d3/');
        }

        // After an objection the files are gone, and the page does not name them.
        BuildStatus::close();
        $this->get('/atlas')->assertOk()->assertDontSee($build)->assertSee('The drawings are being made');
    }

    public function test_the_page_holds_the_controls_that_work_by_keyboard(): void
    {
        $this->publication();
        $this->built();
        $page = $this->get('/atlas')->assertOk();
        foreach (['topics', 'people', 'world', 'gaps'] as $question) {
            $page->assertSee('data-view="'.$question.'"', false);
        }
        foreach (['tabs', 'chips', 'crumb', 'hint', 'stage', 'svg', 'gaps', 'zoom', 'in', 'out', 'all', 'key', 'panel', 'tip', 'load', 'list', 'gone', 'time', 'years', 'play', 'from', 'to', 'allyears', 'q', 'found', 'guide', 'tour'] as $id) {
            $page->assertSee('id="atlas-'.$id.'"', false);
        }
        // The years can be typed, not only drawn with the mouse.
        $page->assertSee('<label for="atlas-from">From year</label>', false)->assertSee('<label for="atlas-to">To year</label>', false)
            ->assertSee('Play the years')->assertSee('id="atlas-said" role="status"', false);
        $page->assertSee('role="combobox"', false)->assertSee('aria-controls="atlas-found"', false)->assertSee('<a class="btn btn-outline" href="#about-the-data">About the data</a>', false);
        foreach (['Zoom in', 'Zoom out', 'Show everything'] as $name) {
            $page->assertSee('aria-label="'.$name.'"', false);
        }
    }

    public function test_the_script_writes_text_only_as_text_and_loads_from_here(): void
    {
        $script = (string) file_get_contents(public_path('js/atlas.js'));
        foreach (['innerHTML', 'outerHTML', 'insertAdjacentHTML', '.html(', 'eval(', 'document.write'] as $way) {
            $this->assertStringNotContainsString($way, $script);
        }
        // The one other address is a link that a visitor clicks: the source of a work.
        $this->assertSame(1, substr_count($script, "'https://doi.org/'"));
        $this->assertDoesNotMatchRegularExpression('#https?://#', str_replace("'https://doi.org/'", '', $script));
    }

    public function test_the_page_needs_the_same_number_of_queries_for_many_works(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get('/atlas')->assertOk();

            return count(DB::getQueryLog());
        };
        $few = $count();
        foreach (range(1, 5) as $n) {
            $this->publication()->setTopics([Topics::keys()[$n]]);
        }
        $this->assertSame($few, $count());
        $this->assertLessThanOrEqual(12, $few);
    }
}
