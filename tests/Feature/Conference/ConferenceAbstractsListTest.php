<?php

namespace Tests\Feature\Conference;

use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Teaching\WithheldTalks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** R4-05: the list "Abstracts and talks" of a past conference, with search and filters. Invented data only. */
class ConferenceAbstractsListTest extends TestCase
{
    use RefreshDatabase;

    private Conference $conference;

    protected function setUp(): void
    {
        parent::setUp();
        $this->conference = Conference::factory()->create(['slug' => 'exconf-list', 'name' => 'EXCONFLIST', 'hero_note' => 'An invented line under the title']);
    }

    /** @param array<string, mixed> $attributes */
    private function abstract(string $title, array $attributes = [], string $state = 'published'): ConferenceAbstract
    {
        $factory = ConferenceAbstract::factory()->{$state}();
        $abstract = $factory->make(['title' => $title] + $attributes);
        $abstract->conference_id = $this->conference->id;
        $abstract->status = $attributes['status'] ?? ConferenceAbstract::PUBLISHED;
        $abstract->save();

        return $abstract;
    }

    private function video(string $title, array $attributes = []): ConferenceAbstract
    {
        $abstract = $this->abstract($title, $attributes);
        $abstract->forceFill(['recording_provider' => 'youtube', 'recording_id' => 'abcdefghijk', 'recording_agreed' => true])->save();

        return $abstract;
    }

    private function url(string $query = ''): string
    {
        return '/conferences/exconf-list/abstracts'.$query;
    }

    public function test_the_list_shows_only_public_abstracts_in_book_order(): void
    {
        $this->abstract('Invented second entry', ['position' => 2]);
        $this->abstract('Invented first entry', ['position' => 1]);
        $this->abstract('Invented draft entry', ['status' => ConferenceAbstract::DRAFT], 'published');
        $this->abstract('Invented hidden entry', ['status' => ConferenceAbstract::HIDDEN]);
        $other = Conference::factory()->create();
        ConferenceAbstract::factory()->published()->create(['conference_id' => $other->id, 'title' => 'Invented entry elsewhere']);

        $html = $this->get($this->url())->assertOk()
            ->assertSee('All 2 entries of the printed book. Open an entry to read the abstract, watch the talk and follow its references.')
            ->assertSee('Search titles, authors, keywords and the full text', false)
            ->assertSee('All 2 entries')
            ->assertDontSee('Invented draft entry')
            ->assertDontSee('Invented hidden entry')
            ->assertDontSee('Invented entry elsewhere')
            ->assertSee('An invented line under the title')
            ->getContent();
        $this->assertLessThan(strpos($html, 'Invented second entry'), strpos($html, 'Invented first entry'));
        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertStringNotContainsString('<iframe', $html);
        $this->assertDoesNotMatchRegularExpression('/<script[^>]+src="https?:\/\/(?!localhost)/', $html);
        $this->assertStringContainsString('<button class="btn btn-outline x-btn-sm" type="submit">Show</button>', $html);
        $this->assertStringContainsString('>Show</button>', $html);
    }

    public function test_a_hidden_abstract_is_absent_the_moment_it_is_hidden(): void
    {
        $abstract = $this->abstract('Invented entry to hide');
        $this->abstract('Invented entry to keep');
        $this->get($this->url())->assertSee('Invented entry to hide');

        $abstract->status = ConferenceAbstract::HIDDEN;
        $abstract->save();

        $this->get($this->url())->assertOk()->assertDontSee('Invented entry to hide')->assertSee('All 1 entries');
        $this->get($this->url('?q=hide'))->assertDontSee('Invented entry to hide');
        $this->get($this->url('?keyword=invented'))->assertDontSee('Invented entry to hide');
    }

    public function test_a_draft_conference_and_one_without_published_abstracts_answer_404(): void
    {
        $draft = Conference::factory()->draft()->create(['slug' => 'exconf-draft']);
        ConferenceAbstract::factory()->published()->create(['conference_id' => $draft->id]);
        $this->get('/conferences/exconf-draft/abstracts')->assertNotFound();

        $this->abstract('Invented draft only', ['status' => ConferenceAbstract::DRAFT]);
        $this->get($this->url())->assertNotFound();
        $this->get('/conferences/exconf-list')->assertOk()->assertSee('Conference Overview');
        $this->get('/conferences/nonexistent/abstracts')->assertNotFound();
    }

    public function test_an_upcoming_conference_has_no_abstracts_tab(): void
    {
        $upcoming = Conference::factory()->upcoming()->create(['slug' => 'exconf-next']);
        ConferenceAbstract::factory()->published()->create(['conference_id' => $upcoming->id]);
        $this->get('/conferences/exconf-next/abstracts')->assertNotFound();
    }

