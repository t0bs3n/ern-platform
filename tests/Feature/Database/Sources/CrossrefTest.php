<?php

namespace Tests\Feature\Database\Sources;

use App\Database\Sources\Crossref;
use App\Database\Sources\FoundWork;
use App\Database\Sources\SourceError;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/** R2-15: the Crossref client. */
class CrossrefTest extends SourceTestCase
{
    private function find(): array
    {
        return $this->all((new Crossref)->findSince(CarbonImmutable::parse('2026-11-01'), ['esports', 'competitive gaming']));
    }

    public function test_maps_a_page_of_works_onto_found_works(): void
    {
        Http::fake(['api.crossref.org/*' => Http::sequence()->push($this->fixtureJson('crossref-works-page1.json'))->push($this->fixtureJson('crossref-works-last.json'))]);

        $works = $this->find();

        $this->assertCount(2, $works);
        [$article, $chapter] = $works;
        $this->assertInstanceOf(FoundWork::class, $article);
        $this->assertSame('crossref', $article->source);
        $this->assertSame('10.5555/example.2026.001', $article->doi);
        $this->assertSame('10.5555/EXAMPLE.2026.001', $article->sourceId);
        $this->assertSame('article', $article->type);
        $this->assertSame('Stress in competitive esports: A diary study', $article->title);
        $this->assertSame('Kowalczyk, L. M., Ferreira, J.-L., & Esports Health Group (example)', $article->authors);
        $this->assertSame(2026, $article->year);
        $this->assertSame('Journal of Example Studies, 12(3), e1024', $article->venue);
        $this->assertSame('en', $article->language);
        $this->assertTrue($article->openAccess);
        $this->assertNull($article->url);
        $this->assertSame('Players reported stress & sleep. We followed them.', $article->abstract);

        $this->assertSame('chapter', $chapter->type);
        $this->assertSame('Handbook of Example Games', $chapter->venue);
        $this->assertFalse($chapter->openAccess);
        $this->assertNull($chapter->language);
        $this->assertNull($chapter->abstract);
    }

    public function test_maps_other_types_and_skips_preprints_datasets_and_peer_reviews(): void
    {
        Http::fake(['api.crossref.org/*' => $this->fixtureJson('crossref-mixed-types.json')]);

        $works = $this->find();

        $this->assertSame(['proceedings', 'book', 'report'], array_map(fn ($w) => $w->type, $works));
        $this->assertSame('Proceedings of the Example Games Conference', $works[0]->venue);
        $this->assertSame('Example University Press', $works[1]->venue);
        $this->assertSame('Example Ministry of Education', $works[2]->authors);
        $this->assertSame(2023, $works[2]->year);
    }

    public function test_skips_works_without_title_year_or_author(): void
    {
        Http::fake(['api.crossref.org/*' => Http::sequence()->push($this->fixtureJson('crossref-works-page1.json'))->push($this->fixtureJson('crossref-works-last.json'))]);

        $this->assertNotContains('No authors here', array_map(fn ($w) => $w->title, $this->find()));
    }

    public function test_a_long_doi_gets_a_hashed_source_id(): void
    {
        $doi = '10.5555/'.str_repeat('x', 80);
        $page = ['message' => ['items' => [['DOI' => $doi, 'type' => 'journal-article', 'title' => ['Long'], 'author' => [['family' => 'Mori', 'given' => 'Kenji']], 'issued' => ['date-parts' => [[2026]]]]]]];
        Http::fake(['api.crossref.org/*' => $page]);

        $work = $this->find()[0];

        $this->assertSame('sha1:'.sha1($doi), $work->sourceId);
        $this->assertSame($doi, $work->doi);
    }

    public function test_sends_mailto_the_user_agent_and_the_filters(): void
    {
        Http::fake(['api.crossref.org/*' => $this->fixtureJson('crossref-works-last.json')]);

        $this->find();

        Http::assertSent(function (Request $request) {
            $query = self::sentQuery($request);

            return str_starts_with($request->url(), Crossref::WORKS.'?')
                && $request->header('User-Agent')[0] === 'ERN-Platform/1.0 (https://esportsresearch.net; mailto:ern-test@example.test)'
                && $query['mailto'] === self::EMAIL
                && str_starts_with($query['filter'], 'from-created-date:2026-11-01,type:journal-article,')
                && str_contains($query['filter'], 'type:proceedings-article')
                && ! str_contains($query['filter'], 'posted-content')
                && $query['query_bibliographic'] === 'esports competitive gaming'
                && $query['rows'] === '100'
                && $query['cursor'] === '*';
        });
    }

