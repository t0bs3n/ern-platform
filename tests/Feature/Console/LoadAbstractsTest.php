<?php

namespace Tests\Feature\Console;

use App\Console\Commands\LoadAbstracts;
use App\Models\DatabaseLog;
use App\Models\Publication;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * R2-27: ern:load-abstracts. Crossref and OpenAlex are faked; no test reaches the internet. All people, titles
 * and DOIs are invented. DatabaseMigrations, not RefreshDatabase: one test searches for a word of a loaded
 * abstract, and the server's full-text index does not see rows of an open transaction.
 */
class LoadAbstractsTest extends TestCase
{
    use DatabaseMigrations;

    private const TITLE = 'Sleep and stress in invented esports players';

    private const TEXT = 'Invented players reported less sleep and more stress during the invented season of the quokka league.';

    /** @var array<string, mixed> url part => response */
    private array $answers = [];

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        config(['services.sources' => ['contact_email' => 'ern-test@example.test', 'openalex_key' => null, 'ncbi_key' => null]]);
        $this->travelTo('2026-12-21 12:00');
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            foreach ($this->answers as $part => $response) {
                if (str_contains($request->url(), $part)) {
                    return is_callable($response) ? $response($request) : $response;
                }
            }

            return Http::response('', 404);
        });
    }

    private function entry(string $doi = '10.5555/a', array $more = []): Publication
    {
        return Publication::factory()->create($more + ['title' => self::TITLE, 'doi' => $doi, 'abstract' => null, 'abstract_loaded_at' => null]);
    }

    private function crossref(string $doi, ?string $abstract = self::TEXT, string $title = self::TITLE): void
    {
        $message = ['DOI' => $doi, 'title' => [$title]];
        if ($abstract !== null) {
            $message['abstract'] = '<jats:p>'.$abstract.'</jats:p>';
        }
        $this->answers['api.crossref.org/works/'.$doi] = Http::response(['message' => $message]);
    }

    private function openalex(string $doi, ?string $abstract = self::TEXT, string $title = self::TITLE): void
    {
        $index = [];
        foreach (explode(' ', (string) $abstract) as $position => $word) {
            $index[$word][] = $position;
        }
        $this->answers['api.openalex.org/works/doi:'.$doi] = Http::response(['id' => 'https://openalex.org/W1', 'display_name' => $title, 'abstract_inverted_index' => $abstract === null ? null : $index]);
    }

    /** @return array{int, string} */
    private function load(array $options = []): array
    {
        $code = Artisan::call('ern:load-abstracts', $options);

        return [$code, Artisan::output()];
    }

    private function sentTo(string $host): int
    {
        return Http::recorded(fn (Request $request) => $request->url() !== '' && str_contains($request->url(), $host))->count();
    }

    public function test_crossref_first_stored_with_source_and_date(): void
    {
        $entry = $this->entry();
        $this->crossref('10.5555/a');
        $this->openalex('10.5555/a', 'Another text that must not be used because Crossref had one already.');

        [$code, $out] = $this->load();

        $this->assertSame(0, $code, $out);
        $entry->refresh();
        $this->assertSame(self::TEXT, $entry->abstract);
        $this->assertSame('crossref', $entry->abstract_source);
        $this->assertTrue($entry->abstract_loaded_at->equalTo(now()));
        $this->assertStringContainsString('Asked: 1', $out);
        $this->assertStringContainsString('Found at Crossref: 1', $out);
        $this->assertStringContainsString('Found at OpenAlex: 0', $out);
        $this->assertStringContainsString('Still to ask: 0', $out);
        $this->assertSame(0, $this->sentTo('api.openalex.org'));
    }

    public function test_openalex_when_crossref_has_none(): void
    {
        $entry = $this->entry();
        $this->crossref('10.5555/a', null);
        $this->openalex('10.5555/a');

        [, $out] = $this->load();

        $entry->refresh();
        $this->assertSame(self::TEXT, $entry->abstract);
        $this->assertSame('openalex', $entry->abstract_source);
        $this->assertStringContainsString('Found at OpenAlex: 1', $out);
    }

    public function test_none_found_is_marked_and_not_asked_again(): void
    {
        $entry = $this->entry();

        [$code, $out] = $this->load();

        $this->assertSame(0, $code, $out);
        $entry->refresh();
        $this->assertNull($entry->abstract);
        $this->assertNull($entry->abstract_source);
        $this->assertNotNull($entry->abstract_loaded_at);
        $this->assertStringContainsString('None found: 1', $out);
        $this->assertStringContainsString('Still to ask: 0', $out);

        $sent = $this->sentTo('api.');
        [, $second] = $this->load();

        $this->assertSame($sent, $this->sentTo('api.'));
        $this->assertStringContainsString('Asked: 0', $second);
    }

    public function test_an_error_is_counted_left_unmarked_and_the_next_entry_is_asked(): void
    {
        $broken = $this->entry('10.5555/broken');
        $fine = $this->entry('10.5555/fine');
        $this->answers['api.crossref.org/works/10.5555/broken'] = Http::response('', 400);
        $this->crossref('10.5555/fine');

        [$code, $out] = $this->load();

        $this->assertSame(0, $code, $out);
        $this->assertNull($broken->refresh()->abstract_loaded_at);
        $this->assertSame(self::TEXT, $fine->refresh()->abstract);
        $this->assertStringContainsString('Errors: 1', $out);
        $this->assertStringContainsString('Still to ask: 1', $out);
        $this->assertStringContainsString('Crossref answered with error 400.', $out);
    }

    public function test_five_errors_in_a_row_stop_with_failure(): void
    {
        foreach (range(1, 7) as $n) {
            $this->entry('10.5555/e'.$n);
        }
        $this->answers['api.crossref.org'] = Http::response('', 400);

        [$code, $out] = $this->load();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Asked: 5', $out);
        $this->assertStringContainsString('Errors: 5', $out);
        $this->assertStringContainsString('Still to ask: 7', $out);
        $this->assertSame(1, substr_count($out, 'Crossref answered with error 400.'));
        $this->assertSame(5, $this->sentTo('api.crossref.org'));
    }

    public function test_entries_that_always_fail_do_not_keep_later_entries_from_being_asked(): void
    {
        foreach (range(1, 6) as $n) {
            $this->entry('10.5555/bad'.$n);
            $this->answers['api.crossref.org/works/10.5555/bad'.$n] = Http::response('', 400);
        }
        $good = [$this->entry('10.5555/good1'), $this->entry('10.5555/good2')];
        $this->crossref('10.5555/good1');
        $this->crossref('10.5555/good2');

        // The order is random, so one run may stop early; over some runs every good entry has its turn.
        $left = fn () => collect($good)->filter(fn (Publication $entry) => $entry->refresh()->abstract === null)->count();
        for ($run = 0; $run < 100 && $left() > 0; $run++) {
            $this->load();
        }

        $this->assertSame(0, $left());
        $this->assertSame(6, Publication::query()->whereNull('abstract_loaded_at')->count());
    }

    public function test_a_doi_corrected_meanwhile_gets_no_abstract_of_the_old_doi(): void
    {
        $entry = $this->entry();
        $this->answers['api.crossref.org/works/10.5555/a'] = function () use ($entry) {
            Publication::query()->whereKey($entry->id)->toBase()->update(['doi' => '10.5555/corrected']);

            return Http::response(['message' => ['DOI' => '10.5555/a', 'title' => [self::TITLE], 'abstract' => self::TEXT]]);
        };

        [, $out] = $this->load();

        $entry->refresh();
        $this->assertNull($entry->abstract);
        $this->assertNull($entry->abstract_loaded_at);
        $this->assertStringContainsString('Still to ask: 1', $out);
    }

    public function test_a_filled_abstract_is_never_asked_or_touched(): void
    {
        $entry = $this->entry('10.5555/a', ['abstract' => 'Written by the team, long enough to count as an abstract text.', 'abstract_source' => 'editor']);
        $this->crossref('10.5555/a');

        [, $out] = $this->load();

        $this->assertSame('Written by the team, long enough to count as an abstract text.', $entry->refresh()->abstract);
        $this->assertSame('editor', $entry->abstract_source);
        $this->assertNull($entry->abstract_loaded_at);
        $this->assertStringContainsString('Asked: 0', $out);
        Http::assertNothingSent();
    }

    public function test_an_abstract_written_meanwhile_is_not_overwritten(): void
    {
        $entry = $this->entry();
        $this->answers['api.crossref.org/works/10.5555/a'] = function () use ($entry) {
            Publication::query()->whereKey($entry->id)->toBase()->update(['abstract' => 'Typed by the team while the loader was asking.', 'abstract_source' => 'editor', 'abstract_loaded_at' => now()]);

            return Http::response(['message' => ['DOI' => '10.5555/a', 'title' => [self::TITLE], 'abstract' => self::TEXT]]);
        };

        [, $out] = $this->load();

        $entry->refresh();
        $this->assertSame('Typed by the team while the loader was asking.', $entry->abstract);
        $this->assertSame('editor', $entry->abstract_source);
        $this->assertStringContainsString('Found at Crossref: 0', $out);
        $this->assertSame(0, DatabaseLog::where('action', DatabaseLog::ABSTRACTS_LOADED)->count());
    }

    public function test_hidden_merged_and_entries_without_doi_are_not_asked(): void
    {
        $this->entry('10.5555/hidden', ['status' => Publication::HIDDEN]);
        $this->entry('10.5555/merged', ['status' => Publication::MERGED]);
        $this->entry('10.5555/x', ['doi' => null]);
        $this->crossref('10.5555/hidden');
        $this->crossref('10.5555/merged');

        [, $out] = $this->load();

        $this->assertStringContainsString('Asked: 0', $out);
        Http::assertNothingSent();
        $this->assertSame(0, Publication::whereNotNull('abstract_loaded_at')->count());
    }

    public function test_the_trial_run_says_whether_the_openalex_key_is_set_and_never_shows_it(): void
    {
        config(['services.sources.openalex_key' => null]);
        $this->artisan('ern:load-abstracts', ['--dry-run' => true])->expectsOutputToContain('OpenAlex key: not set.')->assertSuccessful();

        config(['services.sources.openalex_key' => 'invented-key']);
        $this->artisan('ern:load-abstracts', ['--dry-run' => true])->expectsOutputToContain('OpenAlex key: set')
            ->doesntExpectOutputToContain('invented-key')->assertSuccessful();
    }

    #[DataProvider('titles')]
    public function test_which_titles_fit(string $mine, string $theirs, bool $fits): void
    {
        $this->assertSame($fits, LoadAbstracts::titlesFit($mine, $theirs));
        $this->assertSame($fits, LoadAbstracts::titlesFit($theirs, $mine));
    }

    /** @return array<string, array{string, string, bool}> */
    public static function titles(): array
    {
        return [
            'the same' => ['Esports', 'ESPORTS', true],
            'e-sports and esports' => ['Stress in e-sports', 'Stress in esports', true],
            'a subtitle left out' => ['Stress and coping: a study of invented players', 'Stress and coping', true],
            'a small difference' => ['Stress and coping among invented players', 'Stress and coping of invented player', true],
            'only common words shared' => ['The rise and fall of esports', 'The impact and future of esports', false],
            'one telling word' => ['Esports management', 'Strategic management of esports teams', false],
            'a generic title' => ['Introduction', 'Introduction to tax law', false],
            'two telling words in a longer title' => ['Motivation of esports players', 'Motivation and burnout of professional esports players', false],
            'two telling words, another topic' => ['Player performance in esports', 'Sleep, diet and performance of the esports player', false],
            'another field' => ['Mental health in esports', 'Mental health of nurses', false],
            'only a year left after folding' => ['電子競技 2020', '日本語の研究 2020', false],
            'the same in another script' => ['電子競技 2020', '電子競技 2020', true],
            'two scripts, one shared word' => ['電子競技 esports', '日本語の研究 esports', false],
            'another year' => ['Global esports market report 2019', 'Global esports market report 2020', false],
            'another part' => ['Player motivation in esports: Part 1', 'Player motivation in esports: Part 2', false],
            'the field alone' => ['Esports', 'Esports in education', false],
        ];
    }

    public function test_a_mismatched_title_is_not_stored_and_its_id_is_listed(): void
    {
        $entry = $this->entry();
        $this->crossref('10.5555/a', self::TEXT, 'Tax law for invented farmers');
        $this->openalex('10.5555/a');

        [$code, $out] = $this->load();

        $this->assertSame(0, $code, $out);
        $entry->refresh();
        $this->assertNull($entry->abstract);
        $this->assertNotNull($entry->abstract_loaded_at);
        $this->assertStringContainsString('Title did not match: 1', $out);
        $this->assertStringContainsString('Title did not match, entries: '.$entry->id, $out);
        $this->assertSame(0, $this->sentTo('api.openalex.org'));
    }

    /** R1-95: after "load 20" a person looks at some of them, so the run names them. */
    public function test_the_entries_that_got_an_abstract_are_listed_and_no_others(): void
    {
        $found = $this->entry();
        $this->crossref('10.5555/a');
        $none = $this->entry('10.5555/b');

        [$code, $out] = $this->load();

        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/^Found, entries: '.$found->id.'$/m', $out);
        $this->assertNotNull($none->refresh()->abstract_loaded_at);

        [, $out] = $this->load();
        $this->assertStringNotContainsString('Found, entries', $out);
    }

    public function test_a_replaced_doi_is_asked_at_openalex_and_not_again_on_every_run(): void
    {
        $entry = $this->entry();
        $this->answers['api.crossref.org/works/10.5555/a'] = Http::response('', 301, ['Location' => '/works/10.5555/new']);
        $this->openalex('10.5555/a');

        [$code, $out] = $this->load();

        $this->assertSame(0, $code, $out);
        $this->assertSame('openalex', $entry->refresh()->abstract_source);
        $this->assertStringContainsString('Errors: 0', $out);
        $this->assertStringContainsString('Still to ask: 0', $out);
    }

    public function test_abstracts_loaded_before_are_tidied_once_and_texts_of_the_team_stay(): void
    {
        $text = 'Abstract This paper asks &amp; answers.';
        $make = fn (?string $source, string $abstract) => Publication::factory()->create(['abstract' => $abstract, 'abstract_source' => $source, 'updated_at' => '2026-12-01 10:00']);
        $crossref = $make('crossref', $text);
        $openalex = $make('openalex', 'ABSTRACT: Play &lt;b&gt;matters&lt;/b&gt;.');
        $fine = $make('crossref', 'Abstract games are played (p<0.05); Smith & Co; fine.');
        $team = $make('editor', $text);
        $table = $make('table', $text);

        $migration = require database_path('migrations/2027_02_17_100000_tidy_loaded_abstracts.php');
        $migration->up();
        $migration->up();

        $this->assertSame('This paper asks & answers.', $crossref->refresh()->abstract);
        $this->assertSame('Play matters .', $openalex->refresh()->abstract);
        $this->assertSame('Abstract games are played (p<0.05); Smith & Co; fine.', $fine->refresh()->abstract);
        $this->assertSame($text, $team->refresh()->abstract);
        $this->assertSame($text, $table->refresh()->abstract);
        $this->assertSame('2026-12-01 10:00:00', $crossref->updated_at->format('Y-m-d H:i:s'));
    }

    public function test_a_subtitle_or_other_capitals_still_fit(): void
    {
        $entry = $this->entry();
        $this->crossref('10.5555/a', self::TEXT, 'SLEEP AND STRESS in invented esports players: a diary study (example)');

        $this->load();

        $this->assertSame(self::TEXT, $entry->refresh()->abstract);
    }

    public function test_a_short_abstract_counts_as_none(): void
    {
        $entry = $this->entry();
        $this->crossref('10.5555/a', 'Too short to be one.');

        [, $out] = $this->load();

        $this->assertNull($entry->refresh()->abstract);
        $this->assertStringContainsString('None found: 1', $out);
    }

    public function test_a_malformed_doi_is_not_asked_and_counts_as_none(): void
    {
        $entry = $this->entry('10.5555/ok');
        Publication::query()->whereKey($entry->id)->toBase()->update(['doi' => 'not a doi']);

        [, $out] = $this->load();

        Http::assertNothingSent();
        $this->assertStringContainsString('None found: 1', $out);
        $this->assertNotNull($entry->refresh()->abstract_loaded_at);
    }

    public function test_the_trial_run_sends_nothing_and_writes_nothing(): void
    {
        $this->entry('10.5555/a');
        $this->entry('10.5555/b');
        $this->entry('10.5555/c', ['abstract' => 'Already there, and long enough to be an abstract.']);
        $this->entry('10.5555/d', ['abstract_loaded_at' => now()->subDay()]);
        $this->entry('10.5555/e', ['doi' => null]);
        $this->crossref('10.5555/a');

        [$code, $out] = $this->load(['--dry-run' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Entries to ask: 2', $out);
        $this->assertStringContainsString('Already with an abstract: 1', $out);
        $this->assertStringContainsString('Asked before, nothing found: 1', $out);
        $this->assertStringContainsString('Published without a DOI: 1', $out);
        $this->assertStringContainsString('About 1 minutes; each run stops after 15 minutes.', $out);
        Http::assertNothingSent();
        $this->assertSame(0, Publication::whereNotNull('abstract')->where('doi', '10.5555/a')->count());
        $this->assertSame(0, DatabaseLog::count());
    }

    public function test_the_limit_asks_only_that_many(): void
    {
        foreach (range(1, 5) as $n) {
            $this->entry('10.5555/l'.$n);
            $this->crossref('10.5555/l'.$n);
        }

        [, $out] = $this->load(['--limit' => '2']);

        $this->assertStringContainsString('Asked: 2', $out);
        $this->assertStringContainsString('Still to ask: 3', $out);
        $this->assertSame(2, $this->sentTo('api.crossref.org'));

        [$code, $bad] = $this->load(['--limit' => '0']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Use a whole number from 1 to 5000', $bad);
    }

    public function test_the_run_stops_after_fifteen_minutes(): void
    {
        foreach (range(1, 3) as $n) {
            $this->entry('10.5555/t'.$n);
        }
        $this->answers['api.crossref.org'] = function () {
            $this->travelTo(now()->addMinutes(16));

            return Http::response(['message' => ['title' => [self::TITLE], 'abstract' => self::TEXT]]);
        };

        [$code, $out] = $this->load();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Asked: 1', $out);
        $this->assertStringContainsString('Still to ask: 2', $out);
        $this->assertStringContainsString('Stopped after 15 minutes. Start the workflow again to go on.', $out);
    }

    public function test_without_contact_address_nothing_is_asked_and_it_fails(): void
    {
        $this->entry();
        config(['services.sources.contact_email' => null]);

        foreach ([[], ['--dry-run' => true]] as $options) {
            [$code, $out] = $this->load($options);

            $this->assertSame(1, $code);
            $this->assertStringContainsString('The contact address for the public sources is not set (R2-21). Nothing was asked.', $out);
        }
        Http::assertNothingSent();
        $this->assertSame(0, Publication::whereNotNull('abstract_loaded_at')->count());
    }

    public function test_output_holds_counts_and_ids_only(): void
    {
        $this->entry('10.5555/a', ['keywords' => 'secretword']);
        $this->entry('10.5555/b');
        $this->crossref('10.5555/a');
        $this->crossref('10.5555/b', self::TEXT, 'Tax law for invented farmers');

        [, $trial] = $this->load(['--dry-run' => true]);
        [, $real] = $this->load();

        foreach ([$trial, $real] as $out) {
            foreach (['Sleep', 'invented', 'quokka', '10.5555', 'secretword', 'farmers', 'ern-test@example.test'] as $word) {
                $this->assertStringNotContainsString($word, $out, $word);
            }
        }
    }

    public function test_one_log_line_when_something_was_found(): void
    {
        $this->entry('10.5555/a');
        $this->entry('10.5555/b');
        $this->entry('10.5555/c');
        $this->crossref('10.5555/a');
        $this->crossref('10.5555/b');

        $this->load();

        $lines = DatabaseLog::where('action', DatabaseLog::ABSTRACTS_LOADED)->get();
        $this->assertCount(1, $lines);
        $this->assertSame('2', $lines[0]->detail);
        $this->assertNull($lines[0]->actor_id);

        DatabaseLog::query()->delete();
        $this->load();
        $this->assertSame(0, DatabaseLog::count());
    }

    public function test_checked_at_and_updated_at_stay(): void
    {
        $entry = $this->entry('10.5555/a', ['checked_at' => '2026-01-05 10:00:00']);
        Publication::query()->whereKey($entry->id)->toBase()->update(['updated_at' => '2026-01-06 10:00:00']);
        $this->crossref('10.5555/a');

        $this->load();

        $entry->refresh();
        $this->assertSame(self::TEXT, $entry->abstract);
        $this->assertSame('2026-01-05 10:00:00', $entry->checked_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-01-06 10:00:00', $entry->updated_at->format('Y-m-d H:i:s'));
    }

    public function test_a_loaded_abstract_is_searchable_and_shown_only_to_members(): void
    {
        $entry = $this->entry('10.5555/a', ['slug' => 'scholz-2022']);
        $this->crossref('10.5555/a');
        $this->load();

        $this->get('/database?q=quokka')->assertOk()->assertSee(self::TITLE)->assertDontSee('quokka league');
        $this->get('/database/'.$entry->slug)->assertOk()->assertDontSee('quokka league')->assertDontSee('via Crossref');
        $this->actingAs(User::factory()->create())->get('/database/'.$entry->slug)->assertOk()
            ->assertSee('quokka league')->assertSee('Abstract from the publication, via Crossref');
    }
}
