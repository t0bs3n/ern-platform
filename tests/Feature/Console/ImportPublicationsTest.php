<?php

namespace Tests\Feature\Console;

use App\Database\PublicationImportFile;
use App\Members\StrictCsv;
use App\Models\DatabaseLog;
use App\Models\Publication;
use App\Search\PublicationQuery;
use App\Search\PublicationSearch;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\HadATrialRun;
use Tests\Support\WatchesLocks;
use Tests\TestCase;

/**
 * R2-06: ern:import-publications. Built and tested with invented files only (tests/fixtures/publications-import.csv).
 * The output holds counts, row numbers and fixed words: the tests check it against the cells of the file.
 */
class ImportPublicationsTest extends TestCase
{
    use HadATrialRun, RefreshDatabase, WatchesLocks;

    private const HEADER = ['title', 'authors', 'year', 'type', 'venue', 'doi', 'url', 'language', 'topic', 'open_access', 'abstract', 'keywords'];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo('2026-12-21 12:00');
    }

    private function fixture(): string
    {
        return File::get(base_path('tests/fixtures/publications-import.csv'));
    }

    private function place(string $content): void
    {
        Storage::disk('local')->put(PublicationImportFile::PATH, $content);
    }

    private function fileIsThere(): bool
    {
        return Storage::disk('local')->exists(PublicationImportFile::PATH);
    }

    /**
     * One valid row with changes.
     *
     * @param  array<string, string>  $change
     * @return array<string, string>
     */
    private function row(array $change = []): array
    {
        return array_merge([
            'title' => 'An invented title', 'authors' => 'Example, A., & Sample, S. B.', 'year' => '2022', 'type' => 'article',
            'venue' => 'Journal of Invented Studies (example), 1(1)', 'doi' => '', 'url' => '', 'language' => '', 'topic' => '',
            'open_access' => '', 'abstract' => '', 'keywords' => '',
        ], $change);
    }

    /**
     * @param  list<array<string, string>>  $rows
     * @param  list<string>|null  $header
     */
    private function csv(array $rows, ?array $header = null, string $delimiter = ','): string
    {
        $header ??= self::HEADER;
        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, $header, $delimiter, '"', '');
        foreach ($rows as $row) {
            fputcsv($stream, array_map(fn ($name) => $row[$name] ?? '', $header), $delimiter, '"', '');
        }
        rewind($stream);
        $text = stream_get_contents($stream);
        fclose($stream);

        return $text;
    }

    /** @return array{int, string} */
    private function importRun(array $options = []): array
    {
        if ($options === []) {
            $this->hadATrialRun(PublicationImportFile::PATH);
        }
        $code = Artisan::call('ern:import-publications', $options);

        return [$code, Artisan::output()];
    }

    private function refused(string $content, string $expected): void
    {
        $this->place($content);
        [$code, $out] = $this->importRun();
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString($expected, $out);
        $this->assertSame(0, Publication::count());
        $this->assertTrue($this->fileIsThere());
    }

    public function test_the_invented_file_imports_eighteen_entries_with_their_fields(): void
    {
        $this->place($this->fixture());

        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Rows read: 20', $out);
        $this->assertStringContainsString('Ready to import: 18', $out);
        $this->assertStringContainsString('Twice in the file (skipped): rows 19, 20', $out);
        $this->assertStringContainsString('Imported 18 entries. Completed 0. Skipped 2. The file was deleted from the server. Next: the database team sorts the topics under Database, Entries.', $out);
        $this->assertSame(18, Publication::count());
        $this->assertSame(18, Publication::where('review', Publication::REVIEWED)->count());

        $first = Publication::where('title', 'A study of invented players')->firstOrFail();
        $this->assertSame('import', $first->source);
        $this->assertNull($first->source_id);
        $this->assertNull($first->legacy_id);
        $this->assertNull($first->added_at);
        $this->assertTrue($first->checked_at->isSameDay(now()));
        $this->assertSame(Publication::PUBLISHED, $first->status);
        $this->assertSame('10.1234/invented.one', $first->doi);
        $this->assertTrue($first->open_access);
        $this->assertSame('en', $first->language);
        $this->assertNull($first->topic);
        $this->assertSame("This invented abstract opens the first paragraph.\n\nThis second paragraph says more about the invented sample.", $first->abstract);
        $this->assertSame('example-2023', $first->slug);

        $doctoral = Publication::where('type', 'thesis')->where('venue', 'like', 'Doctoral%')->firstOrFail();
        $this->assertSame('Doctoral dissertation, University of Example (example)', $doctoral->venue);
        $this->assertSame('https://example.org/theses/six', $doctoral->url);
        $this->assertNull($doctoral->doi);
        $this->assertSame(1, Publication::where('type', 'working_paper')->count());
        $this->assertSame(2, Publication::where('type', 'thesis')->count());
        $this->assertSame('de', Publication::where('title', 'Eine erfundene Studie')->value('language'));
        $mind = Publication::where('title', 'An invented study of the mind')->sole();
        $this->assertSame([['mental-health'], null], [$mind->topicKeys(), $mind->topic]);
        $this->assertSame('Example Esports Federation (example)', Publication::where('title', 'An invented study by an organization')->value('authors'));
        $this->assertFalse(Publication::where('title', 'An invented book about games')->firstOrFail()->open_access);
        $this->assertFalse($this->fileIsThere());
    }

    public function test_a_semicolon_file_imports_the_same(): void
    {
        $stream = fopen('php://temp', 'r+');
        $this->place($this->fixture());
        $reader = fopen(Storage::disk('local')->path(PublicationImportFile::PATH), 'r');
        while (($cells = fgetcsv($reader, null, ',', '"', '')) !== false) {
            fputcsv($stream, $cells, ';', '"', '');
        }
        fclose($reader);
        rewind($stream);
        $this->place(stream_get_contents($stream));

        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $this->assertSame(18, Publication::count());
    }

    public function test_a_doi_in_the_database_is_skipped_also_when_the_entry_is_hidden(): void
    {
        Publication::factory()->hidden()->create(['doi' => '10.1234/hidden', 'title' => 'Another title', 'year' => 2001]);
        $this->place($this->csv([$this->row(['doi' => '10.1234/HIDDEN']), $this->row(['title' => 'A second title', 'doi' => '10.1234/new'])]));

        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Already in the database (skipped): rows 2', $out);
        $this->assertSame(1, Publication::where('source', 'import')->count());
        $this->assertSame('10.1234/new', Publication::where('source', 'import')->value('doi'));
    }

    public function test_a_second_row_with_the_same_doi_is_skipped(): void
    {
        $this->place($this->csv([$this->row(['doi' => '10.1234/same']), $this->row(['title' => 'A different title', 'doi' => '10.1234/SAME'])]));

        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Twice in the file (skipped): rows 3', $out);
        $this->assertSame(1, Publication::count());
        $this->assertSame('An invented title', Publication::value('title'));
    }

    public function test_the_same_folded_title_and_year_is_skipped_but_not_another_year(): void
    {
        Publication::factory()->hidden()->create(['title' => 'An invented title, again', 'year' => 2022, 'doi' => null]);
        $this->place($this->csv([
            $this->row(['title' => 'AN INVENTED TITLE AGAIN!']),
            $this->row(['title' => 'An invented title again', 'year' => '2021']),
            $this->row(['title' => 'An invented title; again', 'year' => '2021']),
        ]));

        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Already in the database (skipped): rows 2', $out);
        $this->assertStringContainsString('Twice in the file (skipped): rows 4', $out);
        $this->assertSame(2, Publication::count());
    }

    public function test_a_new_file_placed_during_the_import_stays_and_is_named(): void
    {
        $this->place($this->fixture());
        Publication::created(fn () => $this->place('a new file'));

        [$code, $out] = $this->importRun();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('It was not read and is still on the server: start again with a trial run', $out);
        $this->assertSame('a new file', Storage::disk('local')->get(PublicationImportFile::PATH));
    }

    public function test_a_second_run_imports_nothing_and_changes_nothing(): void
    {
        $this->place($this->fixture());
        $this->importRun();
        Publication::query()->update(['summary' => 'Edited by the team.']);
        $this->place($this->fixture());

        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Imported 0 entries. Completed 0. Skipped 20.', $out);
        $this->assertSame(18, Publication::count());
        $this->assertSame(18, Publication::where('summary', 'Edited by the team.')->count());
        $this->assertSame(1, DatabaseLog::where('action', DatabaseLog::IMPORTED)->count());
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function wrongValues(): array
    {
        return [
            'control character' => [['title' => "A title\x07here"], 'control character in a field'],
            'line break in title' => [['title' => "A title\nhere"], 'line break in title'],
            'line break in venue' => [['venue' => "Journal\nName"], 'line break in venue'],
            'html in title' => [['title' => 'A <b>bold</b> title'], 'HTML in title'],
            'html in abstract' => [['abstract' => 'Text <script>x</script>'], 'HTML in abstract'],
            'html link in abstract' => [['abstract' => 'See <a href="https://example.org">here</a>'], 'HTML in abstract'],
            'title missing' => [['title' => ''], 'title missing'],
            'title too long' => [['title' => str_repeat('a', 1001)], 'title too long'],
            'title without letters' => [['title' => '--- ...'], 'title has no letters or digits'],
            'authors missing' => [['authors' => ''], 'authors missing'],
            'authors too long' => [['authors' => str_repeat('a', 2001)], 'authors too long'],
            'authors with and' => [['authors' => 'Example, A. and Sample, B.'], 'authors not in APA form'],
            'authors with a semicolon' => [['authors' => 'Example, A.; Sample, B.'], 'authors not in APA form'],
            'authors with a first name' => [['authors' => 'Example, Alex'], 'authors not in APA form'],
            'year of two digits' => [['year' => '22'], 'year not four digits'],
            'year missing' => [['year' => ''], 'year not four digits'],
            'year too early' => [['year' => '1949'], 'year before 1950 or after 2027'],
            'year too late' => [['year' => '2028'], 'year before 1950 or after 2027'],
            'type missing' => [['type' => ''], 'type missing'],
            'unknown type' => [['type' => 'blog'], 'type not one of the ten'],
            'venue missing' => [['venue' => ''], 'venue missing'],
            'venue too long' => [['venue' => str_repeat('a', 501)], 'venue too long'],
            'thesis venue' => [['type' => 'thesis', 'venue' => 'University of Example (example)'], 'thesis venue not in the form Doctoral dissertation, Institution'],
            'thesis venue without institution' => [['type' => 'thesis', 'venue' => 'Doctoral dissertation, '], 'thesis venue not in the form Doctoral dissertation, Institution'],
            'doi as a link' => [['doi' => 'https://doi.org/10.1234/abc'], 'DOI not in the form 10.xxxx/...'],
            'doi too long' => [['doi' => '10.1234/'.str_repeat('a', 250)], 'DOI too long'],
            'address not https' => [['url' => 'http://example.org/a'], 'address not https'],
            'address and doi' => [['url' => 'https://example.org/a', 'doi' => '10.1234/abc'], 'address and DOI both given'],
            'address too long' => [['url' => 'https://example.org/'.str_repeat('a', 2040)], 'address too long'],
            'unknown language' => [['language' => 'xx'], 'language not a known two-letter code'],
            'unknown topic' => [['topic' => 'Cooking'], 'topic not one of the 20'],
            'topic in other capitals' => [['topic' => 'Mental-Health'], 'topic not one of the 20'],
            'an earlier topic' => [['topic' => 'Psychology'], 'topic not one of the 20'],
            'open access maybe' => [['open_access' => 'maybe'], 'open access not yes, no or empty'],
            'abstract too long' => [['abstract' => str_repeat('a', 10001)], 'abstract too long'],
            'keywords with a comma' => [['keywords' => 'esports, motivation'], 'comma in keywords (use semicolons)'],
            'thirteen keywords' => [['keywords' => 'a1;a2;a3;a4;a5;a6;a7;a8;a9;b1;b2;b3;b4'], 'more than 12 keywords'],
            'a long keyword' => [['keywords' => 'fine; '.str_repeat('a', 61)], 'keyword longer than 60 characters'],
            'a keyword without letters' => [['keywords' => 'fine; ---'], 'keyword without letters or digits'],
            'html in keywords' => [['keywords' => 'fine; <b>bold</b>'], 'HTML in keywords'],
            'line break in keywords' => [['keywords' => "fine;\nsecond"], 'line break in keywords'],
        ];
    }

    /** @param  array<string, string>  $change */
    #[DataProvider('wrongValues')]
    public function test_each_wrong_value_refuses_the_whole_file_with_the_row_and_the_word(array $change, string $word): void
    {
        $this->refused($this->csv([$this->row(['title' => 'A fine first row']), $this->row($change)]), 'Row 3: '.$word);
    }

    public function test_comparisons_in_an_abstract_are_not_taken_for_html(): void
    {
        // Research abstracts often hold statistics; only a real tag counts as HTML.
        $this->place($this->csv([$this->row(['abstract' => 'Effects were small (p < .05, n<30), and a < b held for x <y.'])]));

        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $this->assertSame('Effects were small (p < .05, n<30), and a < b held for x <y.', Publication::firstOrFail()->abstract);
    }

    public function test_the_three_languages_added_on_21_december_are_accepted(): void
    {
        $this->place($this->csv([
            $this->row(['title' => 'A first invented study (example)', 'language' => 'id']),
            $this->row(['title' => 'A second invented study (example)', 'language' => 'hr']),
            $this->row(['title' => 'A third invented study (example)', 'language' => 'el']),
        ]));

        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $this->assertEqualsCanonicalizing(['id', 'hr', 'el'], Publication::pluck('language')->all());
        $this->get('/database')->assertOk()
            ->assertSee('<option value="id"', false)->assertSee('Indonesian')
            ->assertSee('<option value="hr"', false)->assertSee('Croatian')
            ->assertSee('<option value="el"', false)->assertSee('Greek');
        $this->get('/database?lang=el')->assertOk()->assertSee('A third invented study (example)')->assertDontSee('A first invented study (example)');
    }

    public function test_capitals_in_type_and_open_access_are_accepted(): void
    {
        $this->place($this->csv([$this->row(['type' => 'ARTICLE', 'open_access' => 'YES'])]));

        [$code] = $this->importRun();

        $this->assertSame(0, $code);
        $this->assertTrue(Publication::firstOrFail()->open_access);
        $this->assertSame('article', Publication::value('type'));
    }

    public function test_runs_of_spaces_are_folded_and_nothing_else_is_changed(): void
    {
        $this->place($this->csv([$this->row(['title' => '  An   invented  title ', 'abstract' => "First   part.\n\nSecond part."])]));

        $this->importRun();

        $this->assertSame('An invented title', Publication::value('title'));
        $this->assertSame("First part.\n\nSecond part.", Publication::value('abstract'));
    }

    public function test_the_problems_are_listed_with_their_rows_and_the_file_is_kept(): void
    {
        $this->place($this->csv([$this->row(['year' => '22']), $this->row(['title' => 'Fine', 'type' => 'blog']), $this->row(['title' => 'Also fine'])]));

        [$code, $out] = $this->importRun();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Problems: 2', $out);
        $this->assertStringContainsString('Row 2: year not four digits', $out);
        $this->assertStringContainsString('Row 3: type not one of the ten', $out);
        $this->assertStringContainsString('Fix the rows above in the spreadsheet, place the file again and start with a trial run.', $out);
        $this->assertSame(0, Publication::count());
        $this->assertTrue($this->fileIsThere());
    }

    public function test_an_unknown_column_refuses_the_file_by_its_number(): void
    {
        $header = [...self::HEADER, 'description'];
        $this->refused($this->csv([$this->row(['description' => 'Text'])], $header), 'The file has a column the import does not know (column 13). Remove it and try again. Nothing was imported.');
    }

    public function test_missing_required_columns_refuse_the_file(): void
    {
        $this->refused($this->csv([['title' => 'x']], ['title', 'authors', 'year', 'type']), 'The first row must name the columns title, authors, year, type and venue (docs/DEPLOY.md). Nothing was imported.');
    }

    public function test_columns_may_come_in_any_order_and_optional_ones_may_be_left_out(): void
    {
        $this->place($this->csv([$this->row()], ['venue', 'type', 'year', 'authors', 'title']));

        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $this->assertSame(1, Publication::count());
        $this->assertSame('en', Publication::value('language'));
    }

    public function test_a_missing_file_is_named_with_its_place(): void
    {
        [$code, $out] = $this->importRun();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('There is no file at '.PublicationImportFile::SHOWN_PATH, $out);
    }

    public function test_a_trial_run_writes_nothing_and_keeps_the_file(): void
    {
        $this->place($this->fixture());

        [$code, $out] = $this->importRun(['--dry-run' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Trial run: nothing was written.', $out);
        $this->assertStringContainsString('Ready to import: 18', $out);
        $this->assertStringContainsString('New entries by type: Journal article 10, Book 1, Book chapter 1, Report 2, Conference paper 1, Thesis 2, Working paper 1, Preprint 0, Conference abstract 0, Other 0', $out);
        $this->assertStringContainsString('New entries with an abstract: 2', $out);
        $this->assertStringContainsString('Problems: 0', $out);
        $this->assertSame(0, Publication::count());
        $this->assertSame(0, DatabaseLog::count());
        $this->assertTrue($this->fileIsThere());
    }

    public function test_the_output_never_holds_a_title_a_name_a_doi_or_an_abstract(): void
    {
        $this->place($this->fixture().$this->csv([$this->row(['title' => 'Secretive invented title', 'authors' => 'Hidden, Q.', 'year' => '22', 'doi' => '10.9999/secret', 'abstract' => 'Secret abstract words', 'keywords' => 'secretkeyword; another one'])], null, ','));
        // The second header row is a row of its own: it has no valid year, so the file is refused and the output is the report.
        [, $trial] = $this->importRun(['--dry-run' => true]);
        [, $real] = $this->importRun();
        $this->place($this->fixture());
        [, $good] = $this->importRun();

        foreach ([$trial, $real, $good] as $out) {
            foreach (['Secretive', 'Hidden', 'secret', 'secretkeyword', 'another one', 'invented', 'Example', 'Sample', 'Doctoral', 'Federation', 'example.org', '10.1234'] as $cell) {
                $this->assertStringNotContainsString($cell, $out, $cell);
            }
        }
    }

    public function test_a_successful_import_deletes_the_file_and_writes_one_line_with_the_count(): void
    {
        $this->place($this->fixture());

        $this->importRun();

        $this->assertFalse($this->fileIsThere());
        $lines = DatabaseLog::where('action', DatabaseLog::IMPORTED)->get();
        $this->assertCount(1, $lines);
        $this->assertSame('18', $lines[0]->detail);
        $this->assertNull($lines[0]->actor_id);
        $this->assertNull($lines[0]->publication_id);
    }

    public function test_a_run_that_imports_nothing_writes_no_log_line(): void
    {
        $this->place($this->csv([$this->row()]));
        $this->importRun();
        DatabaseLog::query()->delete();
        $this->place($this->csv([$this->row()]));

        $this->importRun();

        $this->assertSame(0, DatabaseLog::count());
    }

    public function test_a_refused_import_keeps_the_file_and_writes_nothing(): void
    {
        $this->place($this->csv([$this->row(), $this->row(['title' => 'Another title', 'year' => '1800'])]));

        [$code] = $this->importRun();

        $this->assertSame(1, $code);
        $this->assertSame(0, Publication::count());
        $this->assertSame(0, DatabaseLog::count());
        $this->assertTrue($this->fileIsThere());
    }

    public function test_a_database_error_rolls_everything_back_and_names_only_the_class(): void
    {
        $this->place($this->csv([$this->row(), $this->row(['title' => 'A second title']), $this->row(['title' => 'A third title'])]));
        // The third insert fails, as a unique-key clash would.
        DB::listen(function ($query) {
            if (preg_match('/^insert into [`"]publications[`"]/', $query->sql) === 1 && DB::table('publications')->count() === 3) {
                throw new QueryException('sqlite', $query->sql, [], new \Exception('Secretive details'));
            }
        });

        [$code, $out] = $this->importRun();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('The database refused row 4 (', $out);
        $this->assertStringContainsString('Nothing was imported.', $out);
        $this->assertStringNotContainsString('Secretive', $out);
        $this->assertSame(0, Publication::count());
        $this->assertSame(0, DatabaseLog::count());
        $this->assertTrue($this->fileIsThere());
    }

    public function test_imported_entries_are_in_no_feed_no_new_filter_and_no_digest(): void
    {
        $this->place($this->fixture());
        $this->importRun();

        $this->get('/feed/database.xml')->assertOk()->assertDontSee('<item>', false);

        $search = app(PublicationSearch::class);
        $this->assertSame(0, $search->count(PublicationQuery::fromArray(['new' => '1'], member: true)));
        $this->assertSame(18, $search->count(PublicationQuery::fromArray([])));
        $this->assertCount(0, $search->addedBetween(PublicationQuery::fromArray([]), now()->subYear(), now()->addDay(), 50));
        $this->assertCount(0, $search->newest(PublicationQuery::fromArray([]), 50));
        $this->assertNull(Publication::where('added_at', '!=', null)->first());
    }

    /** An entry as the database has it, for the completing tests. */
    private function there(array $more = []): Publication
    {
        return Publication::factory()->create($more + ['title' => 'An invented title', 'year' => 2022, 'doi' => null, 'abstract' => null, 'keywords' => null, 'summary' => 'Team text.']);
    }

    public function test_the_keywords_column_is_read_and_stored(): void
    {
        $this->place($this->csv([
            $this->row(['keywords' => '  esports;  team   play ;; Esports ; Motivation ', 'abstract' => 'Some invented abstract text.']),
            $this->row(['title' => 'A second title', 'keywords' => '']),
        ]));

        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $first = Publication::where('title', 'An invented title')->firstOrFail();
        $this->assertSame('esports; team play; Motivation', $first->keywords);
        $this->assertSame(['esports', 'team play', 'Motivation'], $first->keywordList());
        $this->assertNull(Publication::where('title', 'A second title')->value('keywords'));
    }

    public function test_the_keywords_column_may_be_left_out(): void
    {
        $header = array_values(array_diff(self::HEADER, ['keywords']));
        $this->place($this->csv([$this->row()], $header));

        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $this->assertNull(Publication::firstOrFail()->keywords);
    }

    /** @return array<string, array{string, string}> */
    public static function wrongKeywords(): array
    {
        return [
            'comma' => ['esports, motivation', 'Row 3: comma in keywords (use semicolons)'],
            'more than twelve' => ['a1;a2;a3;a4;a5;a6;a7;a8;a9;b1;b2;b3;b4', 'Row 3: more than 12 keywords'],
            'too long' => [str_repeat('a', 61), 'Row 3: keyword longer than 60 characters'],
            'no letters' => ['fine; ...', 'Row 3: keyword without letters or digits'],
        ];
    }

    #[DataProvider('wrongKeywords')]
    public function test_each_wrong_keyword_refuses_the_file(string $keywords, string $expected): void
    {
        $this->refused($this->csv([$this->row(['title' => 'A fine first row']), $this->row(['keywords' => $keywords])]), $expected);
        $this->assertSame(0, DatabaseLog::count());
    }

    public function test_an_abstract_from_the_table_gets_source_table_and_a_date(): void
    {
        $this->place($this->csv([$this->row(['abstract' => 'An invented abstract.']), $this->row(['title' => 'Without one'])]));

        $this->importRun();

        $with = Publication::where('title', 'An invented title')->firstOrFail();
        $this->assertSame('table', $with->abstract_source);
        $this->assertTrue($with->abstract_loaded_at->equalTo(now()));
        $without = Publication::where('title', 'Without one')->firstOrFail();
        $this->assertNull($without->abstract_source);
        $this->assertNull($without->abstract_loaded_at);
    }

    public function test_an_existing_entry_gets_empty_abstract_and_keywords_filled(): void
    {
        $entry = $this->there(['doi' => '10.1234/there']);
        $this->place($this->csv([$this->row(['doi' => '10.1234/THERE', 'abstract' => 'A completed abstract.', 'keywords' => 'one; two'])]));

        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Imported 0 entries. Completed 1. Skipped 0.', $out);
        $entry->refresh();
        $this->assertSame('A completed abstract.', $entry->abstract);
        $this->assertSame('table', $entry->abstract_source);
        $this->assertNotNull($entry->abstract_loaded_at);
        $this->assertSame('one; two', $entry->keywords);
        $this->assertSame(1, Publication::count());
    }

    public function test_an_abstract_the_team_emptied_is_not_filled_again(): void
    {
        $entry = $this->there(['doi' => '10.1234/emptied', 'abstract' => null, 'abstract_source' => 'editor', 'abstract_loaded_at' => '2026-12-01 10:00:00']);
        $this->place($this->csv([$this->row(['doi' => '10.1234/emptied', 'abstract' => 'From the table.', 'keywords' => 'one'])]));

        [$trialCode, $trial] = $this->importRun(['--dry-run' => true]);
        $this->assertSame(0, $trialCode, $trial);
        $this->assertStringContainsString('(abstract 0, keywords 1)', $trial);

        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $entry->refresh();
        $this->assertNull($entry->abstract);
        $this->assertSame('editor', $entry->abstract_source);
        $this->assertSame('one', $entry->keywords);
    }

    public function test_a_filled_abstract_or_filled_keywords_are_never_overwritten(): void
    {
        $filled = $this->there(['doi' => '10.1234/one', 'abstract' => 'The team wrote this.', 'abstract_source' => 'editor', 'keywords' => 'mine']);
        $half = $this->there(['title' => 'Another title', 'doi' => '10.1234/two', 'abstract' => 'Kept as well.', 'abstract_source' => 'crossref']);
        $this->place($this->csv([
            $this->row(['doi' => '10.1234/one', 'abstract' => 'From the table.', 'keywords' => 'theirs']),
            $this->row(['title' => 'Third', 'doi' => '10.1234/two', 'abstract' => 'From the table.', 'keywords' => 'added']),
        ]));

        [, $out] = $this->importRun();

        $this->assertStringContainsString('Imported 0 entries. Completed 1. Skipped 1.', $out);
        $filled->refresh();
        $this->assertSame('The team wrote this.', $filled->abstract);
        $this->assertSame('editor', $filled->abstract_source);
        $this->assertSame('mine', $filled->keywords);
        $half->refresh();
        $this->assertSame('Kept as well.', $half->abstract);
        $this->assertSame('crossref', $half->abstract_source);
        $this->assertSame('added', $half->keywords);
    }

    public function test_completing_changes_no_other_field(): void
    {
        $entry = $this->there(['doi' => '10.1234/x', 'status' => Publication::HIDDEN, 'checked_at' => '2026-01-05 10:00:00']);
        Publication::query()->whereKey($entry->id)->toBase()->update(['updated_at' => '2026-01-06 10:00:00']);
        $before = $entry->fresh()->getAttributes();
        $this->place($this->csv([$this->row(['doi' => '10.1234/x', 'title' => 'Another title in the file', 'authors' => 'Other, O.', 'year' => '2001', 'type' => 'book', 'venue' => 'Other Press', 'topic' => 'mental-health', 'language' => 'de', 'open_access' => 'yes', 'abstract' => 'Filled.', 'keywords' => 'filled'])]));

        $this->importRun();

        $after = $entry->fresh()->getAttributes();
        $changed = array_keys(array_diff_assoc($after, $before));
        sort($changed);
        $this->assertSame(['abstract', 'abstract_loaded_at', 'abstract_source', 'keywords'], $changed);
    }

    public function test_completing_matches_by_doi_and_by_title_and_year(): void
    {
        $byDoi = $this->there(['title' => 'Quite another title', 'year' => 1999, 'doi' => '10.1234/doi']);
        $byTitle = $this->there(['title' => 'Matched by title', 'year' => 2022]);
        $this->place($this->csv([
            $this->row(['doi' => '10.1234/doi', 'keywords' => 'by doi']),
            $this->row(['title' => 'MATCHED by title!', 'keywords' => 'by title']),
        ]));

        $this->importRun();

        $this->assertSame('by doi', $byDoi->refresh()->keywords);
        $this->assertSame('by title', $byTitle->refresh()->keywords);
    }

    public function test_the_same_title_and_year_with_another_doi_completes_nothing(): void
    {
        $entry = $this->there(['title' => 'Introduction', 'doi' => '10.1234/book-one']);
        $this->place($this->csv([$this->row(['title' => 'Introduction', 'doi' => '10.1234/book-two', 'abstract' => 'Of another work.', 'keywords' => 'other'])]));

        [, $out] = $this->importRun();

        $this->assertStringContainsString('Same title and year as an entry or an earlier row, but another DOI (skipped, check by hand): rows 2', $out);
        $this->assertStringNotContainsString('Already in the database', $out);
        $this->assertStringContainsString('Imported 0 entries. Completed 0. Skipped 1.', $out);
        $this->assertNull($entry->refresh()->abstract);
        $this->assertNull($entry->keywords);
    }

    public function test_two_rows_with_one_title_and_two_dois_are_listed_for_a_check_by_hand(): void
    {
        $this->place($this->csv([
            $this->row(['title' => 'Introduction', 'doi' => '10.1234/book-one']),
            $this->row(['title' => 'Introduction', 'doi' => '10.1234/book-two']),
        ]));

        [, $out] = $this->importRun();

        $this->assertStringContainsString('but another DOI (skipped, check by hand): rows 3', $out);
        $this->assertStringNotContainsString('Twice in the file', $out);
        $this->assertStringContainsString('Imported 1 entry. Completed 0. Skipped 1.', $out);
    }

    public function test_titles_in_a_script_that_folding_drops_are_not_mixed_up(): void
    {
        $entry = $this->there(['title' => '電子競技 esports']);
        $this->place($this->csv([
            $this->row(['title' => '日本語の研究 esports', 'doi' => '', 'keywords' => 'another work']),
            $this->row(['title' => '電子競技  Esports', 'doi' => '', 'keywords' => 'the same work']),
        ]));

        [, $out] = $this->importRun();

        $this->assertStringContainsString('Imported 1 entry. Completed 1. Skipped 0.', $out);
        $this->assertSame('the same work', $entry->refresh()->keywords);
    }

    public function test_the_doi_wins_when_doi_and_title_point_to_different_entries(): void
    {
        $viaDoi = $this->there(['title' => 'Entry one', 'doi' => '10.1234/one']);
        $viaTitle = $this->there(['title' => 'Entry two', 'doi' => null]);
        $this->place($this->csv([$this->row(['title' => 'Entry two', 'doi' => '10.1234/one', 'keywords' => 'who gets it'])]));

        $this->importRun();

        $this->assertSame('who gets it', $viaDoi->refresh()->keywords);
        $this->assertNull($viaTitle->refresh()->keywords);
    }

    public function test_a_row_matching_two_entries_or_a_merged_entry_completes_nothing(): void
    {
        $a = $this->there(['title' => 'Same folded title']);
        $b = $this->there(['title' => 'same folded TITLE!']);
        $merged = $this->there(['title' => 'A merged one', 'doi' => '10.1234/merged', 'status' => Publication::MERGED]);
        $this->place($this->csv([
            $this->row(['title' => 'Same folded title', 'keywords' => 'x']),
            $this->row(['title' => 'Another', 'doi' => '10.1234/merged', 'keywords' => 'y']),
        ]));

        [, $dry] = $this->importRun(['--dry-run' => true]);
        [, $out] = $this->importRun();

        $this->assertStringContainsString('Matches more than one entry (skipped): rows 2', $dry);
        $this->assertStringContainsString('Already in the database (skipped): rows 3', $dry);
        $this->assertStringContainsString('Imported 0 entries. Completed 0. Skipped 2.', $out);
        $this->assertNull($a->refresh()->keywords);
        $this->assertNull($b->refresh()->keywords);
        $this->assertNull($merged->refresh()->keywords);
    }

    public function test_two_rows_for_one_entry_complete_it_once(): void
    {
        $entry = $this->there(['doi' => '10.1234/x']);
        $this->place($this->csv([
            $this->row(['doi' => '10.1234/x', 'keywords' => 'first']),
            $this->row(['title' => 'Other title', 'doi' => '10.1234/x', 'keywords' => 'second']),
        ]));

        [, $dry] = $this->importRun(['--dry-run' => true]);
        [, $out] = $this->importRun();

        $this->assertStringContainsString('Twice in the file (skipped): rows 3', $dry);
        $this->assertStringContainsString('Imported 0 entries. Completed 1. Skipped 1.', $out);
        $this->assertSame('first', $entry->refresh()->keywords);
    }

    public function test_the_trial_run_counts_what_would_be_completed_and_writes_nothing(): void
    {
        $one = $this->there(['doi' => '10.1234/one']);
        $two = $this->there(['title' => 'Second there', 'doi' => '10.1234/two']);
        $this->place($this->csv([
            $this->row(['doi' => '10.1234/one', 'abstract' => 'Text one.', 'keywords' => 'k1']),
            $this->row(['title' => 'Second there', 'doi' => '10.1234/two', 'keywords' => 'k2']),
            $this->row(['title' => 'Brand new']),
        ]));

        [$code, $out] = $this->importRun(['--dry-run' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Already there, to complete: 2 (abstract 1, keywords 2)', $out);
        $this->assertStringContainsString('Ready to import: 1', $out);
        $this->assertNull($one->refresh()->abstract);
        $this->assertNull($two->refresh()->keywords);
        $this->assertSame(0, DatabaseLog::count());
        $this->assertTrue($this->fileIsThere());
    }

    public function test_completing_writes_one_completed_line_with_the_count(): void
    {
        $this->there(['doi' => '10.1234/one']);
        $this->there(['title' => 'Second there', 'doi' => '10.1234/two']);
        $this->place($this->csv([
            $this->row(['doi' => '10.1234/one', 'keywords' => 'k1']),
            $this->row(['title' => 'Second there', 'doi' => '10.1234/two', 'abstract' => 'Two.']),
        ]));

        [, $out] = $this->importRun();

        $this->assertStringContainsString('Completed 2.', $out);
        $lines = DatabaseLog::where('action', DatabaseLog::COMPLETED)->get();
        $this->assertCount(1, $lines);
        $this->assertSame('2', $lines[0]->detail);
        $this->assertNull($lines[0]->actor_id);
        $this->assertSame(0, DatabaseLog::where('action', DatabaseLog::IMPORTED)->count());

        $this->place($this->csv([$this->row(['doi' => '10.1234/one', 'keywords' => 'k1'])]));
        $this->importRun();
        $this->assertSame(1, DatabaseLog::where('action', DatabaseLog::COMPLETED)->count());
    }

    public function test_an_entry_filled_since_the_trial_run_is_left_as_it_is(): void
    {
        $entry = $this->there(['doi' => '10.1234/x']);
        $this->place($this->csv([$this->row(['doi' => '10.1234/x', 'keywords' => 'from the table'])]));
        $file = PublicationImportFile::read();
        Publication::query()->whereKey($entry->id)->toBase()->update(['keywords' => 'typed meanwhile']);

        [, $out] = $this->importRun();

        $this->assertSame(1, count($file['complete']));
        $this->assertSame('typed meanwhile', $entry->refresh()->keywords);
        $this->assertStringContainsString('Completed 0.', $out);
    }

    public function test_the_output_never_holds_a_keyword_either(): void
    {
        $this->there(['title' => 'Pre-existing entry', 'doi' => '10.1234/x']);
        $file = $this->csv([$this->row(['keywords' => 'zebrafishword; another phrase']), $this->row(['title' => 'Other', 'doi' => '10.1234/x', 'keywords' => 'quokkaword'])]);
        $this->place($file);
        [, $trial] = $this->importRun(['--dry-run' => true]);
        [, $real] = $this->importRun();

        foreach ([$trial, $real] as $out) {
            foreach (['zebrafishword', 'another phrase', 'quokkaword'] as $word) {
                $this->assertStringNotContainsString($word, $out);
            }
        }
        $this->assertStringContainsString('New entries with keywords: 1', $trial);
        // The numbers of the entries that are completed stand in both runs (R1-95).
        foreach ([$trial, $real] as $out) {
            $this->assertStringContainsString('Already there, to complete: 1 (abstract 0, keywords 1)', $out);
        }
    }

    // That the search finds keywords is tested in PublicationKeywordsTest, which commits its rows: MySQL's
    // full-text index does not see rows of the open transaction this class runs in.
    public function test_imported_keywords_are_stored_but_not_listed(): void
    {
        $this->place($this->csv([$this->row(['keywords' => 'zebrafishword; other'])]));
        $this->importRun();

        $this->assertSame('zebrafishword; other', Publication::query()->value('keywords'));
        $this->get('/database')->assertOk()->assertSee('An invented title')->assertDontSee('zebrafishword');
    }

    public function test_a_file_over_ten_megabytes_is_refused(): void
    {
        $this->place(str_repeat('a', 10 * 1024 * 1024 + 1));

        [$code, $out] = $this->importRun();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('The file is larger than 10 MB. Nothing was imported.', $out);
        $this->assertTrue($this->fileIsThere());
    }

    public function test_the_other_imports_still_name_two_megabytes(): void
    {
        $this->assertSame(2 * 1024 * 1024, StrictCsv::MAX_BYTES);
    }

    public function test_a_file_that_is_not_utf8_is_refused(): void
    {
        $this->place($this->csv([$this->row()])."\xFF\xFE");

        [$code, $out] = $this->importRun();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('not saved as UTF-8', $out);
    }

    public function test_too_many_rows_refuse_the_file(): void
    {
        $this->place($this->csv(array_fill(0, 5001, $this->row())));

        [$code, $out] = $this->importRun();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('The file has more than 5000 rows. Nothing was imported.', $out);
    }

    public function test_a_row_with_too_many_cells_cannot_be_read(): void
    {
        $this->place($this->csv([$this->row()])."a,b,c,d,e,f,g,h,i,j,k,l,m\n");

        [, $out] = $this->importRun();

        $this->assertStringContainsString('Row 3: cannot be read', $out);
    }

    /** R1-92 */
    public function test_an_import_needs_the_trial_run_of_the_same_file(): void
    {
        $shown = $this->csv([$this->row(['title' => 'The first invented title']), $this->row(['title' => 'The second invented title', 'doi' => ''])]);
        $this->place($shown);
        $this->assertSame(0, $this->importRun(['--dry-run' => true])[0]);
        $this->place($this->csv([$this->row(['title' => 'Another invented title'])]));
        [$code, $out] = $this->importRun(['--dry-run' => false]);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('There is no green trial run for exactly this file. This run changed nothing, and the file stays on the server.', $out);
        $this->assertSame(0, Publication::count());
        $this->assertTrue($this->fileIsThere());

        $this->place($shown);
        $this->assertSame(0, $this->importRun(['--dry-run' => false])[0]);
        $this->assertSame(2, Publication::count());
    }

    /** R1-93: the title of an entry is corrected after the trial run. The row would bring the old version back, or land in another entry. */
    #[DataProvider('correctedEntries')]
    public function test_a_corrected_entry_after_the_trial_run_stops_the_import(int $entries, string $shown): void
    {
        $all = [];
        for ($i = 0; $i < $entries; $i++) {
            $all[] = Publication::factory()->create(['title' => 'An invented title', 'year' => 2022, 'doi' => null, 'abstract' => null, 'keywords' => null]);
        }
        $this->place($this->csv([$this->row(['abstract' => 'An invented abstract.'])]));
        [$code, $out] = $this->importRun(['--dry-run' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString($shown, $out);
        $all[0]->forceFill(['title' => 'A corrected title'])->save();

        [$code, $out] = $this->importRun(['--dry-run' => false]);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('Since the trial run, something changed on the platform for the rows of this file. This run changed nothing, and the file stays on the server.', $out);
        $this->assertSame([$entries, 0], [Publication::count(), Publication::query()->whereNotNull('abstract')->count()]);
        $this->assertTrue($this->fileIsThere());
    }

    /** @return array<string, array{int, string}> */
    public static function correctedEntries(): array
    {
        return ['the only entry' => [1, 'Already there, to complete: 1'], 'one of two entries' => [2, 'Matches more than one entry (skipped): rows 2']];
    }

    /** What the team fills in after the trial run is kept, and it needs no new one. */
    public function test_an_entry_filled_after_the_trial_run_does_not_stop_the_import(): void
    {
        $entry = Publication::factory()->create(['title' => 'An invented title', 'year' => 2022, 'doi' => null, 'abstract' => null, 'keywords' => null]);
        $this->place($this->csv([$this->row(['abstract' => 'An invented abstract.']), $this->row(['title' => 'Another invented title'])]));
        $this->assertSame(0, $this->importRun(['--dry-run' => true])[0]);
        $entry->forceFill(['abstract' => 'Written by the team.'])->save();
        [$code, $out] = $this->importRun(['--dry-run' => false]);
        $this->assertSame(0, $code, $out);
        $this->assertSame('Written by the team.', $entry->fresh()->abstract);
        $this->assertSame(2, Publication::count());
    }

    /** The team corrects the DOI after the command has read the file and before it writes (R1-94). */
    public function test_a_doi_changed_after_reading_blocks_completion(): void
    {
        $entry = $this->there(['title' => 'Introduction', 'doi' => '10.1234/one']);
        $this->place($this->csv([$this->row([
            'title' => 'Introduction', 'doi' => '10.1234/one',
            'abstract' => 'Invented text about work one.', 'keywords' => 'one',
        ])]));
        [$trial, $out] = $this->importRun(['--dry-run' => true]);
        $this->assertSame(0, $trial, $out);
        $this->assertStringContainsString('Already there, to complete: 1', $out);
        $changed = false;
        Event::listen(
            TransactionBeginning::class,
            function () use (&$changed, $entry) {
                if (! $changed) {
                    $changed = true;
                    DB::table('publications')->where('id', $entry->id)
                        ->update(['doi' => '10.1234/two']);
                }
            }
        );

        [$code, $out] = $this->importRun(['--dry-run' => false]);
        $this->assertTrue($changed);
        $this->assertNull($entry->fresh()->abstract, $out);
        $this->assertNull($entry->fresh()->keywords, $out);
        $this->assertSame(1, $code, $out);
        $this->assertTrue($this->fileIsThere());
    }

    /** @param  array<string, mixed>  $correction */
    #[DataProvider('correctionsWhileTheImportStarts')]
    public function test_an_entry_corrected_after_reading_gets_nothing_from_the_old_row(array $correction): void
    {
        $entry = $this->there();
        $this->place($this->csv([$this->row(['doi' => '10.1234/one', 'abstract' => 'Invented text about work one.', 'keywords' => 'one'])]));
        $this->assertSame(0, $this->importRun(['--dry-run' => true])[0]);
        $changed = false;
        Event::listen(TransactionBeginning::class, function () use (&$changed, $entry, $correction): void {
            if (! $changed) {
                $changed = true;
                DB::table('publications')->where('id', $entry->id)->update($correction);
            }
        });

        [$code, $out] = $this->importRun(['--dry-run' => false]);
        $this->assertTrue($changed);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('Since the trial run, something changed on the platform', $out);
        $this->assertSame([null, null, 1], [$entry->fresh()->abstract, $entry->fresh()->keywords, Publication::count()]);
        $this->assertTrue($this->fileIsThere());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function correctionsWhileTheImportStarts(): array
    {
        return ['the title' => [['title' => 'A corrected title']], 'the year' => [['year' => 2021]], 'another DOI' => [['doi' => '10.1234/two']]];
    }

    public function test_the_import_locks_the_entries_to_complete_before_it_looks_at_them(): void
    {
        $this->there();
        $this->place($this->csv([$this->row(['abstract' => 'Some invented abstract text.'])]));
        $this->assertSame(0, $this->importRun(['--dry-run' => true])[0]);

        $this->assertLocksFirst(['publications'], function (): void {
            $this->assertSame(0, $this->importRun(['--dry-run' => false])[0]);
        });
    }
}
