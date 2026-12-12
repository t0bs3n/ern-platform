<?php

namespace Tests\Feature\Conference;

use App\Conference\AbstractReading;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\Publication;
use App\Teaching\WithheldTalks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** R4-06: the page of one abstract. Invented data only. */
class ConferenceAbstractPageTest extends TestCase
{
    use RefreshDatabase;

    private Conference $conference;

    protected function setUp(): void
    {
        parent::setUp();
        $this->conference = Conference::factory()->create(['slug' => 'exconf-page', 'name' => 'EXCONFPAGE', 'status' => Conference::PAST, 'start_date' => '2026-11-03', 'end_date' => '2026-11-05']);
    }

    /** @param array<string, mixed> $attributes */
    private function abstract(string $title, array $attributes = [], ?Conference $conference = null): ConferenceAbstract
    {
        $abstract = ConferenceAbstract::factory()->make(['title' => $title] + $attributes);
        $abstract->conference_id = ($conference ?? $this->conference)->id;
        $abstract->status = $attributes['status'] ?? ConferenceAbstract::PUBLISHED;
        $abstract->save();

        return $abstract;
    }

    private function url(ConferenceAbstract $abstract, ?string $slug = null): string
    {
        return '/conferences/'.($slug ?? $this->conference->slug).'/abstracts/'.$abstract->id;
    }

    public function test_a_public_abstract_shows_its_parts_with_one_h1(): void
    {
        $a = $this->abstract('Invented title one', [
            'byline' => 'Anna Berg and Carl Dahl, Example University (example)',
            'authors' => ['Anna Berg', 'Carl Dahl'],
            'book_page' => 12,
            'sections' => [['heading' => 'Methods', 'text' => "First paragraph.\n\nSecond paragraph."], ['heading' => '', 'text' => 'No heading here.']],
            'keywords' => ['alpha', 'beta gamma'],
            'format' => 'panel',
        ]);

        $html = $this->get($this->url($a))->assertOk()
            ->assertSee('Conference abstract, as printed in the EXCONFPAGE Book of Abstracts')
            ->assertSee('Panel')
            ->assertSee('Invented title one')
            ->assertSee('<h3>Methods</h3>', false)
            ->assertSee('<p>First paragraph.</p>', false)
            ->assertSee('<p>Second paragraph.</p>', false)
            ->assertSee('A keyword shows all EXCONFPAGE abstracts that carry it.')
            ->assertSee('EXCONFPAGE Book of Abstracts, page 12')
            ->assertSee('Back to all abstracts')
            ->assertSee('Cite this abstract')
            ->assertSee('Copy citation')
            ->assertDontSee('aria-pressed', false)
            ->getContent();

        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertStringContainsString('href="'.url('/database').'?author=Berg"', $html);
        $this->assertStringContainsString('href="'.url('/database').'?author=Dahl"', $html);
        $this->assertStringContainsString('abstracts?keyword=beta%20gamma', $html);
        $this->assertStringNotContainsString('x-video', $html);
    }

    public function test_anything_not_public_answers_404(): void
    {
        $draft = $this->abstract('Draft one', ['status' => ConferenceAbstract::DRAFT]);
        $hidden = $this->abstract('Hidden one', ['status' => ConferenceAbstract::HIDDEN]);
        $other = Conference::factory()->create(['slug' => 'exconf-other', 'status' => Conference::PAST]);
        $foreign = $this->abstract('Foreign one', [], $other);
        $draftConference = Conference::factory()->create(['slug' => 'exconf-draft', 'status' => Conference::DRAFT]);
        $inDraft = $this->abstract('In a draft conference', [], $draftConference);

        $this->get($this->url($draft))->assertNotFound();
        $this->get($this->url($hidden))->assertNotFound();
        $this->get($this->url($foreign))->assertNotFound();
        $this->get($this->url($foreign, 'exconf-other'))->assertOk();
        $this->get($this->url($inDraft, 'exconf-draft'))->assertNotFound();
        $this->get('/conferences/nothing-here/abstracts/'.$foreign->id)->assertNotFound();
        $this->get('/conferences/exconf-page/abstracts/99999')->assertNotFound();
        $this->get('/conferences/exconf-page/abstracts/abc')->assertNotFound();
    }

