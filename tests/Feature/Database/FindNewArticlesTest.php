<?php

namespace Tests\Feature\Database;

use App\Database\ArticleSearch;
use App\Database\SearchStatus;
use App\Database\Sources\Crossref;
use App\Database\Sources\FoundWork;
use App\Database\Sources\OpenAlex;
use App\Database\Sources\PubMed;
use App\Database\Sources\Source;
use App\Database\Sources\SourceError;
use App\Models\Publication;
use App\Models\PublicationCandidate;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/** R2-16: the nightly search with fake sources (no request leaves the machine). */
class FindNewArticlesTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<CarbonImmutable> */
    public array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        $this->travelTo(CarbonImmutable::parse('2026-12-15 04:10:00', 'UTC'));
    }

    private function work(string $id, ?string $doi = null, string $title = 'Esports and sleep (example)', string $source = 'crossref'): FoundWork
    {
        return new FoundWork($source, $id, $doi, 'article', $title, 'Invented, A.', 2026, 'Journal (example)', null, true, null, null);
    }

    /**
     * A fake source that yields the given works, then optionally runs a callback or throws.
     *
     * @param  list<FoundWork>  $works
     */
    private function fake(string $name, array $works, ?\Throwable $fail = null, ?Closure $each = null): Source
    {
        $test = $this;

        return new class($name, $works, $fail, $each, $test) extends Source
        {
            public function __construct(private string $n, private array $works, private ?\Throwable $fail, private ?Closure $each, private FindNewArticlesTest $test) {}

            public function name(): string
            {
                return $this->n;
            }

            protected function paceMs(): int
            {
                return 0;
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function findSince(CarbonImmutable $from, array $terms): iterable
            {
                $this->test->asked[] = $from;
                foreach ($this->works as $work) {
                    if ($this->each) {
                        ($this->each)();
                    }
                    yield $work;
                }
                if ($this->fail) {
                    throw $this->fail;
                }
            }
        };
    }

    /**
     * @param  array<string, Source>  $sources
     * @return array<string, mixed>
     */
    private function search(array $sources): array
    {
        return (new ArticleSearch)->run($sources, CarbonImmutable::now()->addMinutes(ArticleSearch::RUN_MINUTES));
    }

    /** R1-84: another entry or found article of the same source does not make a new work known. */
    public function test_a_different_work_of_the_same_source_is_still_new(): void
    {
        Publication::factory()->create()->forceFill(['source' => 'crossref', 'source_id' => 'published'])->save();

        $this->assertSame(1, $this->search(['crossref' => $this->fake('Crossref', [$this->work('a')])])['crossref']['new']);
        $this->assertSame(1, $this->search(['crossref' => $this->fake('Crossref', [$this->work('a'), $this->work('b'), $this->work('published')])])['crossref']['new']);
    }

    public function test_new_works_become_candidates_with_status_new(): void
    {
        $result = $this->search(['crossref' => $this->fake('Crossref', [$this->work('a', '10.5555/A.1')])]);

        $candidate = PublicationCandidate::sole();
        $this->assertSame('new', $candidate->status);
        $this->assertSame('10.5555/a.1', $candidate->doi);
        $this->assertSame('crossref', $candidate->source);
        $this->assertSame('Esports and sleep (example)', $candidate->title);
        $this->assertTrue($candidate->open_access);
        $this->assertNull($candidate->esports);
        $this->assertSame(1, $result['crossref']['new']);
        $this->assertSame('1', SearchStatus::get('crossref', 'last_found'));
        $this->assertSame(0, Publication::count());
    }

    public function test_works_without_a_term_are_skipped(): void
    {
        $result = $this->search(['crossref' => $this->fake('Crossref', [$this->work('a', '10.5/a', 'Reaction times at a LAN')])]);

        $this->assertSame(0, PublicationCandidate::count());
        $this->assertSame(1, $result['crossref']['skipped']);
    }

    public function test_a_doi_already_published_is_skipped(): void
    {
        Publication::factory()->create(['doi' => '10.5555/known.1']);

        $this->search(['crossref' => $this->fake('Crossref', [$this->work('a', '10.5555/KNOWN.1')])]);

        $this->assertSame(0, PublicationCandidate::count());
    }

    public function test_a_doi_of_a_hidden_or_merged_publication_is_skipped(): void
    {
        Publication::factory()->hidden()->create(['doi' => '10.5555/hidden.1']);
        Publication::factory()->create(['doi' => '10.5555/merged.1', 'status' => Publication::MERGED]);

        $this->search(['crossref' => $this->fake('Crossref', [$this->work('a', '10.5555/hidden.1'), $this->work('b', '10.5555/merged.1')])]);

        $this->assertSame(0, PublicationCandidate::count());
    }

    public function test_a_doi_already_a_candidate_is_skipped(): void
    {
        $this->search(['crossref' => $this->fake('Crossref', [$this->work('a', '10.5555/c.1')])]);
        $this->search(['crossref' => $this->fake('Crossref', [$this->work('b', '10.5555/c.1')])]);

        $this->assertSame(1, PublicationCandidate::count());
    }

    public function test_the_same_doi_from_two_sources_gives_one_candidate(): void
    {
        $result = $this->search([
            'crossref' => $this->fake('Crossref', [$this->work('a', '10.5555/two.1')]),
            'openalex' => $this->fake('OpenAlex', [$this->work('W1', '10.5555/two.1', source: 'openalex')]),
        ]);

        $this->assertSame(1, PublicationCandidate::count());
        $this->assertSame(1, $result['openalex']['known']);
    }

    public function test_a_source_id_already_a_publication_or_candidate_is_skipped(): void
    {
        Publication::factory()->create(['doi' => null, 'source' => 'pubmed', 'source_id' => '9001']);
        $this->search(['openalex' => $this->fake('OpenAlex', [$this->work('W7', null, source: 'openalex')])]);

        $this->search([
            'pubmed' => $this->fake('PubMed', [$this->work('9001', null, source: 'pubmed')]),
            'openalex' => $this->fake('OpenAlex', [$this->work('W7', null, source: 'openalex')]),
        ]);

        $this->assertSame(1, PublicationCandidate::count());
    }

    public function test_a_unique_key_clash_is_counted_as_skipped_not_an_error(): void
    {
        // The check says "unknown", but another run stores the same work just before this insert.
        PublicationCandidate::creating(function () {
            DB::table('publication_candidates')->insert(['source' => 'crossref', 'source_id' => 'a', 'doi' => '10.5555/race.1', 'type' => 'article', 'title' => 'x', 'authors' => 'x', 'year' => 2026, 'venue' => 'x']);
        });

        $result = $this->search(['crossref' => $this->fake('Crossref', [$this->work('a', '10.5555/race.1')])]);

        $this->assertNull($result['crossref']['error']);
        $this->assertSame(0, $result['crossref']['new']);
        $this->assertSame(1, $result['crossref']['known']);
        $this->assertSame(1, PublicationCandidate::count());
        $this->assertNotNull(SearchStatus::get('crossref', 'last_success'));
    }

    public function test_an_over_long_doi_url_and_title_never_block_the_source(): void
    {
        $long = new FoundWork('crossref', 'long', '10.5555/'.str_repeat('a', 300), 'article', 'Esports '.str_repeat('t', 6000), str_repeat('Invented, A., ', 2000), 2026, 'Journal (example)', null, false, 'https://example.test/'.str_repeat('u', 2100), null);
        $after = $this->work('after', '10.5555/after.1');

        $result = $this->search(['crossref' => $this->fake('Crossref', [$long, $after])]);

        $this->assertNull($result['crossref']['error']);
        $this->assertSame(2, PublicationCandidate::count());
        $candidate = PublicationCandidate::where('source_id', 'long')->sole();
        $this->assertNull($candidate->doi);
        $this->assertNull($candidate->url);
        $this->assertSame(FoundWork::TITLE_MAX, mb_strlen($candidate->title));
        $this->assertNotNull(SearchStatus::get('crossref', 'last_success'));
    }

    public function test_a_work_the_database_refuses_is_skipped_and_the_rest_goes_on(): void
    {
        $first = true;
        PublicationCandidate::creating(function () use (&$first) {
            if ($first) {
                $first = false;
                throw new QueryException('mysql', 'insert', [], new \Exception('Data too long for column'));
            }
        });

        $result = $this->search(['crossref' => $this->fake('Crossref', [$this->work('a', '10.5555/bad.1'), $this->work('b', '10.5555/good.1')])]);

        $this->assertNull($result['crossref']['error']);
        $this->assertSame(1, $result['crossref']['new']);
        $this->assertSame(1, $result['crossref']['known']);
        $this->assertSame('10.5555/good.1', PublicationCandidate::sole()->doi);
    }

    public function test_first_run_looks_back_14_days(): void
    {
        $this->search(['crossref' => $this->fake('Crossref', [])]);

        $this->assertSame('2026-12-01', $this->asked[0]->toDateString());
    }

    public function test_later_runs_look_back_to_last_success_minus_3_days(): void
    {
        $this->search(['crossref' => $this->fake('Crossref', [])]);
        $this->travelTo(CarbonImmutable::parse('2026-12-16 04:10:00', 'UTC'));
        $this->search(['crossref' => $this->fake('Crossref', [])]);

        $this->assertSame('2026-12-12', $this->asked[1]->toDateString());
    }

    public function test_a_failing_source_leaves_the_others_running(): void
    {
        $result = $this->search([
            'crossref' => $this->fake('Crossref', [], SourceError::timeout('Crossref')),
            'openalex' => $this->fake('OpenAlex', [$this->work('W1', '10.5555/ok.1', source: 'openalex')]),
        ]);

        $this->assertSame('Crossref did not answer in time.', $result['crossref']['error']);
        $this->assertSame(1, $result['openalex']['new']);
        $this->assertSame(1, PublicationCandidate::count());
    }

    public function test_a_failing_source_keeps_its_last_success_and_stores_the_error(): void
    {
        $this->search(['crossref' => $this->fake('Crossref', [])]);
        $before = SearchStatus::get('crossref', 'last_success');
        $this->travelTo(CarbonImmutable::parse('2026-12-16 04:10:00', 'UTC'));

        $this->search(['crossref' => $this->fake('Crossref', [], SourceError::refused('Crossref', 503))]);

        $this->assertSame($before, SearchStatus::get('crossref', 'last_success'));
        $this->assertSame('Crossref answered with error 503.', SearchStatus::get('crossref', 'last_error'));
    }

    public function test_candidates_found_before_a_failure_are_kept(): void
    {
        $result = $this->search(['crossref' => $this->fake('Crossref', [$this->work('a', '10.5555/early.1')], SourceError::rateLimited('Crossref'))]);

        $this->assertSame(1, PublicationCandidate::count());
        $this->assertSame('1', SearchStatus::get('crossref', 'last_found'));
        $this->assertNull(SearchStatus::get('crossref', 'last_success'));
        $this->assertNotNull($result['crossref']['error']);
    }

    public function test_failures_count_days_not_runs(): void
    {
        $fail = fn () => $this->fake('Crossref', [], SourceError::timeout('Crossref'));
        $this->search(['crossref' => $fail()]);
        $this->search(['crossref' => $fail()]);
        $this->assertSame(1, SearchStatus::failures('crossref'));

        $this->travelTo(CarbonImmutable::parse('2026-12-16 04:10:00', 'UTC'));
        $this->search(['crossref' => $fail()]);
        $this->travelTo(CarbonImmutable::parse('2026-12-17 04:10:00', 'UTC'));
        $this->search(['crossref' => $fail()]);
        $this->assertSame(3, SearchStatus::failures('crossref'));
    }

    public function test_success_resets_failures_and_clears_the_error(): void
    {
        $this->search(['crossref' => $this->fake('Crossref', [], SourceError::timeout('Crossref'))]);
        $this->travelTo(CarbonImmutable::parse('2026-12-16 04:10:00', 'UTC'));
        $this->search(['crossref' => $this->fake('Crossref', [])]);

        $this->assertSame(0, SearchStatus::failures('crossref'));
        $this->assertNull(SearchStatus::get('crossref', 'last_error'));
        $this->assertSame('2026-12-16T04:10:00+00:00', SearchStatus::get('crossref', 'last_success'));
    }

    public function test_an_unexpected_error_stores_a_fixed_text_and_logs_no_message(): void
    {
        $secret = 'https://api.crossref.org/works?mailto=secret@example.test&api_key=KEY123';
        $logged = null;
        Log::shouldReceive('error')->once()->andReturnUsing(function ($message, $context) use (&$logged) {
            $logged = json_encode([$message, $context]);
        });

        $result = $this->search(['crossref' => $this->fake('Crossref', [], new \RuntimeException($secret))]);

        $this->assertSame('Crossref: the search stopped with an unexpected error.', SearchStatus::get('crossref', 'last_error'));
        $this->assertSame('Crossref: the search stopped with an unexpected error.', $result['crossref']['error']);
        $this->assertStringNotContainsString('secret@example.test', (string) $logged);
        $this->assertStringNotContainsString('KEY123', (string) $logged);
        $this->assertStringContainsString('RuntimeException', (string) $logged);
    }

    public function test_the_run_stops_after_five_minutes(): void
    {
        // Every page "takes" two minutes. The third page is refused, and the later source is not asked.
        Http::fake(['api.crossref.org/*' => function () {
            $this->travel(2)->minutes();

            return Http::response('{}');
        }]);
        $pages = new class extends Source
        {
            public int $delivered = 0;

            public function name(): string
            {
                return 'Crossref';
            }

            protected function paceMs(): int
            {
                return 0;
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function findSince(CarbonImmutable $from, array $terms): iterable
            {
                for ($page = 1; $page <= 5; $page++) {
                    $this->get('https://api.crossref.org/works', ['page' => $page]);
                    $this->delivered++;
                    yield new FoundWork('crossref', 'p'.$page, '10.5555/t.'.$page, 'article', 'Esports page '.$page.' (example)', 'Invented, A.', 2026, 'Journal (example)', null, false, null, null);
                }
            }
        };
        $later = $this->fake('PubMed', [$this->work('p', '10.5555/p.1', source: 'pubmed')]);

        $result = $this->search(['crossref' => $pages, 'pubmed' => $later]);

        $this->assertSame(3, $pages->delivered);
        $this->assertSame(3, PublicationCandidate::where('source', 'crossref')->count());
        $this->assertSame(0, PublicationCandidate::where('source', 'pubmed')->count());
        $this->assertSame('Crossref was stopped at the 5-minute limit; the search goes on in the next run.', $result['crossref']['error']);
        $this->assertSame('PubMed was not asked: the run reached its 5-minute limit.', $result['pubmed']['error']);
        $this->assertNull(SearchStatus::get('crossref', 'last_success'));
        $this->assertSame(3, collect(Http::recorded())->count());
    }

    public function test_the_source_waiting_longest_goes_first(): void
    {
        SearchStatus::put('crossref', 'last_success', '2026-12-14T04:10:00+00:00');
        SearchStatus::put('openalex', 'last_success', '2026-12-10T04:10:00+00:00');
        $order = [];
        $watch = function (string $name) use (&$order) {
            return function () use (&$order, $name) {
                $order[] = $name;
            };
        };

        $this->search([
            'crossref' => $this->fake('Crossref', [$this->work('a', '10.5/1')], null, $watch('crossref')),
            'openalex' => $this->fake('OpenAlex', [$this->work('b', '10.5/2', source: 'openalex')], null, $watch('openalex')),
            'pubmed' => $this->fake('PubMed', [$this->work('c', '10.5/3', source: 'pubmed')], null, $watch('pubmed')),
        ]);

        $this->assertSame(['pubmed', 'openalex', 'crossref'], $order);
    }

    public function test_language_unknown_is_stored_as_en(): void
    {
        $this->search(['crossref' => $this->fake('Crossref', [$this->work('a', '10.5555/l.1')])]);

        $this->assertSame('en', PublicationCandidate::sole()->language);
    }

    public function test_found_at_does_not_change_when_a_candidate_is_updated(): void
    {
        $this->search(['crossref' => $this->fake('Crossref', [$this->work('a', '10.5555/f.1')])]);
        $candidate = PublicationCandidate::sole();
        $found = $candidate->found_at->toDateTimeString();

        $this->travel(3)->days();
        $candidate->forceFill(['status' => PublicationCandidate::REJECTED, 'decided_at' => now()])->save();

        $this->assertSame($found, PublicationCandidate::sole()->found_at->toDateTimeString());
    }

    public function test_the_command_reports_one_line_per_source_and_ends_well_when_a_source_fails(): void
    {
        config(['services.sources.contact_email' => null]);

        $this->artisan('ern:find-new-articles')
            ->expectsOutputToContain('Crossref was not asked: the contact address')
            ->expectsOutputToContain('OpenAlex was not asked')
            ->expectsOutputToContain('PubMed was not asked')
            ->assertSuccessful();
    }

    public function test_the_schedule_runs_daily_at_0400_without_overlapping(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command, 'ern:find-new-articles'));

        $this->assertNotNull($event);
        $this->assertSame('0 4 * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(60, $event->expiresAt);
    }

    public function test_prune_is_scheduled_daily(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command, 'ern:prune-candidates'));

        $this->assertNotNull($event);
        $this->assertSame('0 0 * * *', $event->expression);
    }

    public function test_the_sources_are_the_three_clients(): void
    {
        $this->assertSame([Crossref::class, OpenAlex::class, PubMed::class], array_values(SearchStatus::SOURCES));
    }
}
