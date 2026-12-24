<?php

namespace Tests\Feature\Database;

use App\Models\Publication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R2-04: the page of one publication. */
class PublicationPageTest extends TestCase
{
    use RefreshDatabase;

    private function entry(array $attributes = []): Publication
    {
        return Publication::factory()->create($attributes + [
            'title' => 'Esports psychology and stress', 'authors' => 'Scholz, T. M., & Brandt, L.', 'year' => 2022,
            'venue' => 'Journal of Invented Studies, 3(1)', 'type' => 'article', 'topic' => 'Psychology', 'open_access' => true,
            'language' => 'de', 'summary' => 'Stress among players.', 'doi' => '10.9999/Stress', 'source' => 'crossref',
            'added_at' => '2026-10-26 09:00', 'checked_at' => '2026-11-03 10:00',
        ]);
    }

    public function test_a_published_entry_has_its_page_with_citation_and_facts(): void
    {
        $this->entry()->setTopics(['mental-health']);

        $response = $this->get('/database/scholz-2022')->assertOk()
            ->assertSee('<title>Esports psychology and stress | Esports Research Network</title>', false)
            ->assertSee('<link rel="canonical" href="'.route('database.show', 'scholz-2022').'">', false)
            ->assertSee('Journal article · 2022 · Journal of Invented Studies, 3(1)')
            ->assertSee('Scholz, T. M., &amp; Brandt, L.', false)
            ->assertSee('>Mental health</a>', false)->assertSee('Open access')->assertSee('German')
            ->assertSee('Stress among players.')
            ->assertSee('Cite this publication')
            ->assertSee('Scholz, T. M., &amp; Brandt, L. (2022). Esports psychology and stress. Journal of Invented Studies, 3(1). https://doi.org/10.9999/stress', false)
            ->assertSee('@article{scholz2022,', false)
            ->assertSee('href="https://doi.org/10.9999/stress"', false)
            ->assertSee('Keep and share')->assertSee('Copy the link to this page')
            ->assertSee('More like this')->assertSee('href="'.e(route('database.index', ['author' => 'Brandt'])).'"', false)
            ->assertSee('About this entry')
            ->assertSee('Journal article, published')
            ->assertSee('The publisher, through Crossref')
            ->assertSee('Written by the ERN database team')
            ->assertSee('26 October 2026')
            ->assertSee('<dt>Last checked</dt><dd>November 2026</dd>', false)
            ->assertSee('<nav aria-label="Breadcrumb"><ol class="x-crumbs">', false)
            ->assertSee('rel="noopener noreferrer"', false);

        $html = (string) $response->getContent();
        $this->assertSame(1, substr_count($html, '<h1'));
        $own = preg_quote(parse_url(url('/'), PHP_URL_HOST), '/');
        $this->assertDoesNotMatchRegularExpression('/<(script|iframe|link|img)[^>]+(src|href)="(https?:)?\/\/(?!'.$own.')/', $html, 'Nothing is loaded from another site.');
    }

    /** @return array<string, array{string, string}> */
    public static function sources(): array
    {
        return [
            'crossref' => ['crossref', 'The publisher, through Crossref'],
            'openalex' => ['openalex', 'OpenAlex'],
            'pubmed' => ['pubmed', 'PubMed'],
            'manual' => ['manual', 'Entered by hand'],
            'import' => ['import', 'The earlier ERN database'],
        ];
    }

    #[DataProvider('sources')]
    public function test_about_this_entry_names_where_the_details_came_from(string $source, string $label): void
    {
        $this->entry(['source' => $source]);

        $this->get('/database/scholz-2022')->assertSee('<dt>Details from</dt><dd>'.$label.'</dd>', false);
    }

    public function test_an_entry_of_the_first_import_without_summary_says_so(): void
    {
        $this->entry(['source' => 'import', 'added_at' => null, 'summary' => null, 'doi' => null, 'url' => 'https://example.org/paper']);

        $this->get('/database/scholz-2022')
            ->assertSee('With the first import')
            ->assertSee('<dt>Summary</dt><dd>None</dd>', false)
            ->assertSee('href="https://example.org/paper"', false);
    }

