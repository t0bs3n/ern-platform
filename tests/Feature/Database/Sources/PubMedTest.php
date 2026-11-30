<?php

namespace Tests\Feature\Database\Sources;

use App\Database\Sources\PubMed;
use App\Database\Sources\SourceError;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/** R2-15: the PubMed client. */
class PubMedTest extends SourceTestCase
{
    private function find(): array
    {
        return $this->all((new PubMed)->findSince(CarbonImmutable::parse('2026-11-01'), ['esports', 'video games']));
    }

    private function fake(?array $search = null): void
    {
        Http::fake([
            'eutils.ncbi.nlm.nih.gov/entrez/eutils/esearch.fcgi*' => $search ?? $this->fixtureJson('pubmed-esearch.json'),
            'eutils.ncbi.nlm.nih.gov/entrez/eutils/efetch.fcgi*' => Http::response($this->fixture('pubmed-efetch.xml'), 200, ['Content-Type' => 'text/xml']),
        ]);
    }

    public function test_maps_the_records(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-30 03:00'));
        $this->fake();

        [$first, $translated] = $this->find();

        $this->assertSame('pubmed', $first->source);
        $this->assertSame('90000001', $first->sourceId);
        $this->assertSame('10.5555/example.pm.1', $first->doi);
        $this->assertSame('article', $first->type);
        $this->assertSame('Wrist pain in professional esports players', $first->title);
        $this->assertSame('Nakamura, H. C., Ødegaard, E., & Esports Medicine Network (example)', $first->authors);
        $this->assertSame(2026, $first->year);
        $this->assertSame('Example Journal of Sport Medicine, 15(2), e45', $first->venue);
        $this->assertSame('de', $first->language);
        $this->assertTrue($first->openAccess);
        $this->assertNull($first->url);
        $this->assertSame('BACKGROUND: Players use their hands for hours. RESULTS: Pain was common.', $first->abstract);

        $this->assertSame('Esports and sleep in adolescents', $translated->title);
        $this->assertSame('Rossi, G.', $translated->authors);
        $this->assertNull($translated->language);
        $this->assertFalse($translated->openAccess);
        $this->assertSame('https://pubmed.ncbi.nlm.nih.gov/90000003/', $translated->url);
    }

    public function test_skips_preprints(): void
    {
        $this->fake();

        $this->assertNotContains('90000002', array_map(fn ($w) => $w->sourceId, $this->find()));
    }

    public function test_sends_tool_email_and_the_dates_on_every_request(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-30 03:00'));
        $this->fake();

        $this->find();

        Http::assertSentCount(2);
        Http::assertSent(function (Request $request) {
            $query = self::sentQuery($request);

            return str_starts_with($request->url(), PubMed::SEARCH)
                && $query['term'] === '(esports[tiab] OR "video games"[tiab])'
                && $query['datetype'] === 'edat' && $query['mindate'] === '2026/11/01' && $query['maxdate'] === '2026/11/30'
                && $query['tool'] === 'ern-platform' && $query['email'] === self::EMAIL && ! isset($query['api_key'])
                && $request->header('User-Agent')[0] === 'ERN-Platform/1.0 (https://esportsresearch.net; mailto:ern-test@example.test)';
        });
        Http::assertSent(function (Request $request) {
            $query = self::sentQuery($request);

            return str_starts_with($request->url(), PubMed::FETCH)
                && $query['id'] === '90000001,90000002,90000003' && $query['retmode'] === 'xml'
                && $query['tool'] === 'ern-platform' && $query['email'] === self::EMAIL;
        });
    }

    public function test_paces_350_ms_without_a_key_and_110_ms_with_one(): void
    {
        $this->fake();
        $this->find();
        Sleep::assertSequence([Sleep::for(350)->milliseconds()]);

        Sleep::fake();
        config(['services.sources.ncbi_key' => 'test-key-123']);
        $this->find();
        Sleep::assertSequence([Sleep::for(110)->milliseconds()]);
        Http::assertSent(fn (Request $request) => (self::sentQuery($request)['api_key'] ?? null) === 'test-key-123');
    }

    public function test_fetches_at_most_five_batches_of_100(): void
    {
        $ids = array_map(fn ($i) => (string) (80000000 + $i), range(1, 650));
        $this->fake(['esearchresult' => ['idlist' => $ids]]);

        $this->find();

        Http::assertSentCount(6);
        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), PubMed::SEARCH) && self::sentQuery($request)['retmax'] === '500');
        Http::assertNotSent(fn (Request $request) => str_contains((string) (self::sentQuery($request)['id'] ?? ''), '80000501'));
    }

    public function test_broken_xml_gives_an_unreadable_error(): void
    {
        Http::fake([
            'eutils.ncbi.nlm.nih.gov/entrez/eutils/esearch.fcgi*' => $this->fixtureJson('pubmed-esearch.json'),
            'eutils.ncbi.nlm.nih.gov/entrez/eutils/efetch.fcgi*' => Http::response('<PubmedArticleSet><PubmedArticle>', 200),
        ]);

        $this->expectExceptionObject(SourceError::unreadable('PubMed'));
        $this->find();
    }

    public function test_does_nothing_without_contact_address(): void
    {
        config(['services.sources.contact_email' => '']);
        Http::fake();

        $this->expectException(SourceError::class);
        try {
            $this->find();
        } finally {
            Http::assertNothingSent();
        }
    }
}
