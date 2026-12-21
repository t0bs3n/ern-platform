<?php

namespace Tests\Feature\Console;

use App\Database\PublicationImportFile;
use App\Members\StrictCsv;
use App\Models\DatabaseLog;
use App\Models\Publication;
use App\Search\PublicationQuery;
use App\Search\PublicationSearch;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * R2-06: ern:import-publications. Built and tested with invented files only (tests/fixtures/publications-import.csv).
 * The output holds counts, row numbers and fixed words: the tests check it against the cells of the file.
 */
class ImportPublicationsTest extends TestCase
{
    use RefreshDatabase;

    private const HEADER = ['title', 'authors', 'year', 'type', 'venue', 'doi', 'url', 'language', 'topic', 'open_access', 'abstract'];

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
            'open_access' => '', 'abstract' => '',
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
        $this->assertStringContainsString('Imported 18 entries. Skipped 2. The file was deleted from the server. Next: the database team sorts the topics under Database, Entries.', $out);
        $this->assertSame(18, Publication::count());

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
        $this->assertSame('Psychology', Publication::where('title', 'An invented study of the mind')->value('topic'));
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

    public function test_a_second_run_imports_nothing_and_changes_nothing(): void
    {
        $this->place($this->fixture());
        $this->importRun();
        Publication::query()->update(['summary' => 'Edited by the team.']);
        $this->place($this->fixture());

        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Imported 0 entries. Skipped 20.', $out);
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
            'unknown type' => [['type' => 'blog'], 'type not one of the seven'],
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
            'unknown topic' => [['topic' => 'Cooking'], 'topic not one of the six'],
            'topic in other capitals' => [['topic' => 'psychology'], 'topic not one of the six'],
            'open access maybe' => [['open_access' => 'maybe'], 'open access not yes, no or empty'],
            'abstract too long' => [['abstract' => str_repeat('a', 10001)], 'abstract too long'],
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
        $this->assertStringContainsString('Row 3: type not one of the seven', $out);
        $this->assertStringContainsString('Fix the rows above in the spreadsheet, place the file again and start with a trial run.', $out);
        $this->assertSame(0, Publication::count());
        $this->assertTrue($this->fileIsThere());
    }

    public function test_an_unknown_column_refuses_the_file_by_its_number(): void
    {
        $header = [...self::HEADER, 'description'];
        $this->refused($this->csv([$this->row(['description' => 'Text'])], $header), 'The file has a column the import does not know (column 12). Remove it and try again. Nothing was imported.');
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
        $this->assertStringContainsString('By type: Journal article 10, Book 1, Book chapter 1, Report 2, Conference paper 1, Thesis 2, Working paper 1', $out);
        $this->assertStringContainsString('With an abstract: 2', $out);
        $this->assertStringContainsString('Problems: 0', $out);
        $this->assertSame(0, Publication::count());
        $this->assertSame(0, DatabaseLog::count());
        $this->assertTrue($this->fileIsThere());
    }

    public function test_the_output_never_holds_a_title_a_name_a_doi_or_an_abstract(): void
    {
        $this->place($this->fixture().$this->csv([$this->row(['title' => 'Secretive invented title', 'authors' => 'Hidden, Q.', 'year' => '22', 'doi' => '10.9999/secret', 'abstract' => 'Secret abstract words'])], null, ','));
        // The second header row is a row of its own: it has no valid year, so the file is refused and the output is the report.
        [, $trial] = $this->importRun(['--dry-run' => true]);
        [, $real] = $this->importRun();
        $this->place($this->fixture());
        [, $good] = $this->importRun();

        foreach ([$trial, $real, $good] as $out) {
            foreach (['Secretive', 'Hidden', 'secret', 'invented', 'Example', 'Sample', 'Doctoral', 'Federation', 'example.org', '10.1234'] as $cell) {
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
        $this->place($this->csv([$this->row()])."a,b,c,d,e,f,g,h,i,j,k,l\n");

        [, $out] = $this->importRun();

        $this->assertStringContainsString('Row 3: cannot be read', $out);
    }
}