    public function test_the_conference_page_opens_on_the_abstracts_and_has_tabs(): void
    {
        $this->abstract('Invented entry one');
        $this->get('/conferences/exconf-list')->assertOk()
            ->assertSee('Abstracts and talks (1)')
            ->assertSee('All 1 entries of the printed book')
            ->assertSee(route('conferences.show', [$this->conference, 'summary']), false);
        $this->get('/conferences/exconf-list/summary')->assertOk()->assertSee('Conference Overview')->assertSee('Search the abstracts');
    }

    public function test_search_finds_titles_authors_keywords_and_the_full_text(): void
    {
        $this->abstract('Invented study of zebra teams', ['authors' => ['Ada Quill'], 'byline' => 'Ada Quill, Example University (example)']);
        $this->abstract('Invented plain title', ['keywords' => ['marmot']]);
        $this->abstract('Invented other title', ['sections' => [['heading' => 'Methods', 'text' => 'We counted the quokka sightings.']]]);

        $this->get($this->url('?q=zebra'))->assertSee('1 of 3 entries')->assertSee('<mark>zebra</mark>', false)->assertDontSee('Invented plain title');
        $this->get($this->url('?q=quill'))->assertSee('Invented study of zebra teams');
        $this->get($this->url('?q=MARMOT'))->assertSee('Invented plain title')->assertDontSee('zebra teams');
        $this->get($this->url('?q=quokka'))->assertSee('Invented other title')->assertDontSee('zebra teams');
        $this->get($this->url('?q=zebra+quokka'))->assertSee('Nothing found. Try another word.');
        $this->get($this->url('?q=nothingmatches'))->assertSee('0 of 3 entries')->assertSee('Clear all filters')->assertSee('Nothing found. Try another word.');
    }

    public function test_search_folds_accents_and_case(): void
    {
        $this->abstract('Invented étude of Zürich teams');
        $this->get($this->url('?q=ETUDE+zurich'))->assertSee('1 of 1 entries')->assertSee('Invented étude of Zürich teams');
    }

    public function test_results_are_ordered_by_score_then_by_the_book(): void
    {
        $this->abstract('Invented rest only', ['position' => 1, 'sections' => [['heading' => 'A', 'text' => 'The lynx is here.']]]);
        $this->abstract('Invented keyword hit', ['position' => 2, 'keywords' => ['lynx']]);
        $this->abstract('Invented lynx in the title', ['position' => 3]);

        $html = $this->get($this->url('?q=lynx'))->assertOk()->getContent();
        $title = strpos($html, 'in the title');
        $keyword = strpos($html, 'Invented keyword hit');
        $rest = strpos($html, 'Invented rest only');
        $this->assertLessThan($keyword, $title);
        $this->assertLessThan($rest, $keyword);
    }

    public function test_keyword_filter_is_exact(): void
    {
        $this->abstract('Invented fan entry', ['keywords' => ['fandom', 'identity']]);
        $this->abstract('Invented fans entry', ['keywords' => ['fandoms']]);

        $this->get($this->url('?keyword=Fandom'))->assertSee('1 of 2 entries with the keyword “Fandom”')->assertSee('Invented fan entry')->assertDontSee('Invented fans entry');
        $this->get($this->url('?keyword=fandom'))->assertSee('Clear all filters');
    }

    public function test_video_and_pre_recorded_filters_and_their_combination(): void
    {
        $this->video('Invented talk with video');
        $this->video('Invented online with video', ['format' => 'online']);
        $this->abstract('Invented online no video', ['format' => 'online']);
        $this->abstract('Invented talk no video');

        $this->get($this->url())->assertSee('With video (2)')->assertSee('Pre-recorded (2)');
        $this->get($this->url('?video=1'))->assertSee('2 of 4 entries')->assertSee('Invented talk with video')->assertSee('Invented online with video')->assertDontSee('Invented talk no video');
        $this->get($this->url('?day=online'))->assertSee('2 of 4 entries')->assertSee('Invented online no video')->assertDontSee('Invented talk no video');
        $this->get($this->url('?day=online&video=1'))->assertSee('1 of 4 entries')->assertSee('Invented online with video')->assertDontSee('Invented online no video');
        $this->get($this->url('?day=online&video=1&q=online&keyword=invented'))->assertSee('1 of 4 entries');
    }

    public function test_unknown_filter_values_are_ignored(): void
    {
        $this->abstract('Invented entry a');
        $this->abstract('Invented entry b');

        $this->get($this->url('?day=Tue&video=yes&q[]=x&keyword[]=y&unknown=1'))->assertOk()->assertSee('All 2 entries')->assertDontSee('Clear all filters');
        $this->get($this->url('?day='.str_repeat('x', 5000).'&q='.str_repeat('a', 5000)))->assertOk();
    }