    public function test_an_upcoming_conference_abstract_is_public_without_list_links(): void
    {
        $upcoming = Conference::factory()->create(['slug' => 'exconf-up', 'status' => Conference::UPCOMING]);
        $a = $this->abstract('Early abstract', ['keywords' => ['alpha']], $upcoming);

        $this->get($this->url($a, 'exconf-up'))->assertOk()->assertDontSee('keyword=', false)->assertDontSee('A keyword shows all');
    }

    public function test_the_citation_is_apa_7_with_and_without_a_page(): void
    {
        $c = $this->conference;
        $one = new ConferenceAbstract(['title' => 'Is this a title?', 'book_page' => 7, 'authors' => ['Anna Maria Berg']]);
        $this->assertSame('Berg, A. M. (2026). Is this a title? [Abstract]. In EXCONFPAGE Book of Abstracts (p. 7). Esports Research Network.', AbstractReading::citation($c, $one));

        $two = new ConferenceAbstract(['title' => 'Plain', 'authors' => ['Anna Berg', 'Carl van der Dahl']]);
        $this->assertSame('Berg, A., & van der Dahl, C. (2026). Plain [Abstract]. In EXCONFPAGE Book of Abstracts. Esports Research Network.', AbstractReading::citation($c, $two));

        $three = new ConferenceAbstract(['title' => 'Plain', 'authors' => ['Anna Berg', 'Carl Dahl', 'Jean-Luc Moe']]);
        $this->assertStringStartsWith('Berg, A., Dahl, C., & Moe, J.-L. (2026).', AbstractReading::citation($c, $three));

        $names = array_map(fn ($i) => 'Given Name'.chr(65 + $i), range(0, 21));
        $long = AbstractReading::apaAuthors($names);
        $this->assertStringContainsString(', . . . NameV, G.', $long);
        $this->assertSame(19, substr_count(explode(', . . . ', $long)[0], ', G.'));

        $none = new ConferenceAbstract(['title' => 'Only a title', 'authors' => []]);
        $this->assertStringStartsWith('Only a title [Abstract]. (2026). In EXCONFPAGE', AbstractReading::citation($c, $none));
    }

    public function test_the_page_prints_the_citation_as_text(): void
    {
        $a = $this->abstract('Citable', ['authors' => ['Anna Berg'], 'book_page' => 3]);
        $this->get($this->url($a))->assertSee('Berg, A. (2026). Citable [Abstract]. In EXCONFPAGE Book of Abstracts (p. 3). Esports Research Network.', false);
        $b = $this->abstract('No page', ['authors' => ['Anna Berg'], 'book_page' => null]);
        $this->get($this->url($b))->assertSee('In EXCONFPAGE Book of Abstracts. Esports Research Network.', false);
    }

    public function test_a_doi_links_to_a_published_entry_only_and_never_by_words(): void
    {
        Publication::factory()->create(['title' => 'Invented matched entry', 'doi' => '10.9999/matched.1', 'status' => Publication::PUBLISHED]);
        Publication::factory()->create(['title' => 'Invented unpublished entry', 'doi' => '10.9999/draft.1', 'status' => 'pending']);
        Publication::factory()->create(['title' => 'Words in a reference only', 'doi' => null, 'status' => Publication::PUBLISHED]);
        $a = $this->abstract('With references', ['references' => [
            'A. Author (2020). Matched. Journal. https://doi.org/10.9999/matched.1.',
            'B. Author (2021). Unpublished. doi:10.9999/draft.1',
            'C. Author (2022). Words in a reference only. Journal.',
            'D. Author (2023). Unknown. https://doi.org/10.9999/unknown.1',
        ]]);

        $html = $this->get($this->url($a))->assertOk()->getContent();
        $matched = Publication::where('doi', '10.9999/matched.1')->first();

        $this->assertSame(1, substr_count($html, 'In the database'));
        $this->assertStringContainsString('href="'.route('database.show', $matched->slug).'"', $html);
        $this->assertStringContainsString('href="https://doi.org/10.9999/matched.1"', $html);
        $this->assertStringContainsString('href="https://doi.org/10.9999/unknown.1"', $html);
        $this->assertStringContainsString('href="https://doi.org/10.9999/draft.1"', $html);
        // The closing full stop is not part of the DOI.
        $this->assertStringNotContainsString('matched.1.&quot;', $html);
        $this->assertStringNotContainsString('matched.1."', $html);
    }

