<?php

namespace Tests\Feature\Database\Sources;

use App\Database\Sources\OpenAlex;
use App\Database\Sources\SourceError;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/** R2-15: the OpenAlex client. */
class OpenAlexTest extends SourceTestCase
{
    private function find(): array
    {
        return $this->all((new OpenAlex)->findSince(CarbonImmutable::parse('2026-11-01'), ['esports', 'video games']));
    }

    private function fakePages(): void
    {
        Http::fake(['api.openalex.org/*' => Http::sequence()->push($this->fixtureJson('openalex-works-page1.json'))->push($this->fixtureJson('openalex-works-last.json'))]);
    }

    public function test_maps_works_including_conference_articles_as_proceedings(): void
    {
        $this->fakePages();

        [$article, $paper] = $this->find();

        $this->assertSame('openalex', $article->source);
        $this->assertSame('W9000000001', $article->sourceId);
        $this->assertSame('10.5555/example.oa.1', $article->doi);
        $this->assertSame('article', $article->type);
        $this->assertSame('Coaching in esports teams', $article->title);
        $this->assertSame('W9000000001', $article->sourceId);
        $this->assertSame('van der Berg, R., & Schäfer, M.', $article->authors);
        $this->assertSame('Example Sport Journal, 8(2), 101-118', $article->venue);
        $this->assertTrue($article->openAccess);
        $this->assertNull($article->url, 'An entry with a DOI needs no other address.');
        $this->assertSame('Coaches matter in esports.', $article->abstract);

        $this->assertSame('proceedings', $paper->type);
        $this->assertNull($paper->doi);
        $this->assertSame('https://conf.example.test/paper2', $paper->url);
        $this->assertSame('Example Conference on Games', $paper->venue);
        $this->assertSame('de', $paper->language);
        $this->assertNull($paper->abstract);
    }

    public function test_skips_preprints_and_datasets(): void
    {
        $this->fakePages();

        $this->assertSame(['Coaching in esports teams', 'Reaction times at a LAN'], array_map(fn ($w) => $w->title, $this->find()));
    }

    public function test_sends_the_search_and_no_contact_address(): void
    {
        $this->fakePages();

        $this->find();

        Http::assertSent(function (Request $request) {
            $query = self::sentQuery($request);

            return str_starts_with($request->url(), OpenAlex::WORKS.'?')
                && $query['filter'] === 'from_publication_date:2026-11-01'
                && $query['search'] === 'esports OR "video games"'
                && $query['per-page'] === '100'
                && $query['cursor'] === '*'
                && ! isset($query['mailto']) && ! isset($query['email']) && ! isset($query['api_key'])
                && $request->header('User-Agent')[0] === 'ERN-Platform/1.0 (https://esportsresearch.net)';
        });
    }

    public function test_sends_the_key_only_when_set(): void
    {
        config(['services.sources.openalex_key' => 'test-key-123']);
        $this->fakePages();

        $this->find();

        Http::assertSent(fn (Request $request) => (self::sentQuery($request)['api_key'] ?? null) === 'test-key-123');
    }

    public function test_paging_stops_after_five_pages(): void
    {
        $page = $this->fixtureJson('openalex-works-page1.json');
        $n = 0;
        Http::fake(function () use ($page, &$n) {
            $page['meta']['next_cursor'] = 'N'.(++$n);

            return Http::response($page);
        });

        $this->assertCount(10, $this->find());
        Http::assertSentCount(5);
        Sleep::assertSequence(array_fill(0, 4, Sleep::for(110)->milliseconds()));
    }

    public function test_does_nothing_without_contact_address(): void
    {
        config(['services.sources.contact_email' => 'not-an-address']);
        Http::fake();

        $this->expectException(SourceError::class);
        try {
            $this->find();
        } finally {
            Http::assertNothingSent();
        }
    }
}