    public function test_the_tags_panel_video_and_in_preparation(): void
    {
        $this->abstract('Invented panel entry', ['format' => 'panel']);
        $this->video('Invented video entry');
        $soon = $this->abstract('Invented soon entry');
        $soon->forceFill(['recording_soon' => true, 'recording_agreed' => true])->save();
        $this->abstract('Invented soon without agreement')->forceFill(['recording_soon' => true])->save();

        $html = $this->get($this->url())->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'x-tag x-grey">Panel</span>'));
        $this->assertSame(1, substr_count($html, 'Video in preparation'));
        $this->assertSame(1, preg_match_all('/<span class="x-tag"><svg[^>]*>.*?<\/svg>\s*Video<\/span>/s', $html));
    }

    public function test_in_preparation_needs_the_agreement_and_never_shows_for_a_withheld_title(): void
    {
        $this->abstract('Invented soon without agreement')->forceFill(['recording_soon' => true])->save();
        $this->get($this->url())->assertOk()->assertSee('Invented soon without agreement')->assertDontSee('Video in preparation');

        $withheld = $this->abstract('Equality Work in Esports');
        DB::table('conference_abstracts')->where('id', $withheld->id)->update(['recording_soon' => true, 'recording_agreed' => true]);
        $this->get($this->url())->assertDontSee('Video in preparation');
    }

    public function test_a_withheld_talk_written_with_a_raw_query_shows_no_video_tag_and_is_not_counted(): void
    {
        $withheld = $this->abstract(WithheldTalks::TITLES[0] ?? 'Being an Esports Fan Across Borders');
        DB::table('conference_abstracts')->where('id', $withheld->id)->update([
            'recording_provider' => 'youtube', 'recording_id' => 'abcdefghijk', 'recording_agreed' => true, 'recording_soon' => true,
        ]);
        $this->video('Invented entry with a real video');

        $html = $this->get($this->url())->assertOk()->assertSee('With video (1)')->assertSee('Being an Esports Fan Across Borders')->getContent();
        $this->assertStringNotContainsString('Video in preparation', $html);
        $this->assertSame(1, preg_match_all('/Video<\/span>/', $html));
        $this->get($this->url('?video=1'))->assertSee('1 of 2 entries')->assertDontSee('Being an Esports Fan Across Borders');
    }

    public function test_the_overview_has_no_video_link_when_only_a_withheld_row_has_a_recording(): void
    {
        $withheld = $this->abstract('Equality Work in Esports');
        DB::table('conference_abstracts')->where('id', $withheld->id)->update(['recording_provider' => 'youtube', 'recording_id' => 'abcdefghijk', 'recording_agreed' => true]);
        $this->get('/conferences')->assertOk()->assertDontSee('?video=1', false);
    }

    public function test_text_from_people_is_escaped(): void
    {
        $this->abstract('<script>alert(1)</script> invented', ['byline' => '<b>Invented</b> Author (example)']);
        $html = $this->get($this->url('?q=invented'))->assertOk()->getContent();
        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringNotContainsString('<b>Invented</b>', $html);
        $this->get($this->url('?keyword='.urlencode('<script>x</script>')))->assertDontSee('<script>x</script>', false);
        $q = urlencode('"><script>x</script>');
        $this->get($this->url('?q='.$q))->assertOk()->assertDontSee('<script>x</script>', false)->assertDontSee('"><script', false)->assertSee('Clear all filters');
    }

    public function test_the_overview_links_the_pages_the_pdf_and_the_videos(): void
    {
        $this->conference->forceFill(['book_pdf_url' => 'https://example.com/book.pdf', 'videos_url' => 'https://example.com/videos'])->save();
        $plain = Conference::factory()->create(['slug' => 'exconf-pdf', 'name' => 'EXCONFPDF']);
        $plain->forceFill(['book_pdf_url' => 'https://example.com/other.pdf', 'videos_url' => 'https://example.com/other-videos'])->save();
        $this->abstract('Invented entry');

        $html = $this->get('/conferences')->assertOk()->getContent();
        $this->assertStringContainsString('href="'.url('/conferences/exconf-list/abstracts').'" class="badge-circle">Abstracts<', $html);
        $this->assertStringNotContainsString('href="https://example.com/book.pdf"', $html);
        $this->assertStringContainsString('href="https://example.com/videos"', $html);
        // R4-19: the badge opens the Book tab in the same window; the old address is that tab's button.
        $this->assertStringNotContainsString('href="https://example.com/other.pdf"', $html);
        $this->assertStringContainsString('href="'.url('/conferences/exconf-pdf/book').'" class="badge-circle">Abstracts (PDF)<', $html);

        $this->video('Invented entry with video');
        $html = $this->get('/conferences')->getContent();
        $this->assertStringContainsString('href="'.url('/conferences/exconf-list/abstracts').'?video=1" class="badge-circle">Videos<', $html);
        $this->assertStringNotContainsString('href="https://example.com/videos"', $html);
        $this->assertStringContainsString('href="https://example.com/other-videos"', $html);
    }
}