    public function test_hidden_and_unknown_entries_answer_404(): void
    {
        $this->entry()->forceFill(['status' => Publication::HIDDEN])->save();

        $this->get('/database/scholz-2022')->assertNotFound();
        $this->get('/database/no-such-entry-2020')->assertNotFound();
        $this->get('/database/Scholz-2022')->assertNotFound();
    }

    public function test_a_merged_entry_leads_permanently_to_the_one_kept(): void
    {
        $kept = $this->entry();
        $merged = Publication::factory()->create(['authors' => 'Scholz, T.', 'year' => 2022]);
        $merged->forceFill(['status' => Publication::MERGED, 'merged_into_id' => $kept->id])->save();
        $older = Publication::factory()->create(['authors' => 'Scholz, T.', 'year' => 2022]);
        $older->forceFill(['status' => Publication::MERGED, 'merged_into_id' => $merged->id])->save();

        $this->get('/database/'.$merged->slug)->assertStatus(301)->assertRedirect('/database/scholz-2022');
        $this->get('/database/'.$older->slug)->assertStatus(301)->assertRedirect('/database/scholz-2022');

        $kept->forceFill(['status' => Publication::HIDDEN])->save();
        $this->get('/database/'.$merged->slug)->assertNotFound();
    }

    public function test_a_loop_or_a_broken_merge_ends_in_404(): void
    {
        $a = Publication::factory()->create(['authors' => 'Loop, A.', 'year' => 2020]);
        $b = Publication::factory()->create(['authors' => 'Loop, B.', 'year' => 2020]);
        $a->forceFill(['status' => Publication::MERGED, 'merged_into_id' => $b->id])->save();
        $b->forceFill(['status' => Publication::MERGED, 'merged_into_id' => $a->id])->save();
        $broken = Publication::factory()->create(['authors' => 'Broken, A.', 'year' => 2020]);
        $broken->forceFill(['status' => Publication::MERGED, 'merged_into_id' => null])->save();

        $this->get('/database/'.$a->slug)->assertNotFound();
        $this->get('/database/'.$broken->slug)->assertNotFound();
    }

    public function test_only_safe_publisher_addresses_become_links(): void
    {
        $this->entry(['doi' => null, 'url' => 'javascript:alert(1)']);
        $this->get('/database/scholz-2022')->assertDontSee('Open at the publisher')->assertDontSee('javascript:', false);
        $this->assertNull(Publication::sole()->url);

        foreach (['http://example.org/x', 'data:text/html,x', ' https://exa mple.org', 'ftp://example.org'] as $bad) {
            $this->assertNull((new Publication)->fill(['url' => $bad])->url, $bad);
        }
        $this->assertSame('https://example.org/paper?id=1', (new Publication)->fill(['url' => 'https://example.org/paper?id=1'])->url);

        // A bad address written past the model is still never shown as a link.
        DB::table('publications')->update(['url' => 'javascript:alert(1)']);
        $this->get('/database/scholz-2022')->assertDontSee('javascript:', false)->assertDontSee('Open at the publisher');
    }

    public function test_with_a_doi_the_publisher_link_is_the_doi(): void
    {
        $this->entry(['url' => 'https://example.org/paper']);

        $this->get('/database/scholz-2022')->assertSee('href="https://doi.org/10.9999/stress"', false)->assertDontSee('example.org/paper');
    }

    public function test_the_page_escapes_what_it_shows(): void
    {
        $this->entry(['title' => '<script>alert(1)</script>', 'summary' => '<img src=x onerror=alert(1)>']);

        $this->get('/database/scholz-2022')->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('<img src=x', false);
    }

    public function test_the_search_results_link_to_the_page(): void
    {
        $this->entry();

        $this->get('/database')->assertSee('href="'.url('/database/scholz-2022').'"', false);
    }
}