    public function test_previous_and_next_follow_the_book_order(): void
    {
        $second = $this->abstract('Second in book', ['position' => 2]);
        $first = $this->abstract('First in book', ['position' => 1]);
        $third = $this->abstract('Third in book', ['position' => 3]);
        $this->abstract('Skipped draft', ['position' => 2, 'status' => ConferenceAbstract::DRAFT]);

        $this->get($this->url($second))->assertSee('href="'.url($this->url($first)).'"', false)->assertSee('href="'.url($this->url($third)).'"', false)
            ->assertSee('Previous abstract')->assertSee('Next abstract');
        $this->get($this->url($first))->assertDontSee('Previous abstract')->assertSee('Next abstract');
        $this->get($this->url($third))->assertSee('Previous abstract')->assertDontSee('Next abstract');
    }

    public function test_related_talks_use_keywords_and_authors_and_never_the_abstract_itself(): void
    {
        $a = $this->abstract('Main talk', ['keywords' => ['esports', 'tournament organization'], 'authors' => ['Anna Berg']]);
        $this->abstract('Shares a word', ['keywords' => ['organization'], 'authors' => ['Zed Zulu'], 'byline' => 'Zed Zulu']);
        $this->abstract('Shares an author', ['keywords' => ['nothing'], 'authors' => ['Anna Berg'], 'byline' => 'Anna Berg only']);
        $this->abstract('Unrelated', ['keywords' => ['esports', 'xyz'], 'authors' => ['Q R']]);
        $this->abstract('Hidden relative', ['keywords' => ['organization', 'tournament'], 'authors' => ['Anna Berg'], 'status' => ConferenceAbstract::HIDDEN]);

        $related = AbstractReading::related($a, ConferenceAbstract::public()->where('conference_id', $this->conference->id)->inBookOrder()->get());
        $this->assertSame(['Shares an author', 'Shares a word'], $related->pluck('title')->all());

        $html = $this->get($this->url($a))->assertSee('Related talks')->getContent();
        $this->assertStringContainsString('Shares an author', $html);
        $this->assertStringNotContainsString('Unrelated', $html);
        $this->assertStringNotContainsString('Hidden relative', $html);
        // The card shows the other talks only: the title "Main talk" appears in the h1 and the page title, not in the card.
        $this->assertSame(0, substr_count(substr($html, (int) strpos($html, 'Related talks')), 'Main talk'));
    }

    public function test_related_talks_are_at_most_three(): void
    {
        $a = $this->abstract('Main', ['keywords' => ['tournament']]);
        foreach (range(1, 5) as $i) {
            $this->abstract('Relative '.$i, ['keywords' => ['tournament']]);
        }
        $all = ConferenceAbstract::public()->where('conference_id', $this->conference->id)->inBookOrder()->get();
        $this->assertCount(3, AbstractReading::related($a, $all));
    }

