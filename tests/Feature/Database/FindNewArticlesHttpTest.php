<?php

namespace Tests\Feature\Database;

use App\Database\SearchStatus;
use App\Database\Sources\Source;
use App\Models\Publication;
use App\Models\PublicationCandidate;
use App\Models\SystemValue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/** R2-16: the nightly command with the recorded answers of R2-15 (nothing reaches the internet). */
class FindNewArticlesHttpTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'ern-test@example.test';

    private const KEY = 'test-key-123';

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        config(['services.sources' => ['contact_email' => self::EMAIL, 'openalex_key' => null, 'ncbi_key' => null]]);
    }

    private function fixtureJson(string $name): array
    {
        return json_decode((string) file_get_contents(base_path('tests/fixtures/sources/'.$name)), true);
    }

    private function fakeAll(int $runs = 1): void
    {
        $crossref = Http::sequence();
        $openalex = Http::sequence();
        for ($i = 0; $i < $runs; $i++) {
            $crossref->push($this->fixtureJson('crossref-works-page1.json'))->push($this->fixtureJson('crossref-works-last.json'));
            $openalex->push($this->fixtureJson('openalex-works-page1.json'))->push($this->fixtureJson('openalex-works-last.json'));
        }
        Http::fake([
            'api.crossref.org/*' => $crossref,
            'api.openalex.org/*' => $openalex,
            'eutils.ncbi.nlm.nih.gov/entrez/eutils/esearch.fcgi*' => $this->fixtureJson('pubmed-esearch.json'),
            'eutils.ncbi.nlm.nih.gov/entrez/eutils/efetch.fcgi*' => Http::response((string) file_get_contents(base_path('tests/fixtures/sources/pubmed-efetch.xml')), 200, ['Content-Type' => 'text/xml']),
        ]);
    }

    private function runCommand(): string
    {
        Artisan::call('ern:find-new-articles');

        return Artisan::output();
    }

    public function test_all_three_sources_end_to_end(): void
    {
        $this->fakeAll();

        $output = $this->runCommand();

        $this->assertSame(['crossref' => 2, 'openalex' => 1, 'pubmed' => 2], PublicationCandidate::query()->selectRaw('source, count(*) as n')->groupBy('source')->pluck('n', 'source')->map(fn ($n) => (int) $n)->all());
        $this->assertStringContainsString('Crossref: 2 new', $output);
        $this->assertStringContainsString('OpenAlex: 1 new', $output);
        $this->assertStringContainsString('PubMed: 2 new', $output);
        foreach (['crossref', 'openalex', 'pubmed'] as $key) {
            $this->assertNotNull(SystemValue::find('db_fetch.'.$key.'.last_success'));
            $this->assertNull(SystemValue::find('db_fetch.'.$key.'.last_error'));
        }
        $this->assertSame(0, Publication::count());
    }

    public function test_a_second_run_finds_nothing_new(): void
    {
        $this->fakeAll(2);
        $this->runCommand();

        $output = $this->runCommand();

        $this->assertSame(5, PublicationCandidate::count());
        $this->assertStringContainsString('Crossref: 0 new, 2 already known', $output);
    }

    public function test_paging_stops_after_five_pages(): void
    {
        $page = $this->fixtureJson('crossref-works-page1.json');
        $n = 0;
        Http::fake([
            'api.crossref.org/*' => function () use ($page, &$n) {
                $page['message']['next-cursor'] = 'N'.(++$n);

                return Http::response($page);
            },
            'api.openalex.org/*' => $this->fixtureJson('openalex-works-last.json'),
            'eutils.ncbi.nlm.nih.gov/*' => Http::response('{"esearchresult":{"idlist":[]}}'),
        ]);

        $this->runCommand();

        $this->assertSame(5, collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), 'api.crossref.org'))->count());
    }

    public function test_a_503_then_success_still_succeeds(): void
    {
        Http::fake([
            'api.crossref.org/*' => Http::sequence()->push('', 503)->push($this->fixtureJson('crossref-works-last.json')),
            'api.openalex.org/*' => $this->fixtureJson('openalex-works-last.json'),
            'eutils.ncbi.nlm.nih.gov/*' => Http::response('{"esearchresult":{"idlist":[]}}'),
        ]);

        $this->runCommand();

        $this->assertNull(SystemValue::find('db_fetch.crossref.last_error'));
        $this->assertNotNull(SystemValue::find('db_fetch.crossref.last_success'));
    }

    public function test_a_source_without_connection_fails_alone(): void
    {
        Http::fake([
            'api.crossref.org/*' => Http::failedConnection(),
            'api.openalex.org/*' => $this->fixtureJson('openalex-works-page1.json'),
            'eutils.ncbi.nlm.nih.gov/entrez/eutils/esearch.fcgi*' => $this->fixtureJson('pubmed-esearch.json'),
            'eutils.ncbi.nlm.nih.gov/entrez/eutils/efetch.fcgi*' => Http::response((string) file_get_contents(base_path('tests/fixtures/sources/pubmed-efetch.xml'))),
        ]);

        $output = $this->runCommand();

        $this->assertStringContainsString('Crossref could not be reached from the server.', $output);
        $this->assertSame('Crossref could not be reached from the server.', SystemValue::find('db_fetch.crossref.last_error')->value);
        $this->assertNull(SystemValue::find('db_fetch.crossref.last_success'));
        $this->assertNotNull(SystemValue::find('db_fetch.openalex.last_success'));
        $this->assertGreaterThan(0, PublicationCandidate::where('source', 'pubmed')->count());
    }

    public function test_a_429_with_long_retry_after_fails_only_that_source(): void
    {
        Http::fake([
            'api.crossref.org/*' => Http::response('', 429, ['Retry-After' => '3600']),
            'api.openalex.org/*' => $this->fixtureJson('openalex-works-last.json'),
            'eutils.ncbi.nlm.nih.gov/*' => Http::response('{"esearchresult":{"idlist":[]}}'),
        ]);

        $this->runCommand();

        $this->assertSame('Crossref asked us to wait; trying again on the next run.', SystemValue::find('db_fetch.crossref.last_error')->value);
        $this->assertNotNull(SystemValue::find('db_fetch.openalex.last_success'));
        $this->assertNotNull(SystemValue::find('db_fetch.pubmed.last_success'));
    }

    public function test_without_contact_address_no_request_is_sent_and_each_source_says_so(): void
    {
        config(['services.sources.contact_email' => null]);
        Http::fake();

        $output = $this->runCommand();

        Http::assertNothingSent();
        foreach (['Crossref', 'OpenAlex', 'PubMed'] as $name) {
            $this->assertStringContainsString($name.' was not asked: the contact address for the public sources is not set.', $output);
        }
        $this->assertSame(0, PublicationCandidate::count());
    }

    public function test_stored_errors_hold_no_contact_address_and_no_key(): void
    {
        config(['services.sources' => ['contact_email' => self::EMAIL, 'openalex_key' => self::KEY, 'ncbi_key' => self::KEY]]);
        Http::fake(['*' => Http::response('', 500)]);

        $output = $this->runCommand();

        $stored = SystemValue::query()->get()->map(fn ($row) => $row->key.'='.$row->value)->implode("\n");
        foreach ([self::EMAIL, self::KEY, 'mailto'] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
            $this->assertStringNotContainsString($secret, $output);
        }
        $this->assertStringContainsString('error 500', $stored);
    }

    public function test_the_source_class_is_base_of_all_clients(): void
    {
        foreach (SearchStatus::SOURCES as $class) {
            $this->assertInstanceOf(Source::class, app($class));
        }
    }
}