    /** R1-95: Crossref may send the same marker for the next page every time. Reading ends at an empty page or after five. */
    public function test_a_repeated_page_marker_does_not_end_the_search_early(): void
    {
        $page = $this->fixtureJson('crossref-works-page1.json');
        $page['message']['next-cursor'] = 'SAME';
        Http::fake(['api.crossref.org/*' => Http::response($page)]);

        $this->find();

        Http::assertSentCount(5);
    }

    public function test_paging_stops_after_five_pages_and_requests_are_one_second_apart(): void
    {
        $page = $this->fixtureJson('crossref-mixed-types.json');
        $cursors = [];
        Http::fake(function (Request $request) use ($page, &$cursors) {
            $cursors[] = self::sentQuery($request)['cursor'];
            $page['message']['next-cursor'] = 'C'.count($cursors);

            return Http::response($page);
        });

        $this->assertCount(15, $this->find());

        Http::assertSentCount(5);
        $this->assertSame(['*', 'C1', 'C2', 'C3', 'C4'], $cursors);
        Sleep::assertSequence(array_fill(0, 4, Sleep::for(1000)->milliseconds()));
    }

    public function test_paging_stops_when_the_results_end(): void
    {
        Http::fake(['api.crossref.org/*' => Http::sequence()->push($this->fixtureJson('crossref-works-page1.json'))->push($this->fixtureJson('crossref-works-last.json'))]);

        $this->find();

        Http::assertSentCount(2);
    }

    public function test_no_terms_means_no_request(): void
    {
        Http::fake();

        $this->assertSame([], $this->all((new Crossref)->findSince(CarbonImmutable::parse('2026-11-01'), [' ', '"'])));
        Http::assertNothingSent();
    }

    public function test_by_doi_returns_a_found_work(): void
    {
        Http::fake(['api.crossref.org/works/10.5555/example.2026.010*' => $this->fixtureJson('crossref-work.json')]);

        $work = (new Crossref)->byDoi('https://doi.org/10.5555/EXAMPLE.2026.010');

        $this->assertSame('Toxicity in team chat', $work?->title);
        $this->assertSame('Lindqvist, S., & Haddad, O.', $work->authors);
        $this->assertSame('Example Games Review, 4, 10-25', $work->venue);
        Http::assertSent(fn (Request $request) => self::sentQuery($request)['mailto'] === self::EMAIL);
    }

    public function test_by_doi_returns_null_for_an_unknown_or_malformed_doi(): void
    {
        Http::fake(['api.crossref.org/*' => Http::response('Resource not found.', 404)]);

        $this->assertNull((new Crossref)->byDoi('10.5555/unknown'));
        $this->assertNull((new Crossref)->byDoi('not a doi'));
        Http::assertSentCount(1);
    }

    public function test_by_doi_does_not_retry_or_wait(): void
    {
        Http::fake(['api.crossref.org/*' => Http::response('', 503, ['Retry-After' => '5'])]);

        try {
            (new Crossref)->byDoi('10.5555/example.2026.010');
            $this->fail('Expected an error.');
        } catch (SourceError $error) {
            $this->assertSame('Crossref answered with error 503.', $error->getMessage());
        }
        Http::assertSentCount(1);
        Sleep::assertNeverSlept();
    }

    public function test_does_nothing_without_contact_address(): void
    {
        config(['services.sources.contact_email' => null]);
        Http::fake();

        $this->assertFalse((new Crossref)->isConfigured());
        try {
            $this->find();
            $this->fail('Expected an error.');
        } catch (SourceError $error) {
            $this->assertSame('Crossref was not asked: the contact address for the public sources is not set.', $error->getMessage());
        }
        $this->expectException(SourceError::class);
        try {
            (new Crossref)->byDoi('10.5555/example.2026.010');
        } finally {
            Http::assertNothingSent();
        }
    }
}
