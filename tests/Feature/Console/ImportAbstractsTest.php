<?php

namespace Tests\Feature\Console;

use App\Conference\AbstractImportFile;
use App\Conference\ImportPlaces;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceRoom;
use App\Models\ConferenceSession;
use App\Models\ConferenceSlot;
use App\Models\ContentLog;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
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
 * R4-08: ern:import-abstracts. Built and tested with invented files only (tests/fixtures/abstracts-import.csv).
 * The output holds counts, row numbers and fixed words: the tests check it against the cells of the file.
 */
class ImportAbstractsTest extends TestCase
{
    use HadATrialRun, RefreshDatabase, WatchesLocks;

    private const HEADER = ['ID', 'Conference', 'Status', 'Title', 'Format', 'Authors (byline)', 'Abstract', 'Keywords', 'References', 'Page', 'Session details'];

    private const TWO = 'Alex Example, Sample Institute (example), Germany; Sam Sample, Example University (example), Norway';

    private Conference $conference;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->env('production');
        $this->conference = Conference::factory()->create(['slug' => 'ernc27', 'name' => 'ERNC27',
            'start_date' => '2027-10-29', 'end_date' => '2027-10-31', 'timezone' => 'Europe/Berlin']);
    }

    private function env(string $env): void
    {
        $this->app['env'] = $env;
        config(['app.env' => $env]);
    }

    private function fixture(): string
    {
        return File::get(base_path('tests/fixtures/abstracts-import.csv'));
    }

    private function place(string $content): void
    {
        Storage::disk('local')->put(AbstractImportFile::PATH, $content);
    }

    private function fileIsThere(): bool
    {
        return Storage::disk('local')->exists(AbstractImportFile::PATH);
    }

    /**
     * One valid row with changes, keyed by the export's column names.
     *
     * @param  array<string, string>  $change
     * @return array<string, string>
     */
    private function row(array $change = []): array
    {
        return array_merge([
            'ID' => 'ERNC27-001', 'Conference' => 'ERNC27', 'Status' => 'Accepted', 'Title' => 'An invented title', 'Format' => 'Talk',
            'Authors (byline)' => self::TWO, 'Abstract' => 'Introduction: Invented text.', 'Keywords' => '', 'References' => '', 'Page' => '', 'Session details' => '',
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
    private function importRun(array $options = [], string $short = 'ernc27'): array
    {
        if ($options === []) {
            $this->trialConference = $short;
            $this->hadATrialRun(AbstractImportFile::PATH);
        }
        $code = Artisan::call('ern:import-abstracts', ['conference' => $short] + $options);

        return [$code, Artisan::output()];
    }

    /** Several rows with their own IDs. @param  list<array<string, string>>  $changes */
    private function many(array $changes): string
    {
        $rows = [];
        foreach ($changes as $i => $change) {
            $rows[] = $this->row($change + ['ID' => 'ERNC27-'.str_pad((string) ($i + 1), 3, '0', STR_PAD_LEFT)]);
        }

        return $this->csv($rows);
    }

    private function refused(string $content, string $expected): void
    {
        $this->place($content);
        [$code, $out] = $this->importRun();
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString($expected, $out);
        $this->assertStringContainsString('Nothing was imported.', $out);
        $this->assertSame(0, ConferenceAbstract::count());
        $this->assertTrue($this->fileIsThere());
    }

    public function test_the_import_refuses_outside_the_live_site_also_as_a_trial_run(): void
    {
        $this->place($this->fixture());
        foreach (['local', 'testing', 'staging'] as $env) {
            $this->env($env);
            foreach ([[], ['--dry-run' => true]] as $options) {
                [$code, $out] = $this->importRun($options);
                $this->assertSame(1, $code, $env);
                $this->assertStringContainsString('This command runs on the live site only. Real member data never goes to staging.', $out);
            }
        }
        $this->assertSame(0, ConferenceAbstract::count());
        $this->assertSame(0, ContentLog::count());
        $this->assertTrue($this->fileIsThere());
    }

    public function test_env_production_on_the_command_line_does_not_get_past_the_settings_file(): void
    {
        $this->place($this->fixture());
        $this->env('staging');

        $this->artisan('ern:import-abstracts', ['conference' => 'ernc27', '--env' => 'production'])
            ->expectsOutputToContain('This command runs on the live site only.')
            ->assertExitCode(1);
        $this->assertSame(0, ConferenceAbstract::count());
    }

    public function test_a_bad_short_name_and_an_unknown_conference_are_refused(): void
    {
        $this->place($this->fixture());
        foreach (['ERNC27', 'x', 'a;b', 'ernc 27', str_repeat('a', 21)] as $bad) {
            [$code, $out] = $this->importRun([], $bad);
            $this->assertSame(1, $code, $bad);
            $this->assertStringContainsString("Type the conference's short name in small letters, like ernc27.", $out);
        }

        [$code, $out] = $this->importRun([], 'ernc99');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('There is no conference with this short name. Nothing was imported.', $out);
        $this->assertSame(0, ConferenceAbstract::count());
        $this->assertTrue($this->fileIsThere());
    }

    public function test_the_invented_file_imports_drafts_with_format_page_and_positions(): void
    {
        $this->place($this->fixture());

        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Imported 5 abstracts as drafts. Skipped 0 already imported. Placed in the program: 1 talk, 1 new room, 1 new session. The file was deleted from the server. Next: the conference team checks the drafts under Conference, Abstracts, and publishes them.', $out);
        $all = ConferenceAbstract::query()->inBookOrder()->get();
        $this->assertCount(5, $all);
        $this->assertSame(['ERNC27-001', 'ERNC27-002', 'ERNC27-003', 'ERNC27-004', 'ERNC27-005'], $all->pluck('ref')->all());
        $this->assertSame([1, 2, 3, 4, 5], $all->pluck('position')->all());
        $this->assertSame(['talk', 'poster', 'online', 'panel', 'workshop'], $all->pluck('format')->all());
        $this->assertSame([12, null, null, null, null], $all->pluck('book_page')->all());
        $this->assertSame([ConferenceAbstract::DRAFT], $all->pluck('status')->unique()->values()->all());
        $this->assertSame([$this->conference->id], $all->pluck('conference_id')->unique()->values()->all());

        $first = $all[0];
        $this->assertSame('A study of invented players', $first->title);
        $this->assertSame('Alex Example, Sample Institute (example), Germany and Sam Sample, Example University (example), Norway', $first->byline);
        $this->assertSame(['Alex Example', 'Sam Sample'], $first->authors);
        $this->assertSame(['fictional play', 'sample data', 'test cases'], $first->keywords);
        $this->assertCount(2, $first->references);
        $this->assertSame(['Introduction', 'Method', 'Results'], array_column($first->sections, 'heading'));
        $this->assertSame('Nothing real was found.', $first->sections[2]['text']);

        $this->assertSame('', $all[1]->sections[0]['heading']);
        $this->assertSame(['Alex Example', 'Sam Sample', 'Kim Instance'], $all[2]->authors);
        $this->assertSame(['Pat Placeholder', 'Robin Specimen', 'Jo Dummy'], $all[3]->authors);
        $this->assertSame("Who invents the invented topics?\n\nThe panel will talk about it.", $all[3]->sections[0]['text']);
    }

    public function test_imported_drafts_are_not_on_public_pages(): void
    {
        $this->place($this->fixture());
        $this->importRun();

        $this->assertSame(0, ConferenceAbstract::public()->count());
        $first = ConferenceAbstract::query()->inBookOrder()->first();
        $this->get(route('conferences.abstract', ['slug' => 'ernc27', 'id' => $first->id]))->assertNotFound();
    }

    public function test_a_trial_run_writes_nothing_and_keeps_the_file(): void
    {
        $this->place($this->fixture());

        [$code, $out] = $this->importRun(['--dry-run' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString("Trial run: nothing was written.\nRows read: 5\nReady to import: 5\n", $out);
        $this->assertStringContainsString('To place in the program: 1 talk, 1 new room, 1 new session', $out);
        $this->assertSame([0, 0, 0], [ConferenceSession::count(), ConferenceRoom::count(), ConferenceSlot::count()]);
        $this->assertStringContainsString('Notes: 0', $out);
        $this->assertStringContainsString('Problems: 0', $out);
        $this->assertSame(0, ConferenceAbstract::count());
        $this->assertSame(0, ContentLog::count());
        $this->assertTrue($this->fileIsThere());
    }

    public function test_draft_upcoming_and_past_conferences_are_all_allowed(): void
    {
        foreach ([Conference::DRAFT, Conference::UPCOMING, Conference::PAST] as $i => $status) {
            $conference = Conference::factory()->create(['slug' => 'exc'.$i, 'status' => $status]);
            $this->place($this->csv([$this->row(['ID' => 'EXC'.$i.'-001', 'Conference' => 'EXC'.$i])]));

            [$code, $out] = $this->importRun([], 'exc'.$i);

            $this->assertSame(0, $code, $out);
            $this->assertSame(1, $conference->abstracts()->count());
        }
    }

    public function test_the_file_is_deleted_after_an_import_also_when_every_row_was_skipped(): void
    {
        $this->place($this->fixture());
        $this->importRun();
        $this->place($this->fixture());

        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Imported 0 abstracts as drafts. Skipped 5 already imported.', $out);
        $this->assertFalse($this->fileIsThere());
        $this->assertSame(1, ContentLog::where('kind', 'conference')->where('action', 'imported')->count(), 'no second line when nothing was made');
    }

    public function test_an_unknown_column_refuses_the_file_by_number_and_never_shows_its_text(): void
    {
        $header = [...self::HEADER, 'Secret Mail Column'];
        $content = $this->csv([$this->row(['Secret Mail Column' => 'someone@example.test'])], $header);
        $this->place($content);

        [$code, $out] = $this->importRun();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('The file has a column the import does not know (column 12). Remove it and try again.', $out);
        $this->assertStringNotContainsString('Secret', $out);
        $this->assertStringNotContainsString('someone@example.test', $out);
        $this->assertSame(0, ConferenceAbstract::count());
        $this->assertTrue($this->fileIsThere());
    }

    /** @return array<string, array{string}> */
    public static function deleteListColumns(): array
    {
        $names = ['Open to other format', 'Strand', 'Topics', 'Cannot present', 'Affiliations', 'Presenting', 'Corresponding',
            'Corresponding e-mail', 'All e-mails', 'Countries', 'Words', 'Submitted', 'Notes', 'Type'];

        return array_combine($names, array_map(fn ($n) => [$n], $names));
    }

    #[DataProvider('deleteListColumns')]
    public function test_each_column_of_the_delete_list_refuses_the_whole_file(string $column): void
    {
        $this->place($this->csv([$this->row([$column => 'invented'])], [...self::HEADER, $column]));

        [$code, $out] = $this->importRun(['--dry-run' => true]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('The file has a column the import does not know (column 12). Remove it and try again.', $out);
        $this->assertStringNotContainsString('Rows read', $out);
        $this->assertStringNotContainsString($column, $out);
    }

    public function test_the_header_may_use_capitals_brackets_and_hyphens(): void
    {
        $row = $this->row();
        $this->place($this->csv([['id' => $row['ID'], 'STATUS' => 'Accepted', ' TITLE ' => $row['Title'], 'Format' => 'Talk', 'AUTHORS (BYLINE)' => $row['Authors (byline)'], 'Abstract' => $row['Abstract']]],
            ['id', 'STATUS', ' TITLE ', 'Format', 'AUTHORS (BYLINE)', 'Abstract']));

        [$code, $out] = $this->importRun(['--dry-run' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Ready to import: 1', $out);

        $this->place($this->csv([['Authors-(byline)' => $row['Authors (byline)'], 'ID' => $row['ID'], 'status' => 'Accepted', 'Title' => $row['Title'], 'Format' => 'Talk', 'Abstract' => $row['Abstract']]],
            ['Authors-(byline)', 'ID', 'status', 'Title', 'Format', 'Abstract']));
        [$code, $out] = $this->importRun(['--dry-run' => true]);
        $this->assertSame(0, $code, $out);
    }

    public function test_missing_required_columns_and_doubled_names_are_refused(): void
    {
        $expected = 'The first row must name the columns ID, Status, Title, Format, Authors (byline) and Abstract (docs/DEPLOY.md). Nothing was imported.';
        foreach (['ID', 'Status', 'Title', 'Format', 'Authors (byline)', 'Abstract'] as $missing) {
            $header = array_values(array_diff(self::HEADER, [$missing]));
            $this->refused($this->csv([$this->row()], $header), $expected);
        }
        $this->refused($this->csv([$this->row()], [...self::HEADER, 'title']), $expected);
    }

    public function test_one_row_that_is_not_accepted_stops_the_whole_file(): void
    {
        $this->place($this->many([[], ['Status' => 'Rejected'], []]));

        [$code, $out] = $this->importRun();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Row 3: status not Accepted', $out);
        $this->assertStringNotContainsString('Row 2', $out);
        $this->assertStringContainsString('Problems: 1', $out);
        $this->assertStringContainsString('Fix the rows above in the spreadsheet, place the file again and start with a trial run.', $out);
        $this->assertSame(0, ConferenceAbstract::count());
        $this->assertTrue($this->fileIsThere());
    }

    public function test_the_status_column_is_required_and_an_empty_status_cell_fails(): void
    {
        // Decided by Tobi on 21 December 2026: without the column a rejected abstract could come in unchecked.
        $header = array_values(array_diff(self::HEADER, ['Status']));
        $this->refused($this->csv([$this->row()], $header), 'The first row must name the columns ID, Status, Title, Format, Authors (byline) and Abstract (docs/DEPLOY.md). Nothing was imported.');

        $this->place($this->many([['Status' => ''], ['Status' => ' accepted ']]));
        [$code, $out] = $this->importRun(['--dry-run' => true]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Row 2: status not Accepted', $out);
        $this->assertStringNotContainsString('Row 3', $out);
        $this->assertSame(0, ConferenceAbstract::count());
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function brokenRows(): array
    {
        return [
            'id missing' => [['ID' => ''], 'ID missing'],
            'id shape' => [['ID' => 'ERNC27_12'], 'ID not in the form ERNC27-012'],
            'id letters' => [['ID' => 'ERNC27-ab'], 'ID not in the form ERNC27-012'],
            'id other conference' => [['ID' => 'ERNC26-012'], 'ID of another conference'],
            'conference column' => [['Conference' => 'ERNC26'], 'conference not the one imported into'],
            'conference empty' => [['Conference' => ''], 'conference not the one imported into'],
            'title missing' => [['Title' => ''], 'title missing'],
            'title long' => [['Title' => 'a title '.str_repeat('x', 400)], 'title too long'],
            'format missing' => [['Format' => ''], 'format missing'],
            'format unknown' => [['Format' => 'Lecture'], 'format not one of the five'],
            'authors missing' => [['Authors (byline)' => ''], 'authors missing'],
            'authors only separators' => [['Authors (byline)' => ' ; ; '], 'authors missing'],
            'authors long' => [['Authors (byline)' => str_repeat('A, B, C; ', 130)], 'authors too long'],
            'author name missing' => [['Authors (byline)' => 'Alex Example, Inst (example), Germany; , Inst (example), Norway'], 'author name missing'],
            'author name long' => [['Authors (byline)' => str_repeat('n', 121).', Inst (example), Germany; Sam Sample, Inst (example), Norway'], 'author name too long'],
            'more than 30 authors' => [['Authors (byline)' => implode('; ', array_map(fn ($i) => 'Name '.$i.', Inst (example), Spain', range(1, 31)))], 'more than 30 authors'],
            'abstract missing' => [['Abstract' => ''], 'abstract missing'],
            'abstract only a heading' => [['Abstract' => 'Introduction:'], 'abstract missing'],
            'sections' => [['Abstract' => implode("\n", array_map(fn ($i) => 'Part '.$i.': text', range(1, 11)))], 'more than 10 sections'],
            'section long' => [['Abstract' => 'Introduction: '.str_repeat('x', 6001)], 'section too long'],
            'keywords' => [['Keywords' => implode(', ', array_map(fn ($i) => 'word'.$i, range(1, 11)))], 'more than 10 keywords'],
            'keyword long' => [['Keywords' => str_repeat('k', 61)], 'keyword too long'],
            'references' => [['References' => implode("\n", array_map(fn ($i) => 'Ref '.$i, range(1, 81)))], 'more than 80 references'],
            'reference long' => [['References' => str_repeat('r', 1001)], 'reference too long'],
            'page zero' => [['Page' => '0'], 'page not a whole number from 1 to 2000'],
            'page high' => [['Page' => '2001'], 'page not a whole number from 1 to 2000'],
            'page text' => [['Page' => '12a'], 'page not a whole number from 1 to 2000'],
            'page decimal' => [['Page' => '1.5'], 'page not a whole number from 1 to 2000'],
            'place free text' => [['Session details' => 'Room 1, Monday'], ImportPlaces::FORM],
            'place without room' => [['Session details' => 'Session 1; 2027-10-29; 09:00-09:20'], ImportPlaces::FORM],
            'place empty room' => [['Session details' => 'Session 1; 2027-10-29; 09:00-09:20; '], ImportPlaces::FORM],
            'place without session' => [['Session details' => '; 2027-10-29; 09:00-09:20; Room 1'], ImportPlaces::FORM],
            'place without end' => [['Session details' => 'Session 1; 2027-10-29; 09:00; Room 1'], ImportPlaces::FORM],
            'place German date' => [['Session details' => 'Session 1; 29.10.2027; 09:00-09:20; Room 1'], ImportPlaces::FORM],
            'place no such day' => [['Session details' => 'Session 1; 2027-10-32; 09:00-09:20; Room 1'], 'session day does not exist'],
            'place wrong year' => [['Session details' => 'Session 1; 2026-10-29; 09:00-09:20; Room 1'], 'session day not near the conference'],
            'place eight days before' => [['Session details' => 'Session 1; 2027-10-21; 09:00-09:20; Room 1'], 'session day not near the conference'],
            'place no such time' => [['Session details' => 'Session 1; 2027-10-29; 09:00-24:10; Room 1'], ImportPlaces::FORM],
            'place no such minute' => [['Session details' => 'Session 1; 2027-10-29; 09:00-09:70; Room 1'], ImportPlaces::FORM],
            'place other digits' => [['Session details' => "Session 1; 2027-10-29; 0\u{0669}:00-09:20; Room 1"], ImportPlaces::FORM],
            'place eight days after' => [['Session details' => 'Session 1; 2027-11-08; 09:00-09:20; Room 1'], 'session day not near the conference'],
            'place ends first' => [['Session details' => 'Session 1; 2027-10-29; 09:20-09:20; Room 1'], 'session end not after its start'],
            'place long session' => [['Session details' => str_repeat('s', 121).'; 2027-10-29; 09:00-09:20; Room 1'], 'session name too long'],
            'place long room' => [['Session details' => 'Session 1; 2027-10-29; 09:00-09:20; '.str_repeat('r', 81)], 'room name too long'],
            'control character' => [['Title' => "Bad\x01title"], 'control character in a field'],
        ];
    }

    /** @param  array<string, string>  $change */
    #[DataProvider('brokenRows')]
    public function test_a_broken_row_is_reported_by_number_and_word(array $change, string $word): void
    {
        $this->place($this->many([[], $change]));

        [$code, $out] = $this->importRun();

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString("Row 3: $word\n", $out);
        $this->assertStringContainsString('Problems: 1', $out);
        $this->assertSame(0, ConferenceAbstract::count());
        $this->assertTrue($this->fileIsThere());
    }

    public function test_the_same_id_twice_is_reported_for_both_rows_in_any_case(): void
    {
        $this->place($this->csv([$this->row(), $this->row(['ID' => 'ERNC27-002']), $this->row(['ID' => 'ernc27-001', 'Title' => 'Another invented title'])]));

        [$code, $out] = $this->importRun();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Row 2: same ID as row 4', $out);
        $this->assertStringContainsString('Row 4: same ID as row 2', $out);
        $this->assertStringNotContainsString('Row 3', $out);
        $this->assertSame(0, ConferenceAbstract::count());
    }

    public function test_each_of_the_five_formats_is_mapped_in_any_case(): void
    {
        $this->place($this->many([['Format' => 'TALK'], ['Format' => 'online talk'], ['Format' => 'Poster'], ['Format' => ' Panel '], ['Format' => 'workshop']]));

        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $this->assertSame(['talk', 'online', 'poster', 'panel', 'workshop'], ConferenceAbstract::query()->inBookOrder()->pluck('format')->all());
    }

    public function test_a_second_file_skips_existing_refs_keeps_team_edits_and_adds_new_ones(): void
    {
        $this->place($this->many([['Title' => 'First invented title'], ['Title' => 'Second invented title']]));
        $this->importRun();
        $edited = ConferenceAbstract::where('ref', 'ERNC27-001')->sole();
        $edited->forceFill(['title' => 'Corrected by the team', 'status' => ConferenceAbstract::PUBLISHED])->save();

        // The whole accepted list again: ids 1 and 2 are known (one in another case), 3 is new.
        $this->place($this->csv([
            $this->row(['ID' => 'ernc27-001', 'Title' => 'Changed in the file']),
            $this->row(['ID' => 'ERNC27-002', 'Title' => 'Changed again']),
            $this->row(['ID' => 'ERNC27-003', 'Title' => 'A new invented title']),
        ]));
        [$trial, $out] = $this->importRun(['--dry-run' => true]);
        $this->assertSame(0, $trial);
        $this->assertStringContainsString('Already imported (skipped): rows 2, 3', $out);
        $this->assertStringContainsString('Ready to import: 1', $out);

        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Imported 1 abstract as a draft. Skipped 2 already imported.', $out);
        $this->assertSame(3, ConferenceAbstract::count());
        $this->assertSame('Corrected by the team', $edited->fresh()->title);
        $this->assertSame(ConferenceAbstract::PUBLISHED, $edited->fresh()->status);
        $this->assertSame('Second invented title', ConferenceAbstract::where('ref', 'ERNC27-002')->value('title'));
        $new = ConferenceAbstract::where('ref', 'ERNC27-003')->sole();
        $this->assertSame(3, $new->position);
        $this->assertSame(ConferenceAbstract::DRAFT, $new->status);
    }

    public function test_the_same_ref_in_another_conference_is_not_a_clash(): void
    {
        $other = Conference::factory()->create(['slug' => 'ernc26']);
        $abstract = new ConferenceAbstract;
        $abstract->conference()->associate($other);
        $abstract->fill(['ref' => 'ERNC27-001', 'position' => 1, 'title' => 'Elsewhere', 'byline' => 'A', 'format' => 'talk'])->save();
        $this->place($this->many([[]]));

        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $this->assertSame(1, $this->conference->abstracts()->count());
    }

    /** @return array<string, array{string, string, list<string>}> */
    public static function bylines(): array
    {
        return [
            'one author' => ['Alex Example, Sample Institute (example), Germany;', 'Alex Example, Sample Institute (example), Germany', ['Alex Example']],
            'two authors' => [self::TWO, 'Alex Example, Sample Institute (example), Germany and Sam Sample, Example University (example), Norway', ['Alex Example', 'Sam Sample']],
            'three authors' => [
                'A One, Inst One (example), Spain; B Two, Inst, Two and Three (example), Italy; C Three, Inst Three (example), Austria',
                'A One, Inst One (example), Spain, B Two, Inst, Two and Three (example), Italy and C Three, Inst Three (example), Austria',
                ['A One', 'B Two', 'C Three'],
            ],
        ];
    }

    /** @param  list<string>  $names */
    #[DataProvider('bylines')]
    public function test_a_byline_with_semicolons_is_rebuilt_and_gives_the_names(string $cell, string $printed, array $names): void
    {
        $this->place($this->many([['Authors (byline)' => $cell]]));

        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Notes: 0', $out);
        $abstract = ConferenceAbstract::sole();
        $this->assertSame($printed, $abstract->byline);
        $this->assertSame($names, $abstract->authors);
    }

    public function test_a_byline_without_semicolons_in_threes_gives_the_names(): void
    {
        $cell = 'Alex Example, Sample Institute (example), Germany, Sam Sample, Example University (example), Norway and Kim Instance, Test College (example), Spain';
        $this->place($this->many([['Authors (byline)' => $cell]]));

        $this->importRun();

        $abstract = ConferenceAbstract::sole();
        $this->assertSame($cell, $abstract->byline);
        $this->assertSame(['Alex Example', 'Sam Sample', 'Kim Instance'], $abstract->authors);
    }

    public function test_a_byline_that_does_not_come_in_threes_keeps_the_line_and_makes_a_note(): void
    {
        $cell = 'Alex Example, Institute of Games, Sports and Play (example), Germany';
        $this->place($this->many([[], ['Authors (byline)' => $cell]]));

        [$trial, $out] = $this->importRun(['--dry-run' => true]);
        $this->assertSame(0, $trial, $out);
        $this->assertStringContainsString("Notes: 1\nRow 3: author names not found, add them in the editor\nProblems: 0", $out);

        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $abstract = ConferenceAbstract::where('ref', 'ERNC27-002')->sole();
        $this->assertSame($cell, $abstract->byline);
        $this->assertSame([], $abstract->authors);
        $this->assertFalse($this->fileIsThere());
    }

    public function test_sections_split_at_headings_and_keep_text_before_the_first_one(): void
    {
        $abstract = "Some words before any heading.\nIntroduction: First part.\nMore of the first part.\n\nMethod:\nOn its own line.\nAnd a second line.\nThis sentence has many words in front of it: not a heading.\nSee: the note";
        $this->place($this->many([['Abstract' => $abstract]]));

        $this->importRun();

        $sections = ConferenceAbstract::sole()->sections;
        $this->assertSame(['', 'Introduction', 'Method', 'See'], array_column($sections, 'heading'));
        $this->assertSame('Some words before any heading.', $sections[0]['text']);
        $this->assertSame("First part.\n\nMore of the first part.", $sections[1]['text']);
        $this->assertSame("On its own line.\n\nAnd a second line.\n\nThis sentence has many words in front of it: not a heading.", $sections[2]['text']);
    }

    public function test_bold_marks_are_removed(): void
    {
        $this->place($this->many([['Abstract' => "**Introduction:** Bold <b>text</b> here.\n<STRONG>Method</STRONG>: More **bold**."]]));

        $this->importRun();

        $sections = ConferenceAbstract::sole()->sections;
        $this->assertSame(['Introduction', 'Method'], array_column($sections, 'heading'));
        $this->assertSame('Bold text here.', $sections[0]['text']);
        $this->assertSame('More bold.', $sections[1]['text']);
    }

    public function test_exactly_the_limits_are_accepted(): void
    {
        $abstract = implode("\n", array_map(fn ($i) => 'Part '.$i.': text '.$i, range(1, 10)));
        $this->place($this->many([[
            'Abstract' => $abstract,
            'Keywords' => implode(', ', array_map(fn ($i) => str_pad((string) $i, 60, 'k'), range(1, 10))),
            'References' => implode("\n", array_map(fn ($i) => str_pad('Ref '.$i, 1000, 'r'), range(1, 80))),
            'Page' => '2000',
            'Title' => str_repeat('t', 400),
        ]]));

        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $row = ConferenceAbstract::sole();
        $this->assertCount(10, $row->sections);
        $this->assertCount(10, $row->keywords);
        $this->assertCount(80, $row->references);
        $this->assertSame(2000, $row->book_page);
    }

    public function test_tabs_become_spaces_and_line_breaks_in_short_cells_become_one_space(): void
    {
        $this->place($this->many([['Title' => "A\ttabbed\n invented   title", 'Keywords' => "one,\n two"]]));

        $this->importRun();

        $row = ConferenceAbstract::sole();
        $this->assertSame('A tabbed invented title', $row->title);
        $this->assertSame(['one', 'two'], $row->keywords);
    }

    /** The program as the page shows it: session, room, reference, times in the conference's zone. @return list<string> */
    private function program(): array
    {
        return ConferenceSlot::query()->with(['session', 'room', 'conferenceAbstract'])->orderBy('starts_at')->orderBy('id')->get()
            ->map(fn (ConferenceSlot $slot) => $slot->session->title.' | '.$slot->room->name.' | '.$slot->conferenceAbstract->ref.' | '
                .$slot->startsIn('Europe/Berlin')->format('d H:i').'-'.$slot->endsIn('Europe/Berlin')->format('H:i'))->all();
    }

    public function test_session_details_place_the_talks_in_new_sessions_and_rooms(): void
    {
        $this->place($this->many([
            ['Session details' => 'Session 1: Esports; and health; 2027-10-29; 9:00-9:20; Main Hall'],
            ['Session details' => "session 1: esports; and health ;2027-10-29;09:20\u{2013}09:40;main hall"],
            ['Session details' => 'Session 1: Esports; and health; 2027-10-29; 09:00-09:45; Room B'],
            [],
            ['Format' => 'Poster', 'Session details' => 'Posters; 2027-10-30; 12:00-13:00; Main Hall'],
            // The same name on another day is another session; the clocks went back in the night before.
            ['Session details' => 'Session 1: Esports; and health; 2027-10-31; 09:00-09:20; Room B'],
        ]));

        $expected = '5 talks, 2 new rooms, 3 new sessions';
        [, $out] = $this->importRun(['--dry-run' => true]);
        $this->assertStringContainsString('To place in the program: '.$expected."\n", $out);
        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Placed in the program: '.$expected.'.', $out);
        $this->assertSame([
            'Session 1: Esports; and health | Main Hall | ERNC27-001 | 29 09:00-09:20',
            'Session 1: Esports; and health | Room B | ERNC27-003 | 29 09:00-09:45',
            'Session 1: Esports; and health | Main Hall | ERNC27-002 | 29 09:20-09:40',
            'Posters | Main Hall | ERNC27-005 | 30 12:00-13:00',
            'Session 1: Esports; and health | Room B | ERNC27-006 | 31 09:00-09:20',
        ], $this->program());
        $sessions = ConferenceSession::query()->orderBy('starts_at')->get();
        $this->assertSame(['parallel', 'poster', 'parallel'], $sessions->pluck('kind')->all());
        // UTC: two hours behind before the change, one hour after it.
        $this->assertSame(['2027-10-29 07:00', '2027-10-30 10:00', '2027-10-31 08:00'], $sessions->map(fn ($s) => $s->starts_at->format('Y-m-d H:i'))->all());
        $this->assertSame('2027-10-29 07:45', $sessions[0]->ends_at->format('Y-m-d H:i'));
        $this->assertSame(['Main Hall', 'Room B'], ConferenceRoom::query()->orderBy('position')->pluck('name')->all());
        // Not public, and one log line for the whole file.
        $this->assertNull($this->conference->fresh()->program_published_at);
        $this->assertSame(1, ContentLog::count());
    }

    public function test_a_time_that_the_clocks_skip_is_refused(): void
    {
        $this->conference->forceFill(['start_date' => '2027-03-27', 'end_date' => '2027-03-28'])->save();

        $this->refused($this->many([['Session details' => 'Session 1; 2027-03-28; 02:30-03:30; Room 1']]), 'Row 2: session time does not exist on this day');
    }

    public function test_sessions_and_rooms_of_the_program_are_used_again(): void
    {
        $room = (new ConferenceRoom)->forceFill(['conference_id' => $this->conference->id, 'name' => 'Main Hall', 'position' => 4]);
        $room->save();
        $session = (new ConferenceSession)->forceFill(['conference_id' => $this->conference->id, 'title' => 'Session 1', 'kind' => 'plenary',
            'starts_at' => '2027-10-29 07:00', 'ends_at' => '2027-10-29 08:00']);
        $session->save();
        $file = fn (string $time) => $this->many([['Session details' => 'SESSION 1; 2027-10-29; '.$time.'; main hall']]);

        // Outside its times: refused by row number, nothing is written.
        $this->refused($file('08:59-09:20'), 'Row 2: time outside this session in the program');
        $this->refused($file('09:40-10:01'), 'Row 2: time outside this session in the program');

        $this->place($file('09:00-10:00'));
        [$code, $out] = $this->importRun();
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Placed in the program: 1 talk, 0 new rooms, 0 new sessions.', $out);
        $slot = ConferenceSlot::sole();
        $this->assertSame([$session->id, $room->id], [$slot->conference_session_id, $slot->conference_room_id]);
        $this->assertSame('plenary', $session->fresh()->kind);
        $this->assertSame([1, 1], [ConferenceSession::count(), ConferenceRoom::count()]);
    }

    public function test_the_program_of_another_conference_is_not_used(): void
    {
        $other = Conference::factory()->create();
        (new ConferenceRoom)->forceFill(['conference_id' => $other->id, 'name' => 'Room 1', 'position' => 1])->save();
        (new ConferenceSession)->forceFill(['conference_id' => $other->id, 'title' => 'Session 1', 'kind' => 'parallel', 'starts_at' => '2027-10-29 07:00', 'ends_at' => '2027-10-29 08:00'])->save();
        $this->place($this->many([['Session details' => 'Session 1; 2027-10-29; 09:00-09:20; Room 1']]));

        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('1 talk, 1 new room, 1 new session.', $out);
        $this->assertSame($this->conference->id, ConferenceSlot::sole()->session->conference_id);
        $this->assertSame($this->conference->id, ConferenceSlot::sole()->room->conference_id);
    }

    public function test_a_later_file_places_abstracts_that_are_here_already_and_never_twice(): void
    {
        $this->place($this->many([[], []]));
        $this->importRun();
        $first = ConferenceAbstract::where('ref', 'ERNC27-001')->sole();
        $first->fill(['title' => 'Corrected by the team'])->save();

        $file = $this->many([['Session details' => 'Session 1; 2027-10-29; 09:00-09:20; Room 1'], ['Session details' => 'Session 1; 2027-10-29; 09:20-09:40; Room 1']]);
        $this->place($file);
        [$code, $out] = $this->importRun();
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Imported 0 abstracts as drafts. Skipped 2 already imported. Placed in the program: 2 talks, 1 new room, 1 new session.', $out);
        $this->assertSame('Corrected by the team', $first->fresh()->title);
        $this->assertSame(2, ContentLog::where('action', 'imported')->count());

        // The team moves a talk. The same file again changes nothing, and its old time is no problem.
        $slot = ConferenceSlot::where('conference_abstract_id', $first->id)->sole();
        $slot->forceFill(['starts_at' => '2027-10-29 12:00', 'ends_at' => '2027-10-29 12:20'])->save();
        $this->place($file);
        [$code, $out] = $this->importRun();
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('In the program already (place not changed): 2', $out);
        $this->assertStringNotContainsString('Placed in the program', $out);
        $this->assertSame('2027-10-29 12:00', $slot->fresh()->starts_at->format('Y-m-d H:i'));
        $this->assertSame([2, 1, 1], [ConferenceSlot::count(), ConferenceRoom::count(), ConferenceSession::count()]);
        $this->assertSame(2, ContentLog::where('action', 'imported')->count());
    }

    public function test_names_that_differ_only_in_accents_are_one_room_as_the_database_has_it(): void
    {
        $this->place($this->many([
            ['Session details' => 'Größe; 2027-10-22; 09:00-09:20; Hörsaal'], // seven days before is allowed
            ['Session details' => 'GROSSE; 2027-10-22; 09:20-09:40; HORSAAL'],
            ['Session details' => 'GROSSE; 2027-10-22; 09:40-10:00; Œuvre'],
            ['Session details' => 'GROSSE; 2027-10-22; 10:00-10:20; OEUVRE'],
            ['Session details' => 'Session 2; 2027-11-07; 09:00-09:20; 会議室'],
            ['Session details' => 'Session 2; 2027-11-07; 09:00-09:20; 講堂'],
        ]));

        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Placed in the program: 6 talks, 4 new rooms, 2 new sessions.', $out);
    }

    public function test_two_sessions_of_one_name_use_the_one_that_fits(): void
    {
        $make = function (string $from, string $to): ConferenceSession {
            $session = (new ConferenceSession)->forceFill(['conference_id' => $this->conference->id, 'title' => 'Posters', 'kind' => 'poster', 'starts_at' => $from, 'ends_at' => $to]);
            $session->save();

            return $session;
        };
        $make('2027-10-29 07:00', '2027-10-29 08:00');
        $second = $make('2027-10-29 12:00', '2027-10-29 14:00');
        $file = $this->many([['Session details' => 'Posters; 2027-10-29; 14:00-15:00; Room 1']]);

        $third = $make('2027-10-29 12:00', '2027-10-29 13:00');
        $this->refused($file, 'Row 2: more than one session of this name fits');

        $third->delete();
        $this->place($file);
        $this->assertSame(0, $this->importRun()[0]);
        $this->assertSame($second->id, ConferenceSlot::sole()->conference_session_id);
    }

    public function test_a_hidden_abstract_gets_no_place_and_a_removed_talk_is_named_before_it_comes_back(): void
    {
        $file = $this->many([['Session details' => 'Session 1; 2027-10-29; 09:00-09:20; Room 1'], ['Session details' => 'Session 1; 2027-10-29; 09:20-09:40; Room 1']]);
        $this->place($file);
        $this->importRun();
        ConferenceSlot::query()->delete();
        ConferenceAbstract::where('ref', 'ERNC27-001')->sole()->forceFill(['status' => ConferenceAbstract::HIDDEN])->save();
        $this->place($file);

        [, $out] = $this->importRun(['--dry-run' => true]);
        $this->assertStringContainsString("To place in the program: 1 talk, 0 new rooms, 0 new sessions\nHere already, placed now: rows 3\n", $out);
        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $this->assertSame('ERNC27-002', ConferenceSlot::sole()->conferenceAbstract->ref);
    }

    public function test_a_database_error_while_placing_names_its_row_and_keeps_nothing(): void
    {
        $this->place($this->many([['Session details' => 'Session 1; 2027-10-29; 09:00-09:20; Room 1'], ['Session details' => 'Session 1; 2027-10-29; 09:20-09:40; Room 1'], []]));
        $count = 0;
        ConferenceSlot::creating(function () use (&$count) {
            if (++$count === 2) {
                throw new \RuntimeException('Session 1 in Room 1');
            }
        });

        [$code, $out] = $this->importRun();

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('The database refused row 3 (RuntimeException). Nothing was imported.', $out);
        $this->assertStringNotContainsString('Room 1', $out);
        $this->assertSame([0, 0, 0, 0], [ConferenceAbstract::count(), ConferenceSlot::count(), ConferenceRoom::count(), ConferenceSession::count()]);
    }

    public function test_a_public_program_stays_public_and_the_output_says_so(): void
    {
        $this->conference->forceFill(['program_published_at' => '2027-10-01 10:00:00'])->save();
        $this->place($this->many([['Session details' => 'Session 1; 2027-10-29; 09:00-09:20; Room 1']]));

        [, $out] = $this->importRun();

        $this->assertStringContainsString('The program of this conference is public: a placed talk shows at once if its abstract is published, otherwise as soon as it is.', $out);
        $this->assertSame('2027-10-01 10:00:00', $this->conference->fresh()->program_published_at->format('Y-m-d H:i:s'));
    }

    public function test_a_session_or_zone_changed_after_the_check_stops_the_import(): void
    {
        $this->place($this->many([['Session details' => 'Session 1; 2027-10-29; 09:00-09:20; Room 1']]));
        $change = null;
        // The command has read the file. The first query of the transaction locks the conference; just before it, somebody else saves.
        Event::listen(TransactionBeginning::class, function () use (&$change) {
            if ($change !== null) {
                [$run, $change] = [$change, null];
                $run();
            }
        });

        $this->assertSame(0, $this->importRun(['--dry-run' => true])[0]);
        $change = fn () => DB::table('conference_sessions')->insert(['conference_id' => $this->conference->id, 'title' => 'Session 1', 'kind' => 'parallel',
            'starts_at' => '2027-10-29 09:00', 'ends_at' => '2027-10-29 10:00', 'created_at' => now(), 'updated_at' => now()]);
        [$code, $out] = $this->importRun(['--dry-run' => false]);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('Row 2: time outside this session in the program. Nothing was imported.', $out);
        $this->assertSame(0, ConferenceAbstract::count());

        $change = fn () => DB::table('conferences')->where('id', $this->conference->id)->update(['timezone' => 'Asia/Tokyo']);
        [$code, $out] = $this->importRun(['--dry-run' => false]);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('The time zone of the conference was changed at the same moment. Nothing was imported.', $out);
        $this->assertSame([0, 0, 0], [ConferenceAbstract::count(), ConferenceSlot::count(), ConferenceRoom::count()]);
        $this->assertTrue($this->fileIsThere());
    }

    public function test_an_abstract_hidden_or_placed_after_the_check_stops_the_import(): void
    {
        $file = $this->many([['Session details' => 'Session 1; 2027-10-29; 09:00-09:20; Room 1'], ['Session details' => 'Session 1; 2027-10-29; 09:20-09:40; Room 1'], ['Session details' => 'Session 1; 2027-10-29; 09:40-10:00; Room 1']]);
        $this->place($file);
        $this->importRun();
        ConferenceSlot::query()->where('starts_at', '<', '2027-10-29 07:40')->delete();
        $this->place($file);
        $change = function () {
            ConferenceAbstract::where('ref', 'ERNC27-001')->update(['status' => ConferenceAbstract::HIDDEN]);
            $slot = ConferenceSlot::sole()->replicate();
            $slot->forceFill(['conference_abstract_id' => ConferenceAbstract::where('ref', 'ERNC27-002')->sole()->id, 'starts_at' => '2027-10-29 07:30'])->save();
        };
        Event::listen(TransactionBeginning::class, function () use (&$change) {
            if ($change !== null) {
                [$run, $change] = [$change, null];
                $run();
            }
        });

        [$code, $out] = $this->importRun();

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('Since the trial run, something changed on the platform', $out);
        $this->assertTrue($this->fileIsThere());
        // The change above is made inside the transaction of the import here, so it is taken back with it.
        $this->assertSame(['ERNC27-003'], ConferenceSlot::query()->get()->map(fn ($slot) => $slot->conferenceAbstract->ref)->all());
    }

    public function test_a_published_abstract_that_gets_its_place_later_shows_in_a_public_program(): void
    {
        $this->place($this->many([['Title' => 'An invented talk that is public']]));
        $this->importRun();
        ConferenceAbstract::sole()->forceFill(['status' => ConferenceAbstract::PUBLISHED])->save();
        $this->conference->forceFill(['program_published_at' => '2027-10-01 10:00:00'])->save();
        $this->place($this->many([['Title' => 'An invented talk that is public', 'Session details' => 'Session 1; 2027-10-29; 09:00-09:20; Room 1']]));

        $this->assertSame(0, $this->importRun()[0]);

        $this->assertSame(1, ConferenceSlot::count());
        $this->get('/conferences/'.$this->conference->slug.'/program')->assertOk()->assertSee('An invented talk that is public');
    }

    public function test_a_withheld_title_is_imported_without_a_recording_and_counted(): void
    {
        $this->place($this->many([['Title' => 'Being an Esports Fan Across Borders: an invented subtitle'], ['Title' => 'Equality Work in Esports'], []]));

        [$trial, $out] = $this->importRun(['--dry-run' => true]);
        $this->assertStringContainsString('2 withheld talks: no recording can be added', $out);

        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Imported 3 abstracts as drafts. Skipped 0 already imported. 2 withheld talks: no recording can be added.', $out);
        $rows = ConferenceAbstract::query()->inBookOrder()->get();
        $this->assertTrue($rows[0]->isWithheld());
        $this->assertFalse($rows[0]->showsRecording());
        $this->assertNull($rows[0]->recording_id);
        $this->assertFalse($rows[2]->isWithheld());
    }

    public function test_more_than_500_rows_are_refused_before_a_row_is_read(): void
    {
        $rows = [];
        for ($i = 1; $i <= 501; $i++) {
            $rows[] = $this->row(['ID' => 'ERNC27-'.$i]);
        }
        $this->refused($this->csv($rows), 'The file has more than 500 rows.');

        $this->place($this->csv(array_slice($rows, 0, 500)));
        [$code, $out] = $this->importRun(['--dry-run' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Ready to import: 500', $out);
    }

    public function test_empty_rows_are_skipped_and_counted(): void
    {
        $this->place($this->csv([$this->row(), [], $this->row(['ID' => 'ERNC27-002'])]));

        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Empty rows skipped: 1', $out);
        $this->assertSame([1, 2], ConferenceAbstract::query()->inBookOrder()->pluck('position')->all());
    }

    public function test_a_semicolon_file_with_bom_and_windows_line_ends_imports_the_same(): void
    {
        $this->place($this->fixture());
        $this->importRun();
        $expected = ConferenceAbstract::query()->inBookOrder()->get()->map(fn ($a) => [$a->ref, $a->title, $a->byline, $a->sections, $a->authors, $a->position])->all();
        ConferenceAbstract::query()->each(fn ($a) => $a->delete());

        $stream = fopen('php://temp', 'r+');
        $in = fopen(base_path('tests/fixtures/abstracts-import.csv'), 'r');
        while (($cells = fgetcsv($in, null, ',', '"', '')) !== false) {
            fputcsv($stream, $cells, ';', '"', '');
        }
        rewind($stream);
        $semicolon = str_replace("\n", "\r\n", stream_get_contents($stream));
        $this->place("\xEF\xBB\xBF".$semicolon);

        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $actual = ConferenceAbstract::query()->inBookOrder()->get()->map(fn ($a) => [$a->ref, $a->title, $a->byline, $a->sections, $a->authors, $a->position])->all();
        $this->assertSame($expected, $actual);
    }

    public function test_a_file_that_is_not_utf8_is_refused(): void
    {
        $this->refused($this->csv([$this->row(['Title' => 'Caf'.chr(233)])]), 'The file is not saved as UTF-8.');
    }

    public function test_a_database_error_rolls_everything_back_and_shows_the_row_and_class_only(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged) {
            $logged[] = $log->message.' '.json_encode($log->context);
        });
        $this->place($this->many([['Title' => 'Secret invented title one'], ['Title' => 'Secret invented title two'], ['Title' => 'Secret invented title three']]));
        $inserts = 0;
        DB::listen(function ($query) use (&$inserts) {
            if (preg_match('/insert into [`"]conference_abstracts[`"]/', $query->sql) === 1 && ++$inserts === 2) {
                throw new QueryException('testing', $query->sql, $query->bindings, new \RuntimeException('failed for '.implode(',', $query->bindings)));
            }
        });

        [$code, $out] = $this->importRun();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('The database refused row 3 (QueryException). Nothing was imported.', $out);
        $this->assertStringNotContainsString('Secret', $out.implode("\n", $logged));
        $this->assertSame(0, ConferenceAbstract::count());
        $this->assertSame(0, ContentLog::count());
        $this->assertTrue($this->fileIsThere());
    }

    public function test_the_output_and_the_log_hold_nothing_from_the_file(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged) {
            $logged[] = $log->message.' '.json_encode($log->context);
        });
        $content = $this->fixture();
        $words = ['invented players', 'Alex Example', 'Sam Sample', 'Kim Instance', 'Sample Institute', '(example)', 'Example University', 'sample data',
            'fictional play', 'invented paper', 'Journal of Nothing', 'opens the first section', 'invented poster', 'Room 1', 'Invented matters', '2027-10-29', 'Pat Placeholder',
            'invented topics', 'practice with invented', 'Authors (byline)', 'Introduction'];

        $outputs = [];
        $this->place($content);
        $outputs[] = $this->importRun(['--dry-run' => true])[1];
        $this->place(str_replace('ERNC27-003', 'ERNC27-oops', $content));
        $outputs[] = $this->importRun()[1];
        $this->place($content);
        $outputs[] = $this->importRun()[1];
        $this->place($content);
        $outputs[] = $this->importRun()[1];

        $text = implode("\n", $outputs).implode("\n", $logged);
        $this->assertStringContainsString('Imported 5 abstracts as drafts.', $outputs[2]);
        foreach ($words as $word) {
            $this->assertStringNotContainsString($word, $text, 'Text of the file appeared in the output or the log.');
        }
        $this->assertStringNotContainsString('Subject', $text);
    }

    public function test_the_import_writes_one_log_line_without_an_actor(): void
    {
        $this->place($this->fixture());

        $this->importRun();

        $log = ContentLog::where('kind', 'conference')->where('action', 'imported')->sole();
        $this->assertNull($log->actor_id);
        $this->assertSame($this->conference->id, $log->item_id);
        $this->assertSame(1, ContentLog::count());
    }

    public function test_no_log_line_is_written_by_a_trial_run_or_when_nothing_is_made(): void
    {
        $this->place($this->fixture());
        $this->importRun(['--dry-run' => true]);
        $this->assertSame(0, ContentLog::count());

        $this->place($this->csv([]));
        [$code, $out] = $this->importRun();
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Imported 0 abstracts as drafts.', $out);
        $this->assertSame(0, ContentLog::count());
        $this->assertFalse($this->fileIsThere());
    }

    public function test_a_missing_file_says_where_to_place_it(): void
    {
        [$code, $out] = $this->importRun();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('There is no file at shared/storage/app/private/imports/abstracts.csv. Place it there with the file manager.', $out);
    }

    public function test_a_row_with_more_cells_than_the_header_cannot_be_read(): void
    {
        $this->place($this->csv([$this->row()])."ERNC27-002,ERNC27,Accepted,T,Talk,A B,Intro: x,,,,,extra\n");

        [$code, $out] = $this->importRun();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Row 3: cannot be read', $out);
    }

    /** R1-92. An ID names its conference, so a file never fits another one. */
    public function test_an_import_needs_the_trial_run_of_the_same_file(): void
    {
        $this->place($this->many([[], []]));
        $this->assertSame(0, $this->importRun(['--dry-run' => true])[0]);

        $this->place($this->many([[]]));
        [$code, $out] = $this->importRun(['--dry-run' => false]);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('There is no green trial run for exactly this file. This run changed nothing, and the file stays on the server.', $out);
        $this->assertSame(0, ConferenceAbstract::count());
        $this->assertTrue($this->fileIsThere());

        $this->place($this->many([[], []]));
        [$code, $out] = $this->importRun(['--dry-run' => false]);
        $this->assertSame(0, $code, $out);
        $this->assertSame(2, ConferenceAbstract::count());
    }

    /** R1-93: what the team takes out, deletes, renames or publishes after the trial run is not turned around by the import. */
    #[DataProvider('decisionsOfTheTeam')]
    public function test_a_decision_of_the_team_after_the_trial_run_stops_the_import(string $decision): void
    {
        $place = 'Session 1; 2027-10-29; 09:%s; Room 1';
        $first = $this->row(['Session details' => sprintf($place, '00-09:40')]);
        $this->place($this->csv([$first]));
        $this->assertSame(0, $this->importRun()[0]);
        $this->assertSame([1, 1], [ConferenceAbstract::count(), ConferenceSlot::count()]);
        // The second talk gets a place in the session and the room that are there.
        $this->place($this->csv([$first, $this->row(['ID' => 'ERNC27-002', 'Title' => 'Another invented title', 'Session details' => sprintf($place, '20-09:40')])]));
        [$code, $out] = $this->importRun(['--dry-run' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('To place in the program: 1 talk, 0 new rooms, 0 new sessions', $out);
        $this->assertStringContainsString('In the program already (place not changed): 1', $out);

        match ($decision) {
            'taken out' => ConferenceSlot::sole()->delete(),
            'deleted' => [ConferenceSlot::sole()->delete(), ConferenceAbstract::sole()->delete()],
            'program public' => $this->conference->forceFill(['program_published_at' => now()])->save(),
            'session renamed' => ConferenceSession::sole()->forceFill(['title' => 'Esports and Health'])->save(),
            'room renamed' => ConferenceRoom::sole()->forceFill(['name' => 'Aula'])->save(),
        };
        $count = fn (): array => [ConferenceAbstract::count(), ConferenceSlot::count(), ConferenceSession::count(), ConferenceRoom::count()];
        $before = $count();

        [$code, $out] = $this->importRun(['--dry-run' => false]);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('Since the trial run, something changed on the platform for the rows of this file. This run changed nothing, and the file stays on the server.', $out);
        $this->assertSame($before, $count());
        $this->assertTrue($this->fileIsThere());
    }

    /** @return array<string, array{string}> */
    public static function decisionsOfTheTeam(): array
    {
        return ['taken out' => ['taken out'], 'deleted' => ['deleted'], 'program public' => ['program public'],
            'session renamed' => ['session renamed'], 'room renamed' => ['room renamed']];
    }

    /** Without a place in the file it makes no difference whether the program is public. */
    public function test_a_file_without_places_needs_no_new_trial_run_when_the_program_is_published(): void
    {
        $this->place($this->csv([$this->row()]));
        $this->assertSame(0, $this->importRun(['--dry-run' => true])[0]);
        $this->conference->forceFill(['program_published_at' => now()])->save();
        [$code, $out] = $this->importRun(['--dry-run' => false]);
        $this->assertSame(0, $code, $out);
    }

    /** The session is renamed right after the import has compared the file with the trial run. */
    public function test_a_session_renamed_while_the_import_runs_stops_it(): void
    {
        $this->place($this->csv([$this->row(['Session details' => 'Session 1; 2027-10-29; 09:00-09:40; Room 1'])]));
        $this->assertSame(0, $this->importRun()[0]);
        $this->place($this->csv([$this->row(['ID' => 'ERNC27-002', 'Title' => 'Another invented title', 'Session details' => 'Session 1; 2027-10-29; 09:20-09:40; Room 1'])]));
        $this->assertSame(0, $this->importRun(['--dry-run' => true])[0]);
        $renamed = false;
        DB::listen(function ($query) use (&$renamed): void {
            if (! $renamed && preg_match('/^delete from .?system_values/', $query->sql)) {
                $renamed = true;
                DB::table('conference_sessions')->update(['title' => 'Esports and Health']);
            }
        });

        [$code, $out] = $this->importRun(['--dry-run' => false]);
        $this->assertTrue($renamed);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('Since the trial run, something changed on the platform', $out);
        $this->assertSame([1, 1, 1], [ConferenceAbstract::count(), ConferenceSlot::count(), ConferenceSession::count()]);
        $this->assertTrue($this->fileIsThere());
    }

    /** A is deleted after the trial run, and an accepted submission with the same number becomes an abstract (R1-94). */
    public function test_a_program_place_cannot_move_to_a_replacement_abstract(): void
    {
        $this->place($this->many([['Title' => 'Invented talk A']]));
        $this->assertSame(0, $this->importRun(['--dry-run' => true])[0]);
        $this->assertSame(0, $this->importRun(['--dry-run' => false])[0]);
        $a = ConferenceAbstract::sole();
        $this->place($this->many([[
            'Title' => 'Invented talk A',
            'Session details' => 'Session 1; 2027-10-29; 09:00-09:20; Room 1',
        ]]));
        $this->assertSame(0, $this->importRun(['--dry-run' => true])[0]);

        $b = $a->replicate();
        $a->delete();
        $b->forceFill(['id' => $a->id + 100, 'title' => 'Invented talk B'])->save();
        $this->assertSame($a->ref, $b->ref);
        $this->assertNotSame($a->id, $b->id);

        [$code, $out] = $this->importRun(['--dry-run' => false]);
        $this->assertSame(0, ConferenceSlot::count(), $out);
        $this->assertSame(1, $code, $out);
        $this->assertTrue($this->fileIsThere());
    }

    /** The program is published after the command has read the conference and before it locks it (R1-94). */
    public function test_publication_just_before_the_conference_lock_stops_placement(): void
    {
        $this->place($this->many([[]]));
        $this->assertSame(0, $this->importRun(['--dry-run' => true])[0]);
        $this->assertSame(0, $this->importRun(['--dry-run' => false])[0]);
        ConferenceAbstract::sole()->forceFill(['status' => ConferenceAbstract::PUBLISHED])->save();
        $this->assertNull($this->conference->fresh()->program_published_at);
        $this->place($this->many([[
            'Session details' => 'Session 1; 2027-10-29; 09:00-09:20; Room 1',
        ]]));
        $this->assertSame(0, $this->importRun(['--dry-run' => true])[0]);
        $published = false;
        Event::listen(TransactionBeginning::class, function () use (&$published) {
            if (! $published) {
                $published = true;
                DB::table('conferences')->where('id', $this->conference->id)
                    ->update(['program_published_at' => now()]);
            }
        });

        [$code, $out] = $this->importRun(['--dry-run' => false]);
        $this->assertTrue($published);
        $this->assertSame(0, ConferenceSlot::count(), $out);
        $this->assertSame(1, $code, $out);
        $this->assertTrue($this->fileIsThere());
    }

    public function test_the_import_locks_the_program_before_it_looks_at_it(): void
    {
        $this->place($this->many([['Session details' => 'Session 1; 2027-10-29; 09:00-09:20; Room 1']]));
        $this->assertSame(0, $this->importRun(['--dry-run' => true])[0]);

        $this->assertLocksFirst(['conferences', 'conference_sessions', 'conference_rooms', 'conference_abstracts'], function (): void {
            $this->assertSame(0, $this->importRun(['--dry-run' => false])[0]);
        });
    }

    /** Between the reading of the file and the lock, somebody makes a talk with the ID of a new row: its text must not get lost without a word. */
    public function test_a_new_row_whose_id_is_taken_just_before_the_lock_stops_the_import(): void
    {
        $this->place($this->many([['Title' => 'Invented talk A']]));
        $this->assertSame(0, $this->importRun(['--dry-run' => true])[0]);
        $made = false;
        Event::listen(TransactionBeginning::class, function () use (&$made): void {
            if (! $made) {
                $made = true;
                ConferenceAbstract::factory()->create(['conference_id' => $this->conference->id, 'ref' => 'ERNC27-001', 'title' => 'Invented talk B']);
            }
        });

        [$code, $out] = $this->importRun(['--dry-run' => false]);
        $this->assertTrue($made);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('Since the trial run, something changed on the platform', $out);
        $this->assertTrue($this->fileIsThere());
    }
}