    public function test_text_from_people_is_printed_as_text(): void
    {
        $a = $this->abstract('Title <script>alert(1)</script>', [
            'byline' => 'By <b>bold</b>',
            'sections' => [['heading' => '<i>h</i>', 'text' => '<script>alert(2)</script>']],
            'keywords' => ['<script>k</script>'],
            'references' => ['<script>r</script> https://doi.org/10.9999/x<y'],
        ]);
        $html = $this->get($this->url($a))->assertOk()->getContent();

        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringNotContainsString('<script>k', $html);
        $this->assertStringNotContainsString('<script>r', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(2)&lt;/script&gt;', $html);
    }

    public function test_a_withheld_talk_keeps_its_page_without_any_recording(): void
    {
        $title = 'Being an Esports Fan Across Borders';
        $this->assertTrue(WithheldTalks::isWithheld($title));
        $a = $this->abstract($title);
        // Written past the model, as a faulty import could.
        DB::table('conference_abstracts')->where('id', $a->id)->update([
            'recording_provider' => 'youtube', 'recording_id' => 'abcdefghijk', 'recording_agreed' => true,
            'recording_soon' => true, 'transcript' => "0:01 A secret transcript line.\n",
        ]);

        $html = $this->get($this->url($a))->assertOk()->assertSee($title)->getContent();
        $this->assertStringNotContainsString('abcdefghijk', $html);
        $this->assertStringNotContainsString('secret transcript', $html);
        $this->assertStringNotContainsString('youtube-nocookie', $html);
        $this->assertStringNotContainsString('in preparation', $html);
    }

    public function test_a_shown_recording_appears_and_an_unagreed_one_does_not(): void
    {
        $shown = $this->abstract('Recorded talk');
        DB::table('conference_abstracts')->where('id', $shown->id)->update(['recording_provider' => 'youtube', 'recording_id' => 'abcdefghijk', 'recording_agreed' => true, 'transcript' => "0:01 Transcript words here.\n"]);
        $unagreed = $this->abstract('Unagreed talk', ['position' => 9]);
        DB::table('conference_abstracts')->where('id', $unagreed->id)->update(['recording_provider' => 'youtube', 'recording_id' => 'zzzzzzzzzzz', 'recording_agreed' => false, 'transcript' => "0:01 Hidden words here.\n"]);

        $html = $this->get($this->url($shown))->assertOk()->getContent();
        $this->assertStringContainsString('data-embed="https://www.youtube-nocookie.com/embed/abcdefghijk?start=0"', $html);
        $this->assertStringContainsString('Transcript words here.', $html);

        $html = $this->get($this->url($unagreed))->assertOk()->assertSee('No recording is available for this talk')->getContent();
        $this->assertStringNotContainsString('zzzzzzzzzzz', $html);
        $this->assertStringNotContainsString('Hidden words here', $html);
    }

    public function test_the_hidden_abstract_is_absent_from_the_list_too(): void
    {
        $this->abstract('Visible one');
        $hidden = $this->abstract('Hidden one', ['status' => ConferenceAbstract::HIDDEN]);
        $this->get('/conferences/exconf-page/abstracts')->assertOk()->assertDontSee('Hidden one');
        $this->get($this->url($hidden))->assertNotFound();
    }

    public function test_the_surname_for_the_database_search(): void
    {
        $this->assertSame('Berg', AbstractReading::surname('Anna Maria Berg'));
        $this->assertSame('van der Dahl', AbstractReading::surname('Carl van der Dahl'));
        $this->assertSame('Solo', AbstractReading::surname('Solo'));
    }

    public function test_an_online_talk_says_pre_recorded_twice(): void
    {
        $a = $this->abstract('Online one', ['format' => 'online']);
        $html = $this->get($this->url($a))->assertOk()->getContent();
        $this->assertSame(2, substr_count($html, 'Pre-recorded talk'));
        $this->assertStringContainsString('Pre-recorded talk · Conference abstract, as printed', $html);

        $talk = $this->abstract('Live one', ['format' => 'talk']);
        $this->get($this->url($talk))->assertOk()->assertDontSee('Pre-recorded talk');
    }

    public function test_the_back_link_for_a_past_and_an_upcoming_conference(): void
    {
        $past = $this->abstract('Past one');
        $this->get($this->url($past))->assertSee('href="'.route('conferences.show', [$this->conference, 'abstracts']).'" class="x-small">Back to all abstracts<', false);

        $upcoming = Conference::factory()->create(['slug' => 'exconf-up2', 'name' => 'EXCONFUP', 'status' => Conference::UPCOMING]);
        $early = $this->abstract('Early one', [], $upcoming);
        $this->get($this->url($early, 'exconf-up2'))
            ->assertSee('href="'.route('conferences.show', $upcoming).'" class="x-small">Back to EXCONFUP<', false)
            ->assertDontSee('Back to all abstracts');
    }

    public function test_doi_matching_ignores_case_and_cuts_a_closing_bracket(): void
    {
        $entry = Publication::factory()->create(['doi' => '10.9999/mixed.case-1', 'status' => Publication::PUBLISHED]);
        $a = $this->abstract('Doi cases', ['references' => [
            'A. Author (2020). Upper. HTTPS://DOI.ORG/10.9999/MIXED.CASE-1',
            'B. Author (2021). Bracket (see https://doi.org/10.9999/mixed.case-1).',
        ]]);
        $html = $this->get($this->url($a))->assertOk()->getContent();

        $this->assertSame(2, substr_count($html, 'In the database'));
        $this->assertStringContainsString('href="'.route('database.show', $entry->slug).'"', $html);
        // The closing bracket and full stop stay outside the link and the tag, with no space before them.
        $this->assertStringContainsString('mixed.case-1</a>&nbsp;<a class="x-tag" href="'.route('database.show', $entry->slug).'">In the database</a>).</li>', $html);
        $this->assertStringContainsString('>https://doi.org/10.9999/mixed.case-1</a>', $html);
    }
}
