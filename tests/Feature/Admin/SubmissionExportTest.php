<?php

namespace Tests\Feature\Admin;

use App\Conference\AbstractExportCsv;
use App\Conference\AbstractFromSubmission;
use App\Conference\AbstractImportFile;
use App\Enums\Role;
use App\Models\ConferenceAbstract;
use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MakesAcceptedSubmissions;
use Tests\TestCase;

/** R5-15: the file of the accepted abstracts, and that the abstract import (R4-08) reads it back. Invented texts only. */
class SubmissionExportTest extends TestCase
{
    use MakesAcceptedSubmissions;
    use RefreshDatabase;

    private const LIST = '/admin/conference/ernc28/submissions';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAccepted();
    }

    private function file(): string
    {
        return $this->actingAs($this->team)->get(self::LIST.'/export.csv')->assertOk()->getContent();
    }

    /** @return list<array<string, string>> the rows by column name */
    private function table(?string $csv = null): array
    {
        $csv ??= $this->file();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, substr($csv, 3));
        rewind($stream);
        $header = fgetcsv($stream, null, ',', '"', '');
        $rows = [];
        while (($cells = fgetcsv($stream, null, ',', '"', '')) !== false) {
            $rows[] = array_combine($header, $cells);
        }

        return $rows;
    }

    /** What the import makes of the file, by reference. @return array<string, array<string, mixed>> */
    private function readBack(): array
    {
        $csv = $this->file();
        Storage::fake('local');
        Storage::disk('local')->put(AbstractImportFile::PATH, $csv);
        $file = AbstractImportFile::read($this->conference);
        $this->assertSame([], $file['problems']);
        $this->assertSame([], $file['notes']);

        return array_column($file['rows'], null, 'ref');
    }

    public function test_the_columns_are_those_of_the_import(): void
    {
        $this->accepted();
        $names = array_map(fn (string $name) => trim(preg_replace('/[^a-z0-9]+/', '_', strtolower($name)), '_'), array_keys($this->table()[0]));

        $this->assertSame(AbstractImportFile::COLUMNS, $names);
    }

    public function test_only_accepted_and_sent_submissions_of_this_conference_in_the_order_of_their_numbers(): void
    {
        $this->accepted(['reference' => 'ERNC28-1000', 'title' => 'The last']);
        $this->accepted(['reference' => 'ERNC28-999', 'title' => 'The first']);
        foreach ([Submission::SUBMITTED, Submission::REVISING, Submission::REVISED, Submission::REJECTED] as $status) {
            $this->accepted(['status' => $status, 'title' => 'Not this one']);
        }
        Submission::factory()->draft()->create(['conference_id' => $this->conference->id, 'title' => 'Not this one']);
        $this->accepted(['title' => 'Not this one'], sent: false);
        $this->accepted(['title' => 'Not this one'], result: SubmissionDecision::REJECT);
        $other = $this->accepted(['title' => 'Not this one']);
        $other->forceFill(['conference_id' => Submission::factory()->create()->conference_id])->save();

        $rows = $this->table();

        $this->assertSame(['The first', 'The last'], array_column($rows, 'Title'));
        $this->assertSame(['ERNC28', 'ERNC28'], array_column($rows, 'Conference'));
        $this->assertSame(['Accepted', 'Accepted'], array_column($rows, 'Status'));
    }

    public function test_copied_ones_are_in_the_file_with_the_authors_text_and_hidden_and_deleted_ones_are_not(): void
    {
        $kept = $this->accepted(['title' => 'As the author sent it']);
        $hidden = $this->accepted(['title' => 'Taken down']);
        $deleted = $this->accepted(['title' => 'Deleted later']);
        $this->press()->assertRedirect();
        $kept->fresh()->conferenceAbstract->fill(['title' => 'Corrected by the team'])->save();
        $hidden->fresh()->conferenceAbstract->forceFill(['status' => ConferenceAbstract::HIDDEN])->save();
        $deleted->fresh()->conferenceAbstract->delete();

        $this->assertSame(['As the author sent it'], array_column($this->table(), 'Title'));
        $this->actingAs($this->team)->get(self::LIST)->assertOk()
            ->assertSee('The file for the Book of Abstracts holds 1 accepted abstract, with the text as the authors sent it. Corrections made under Abstracts are not in it.')
            ->assertSee('2 left out: the abstract is hidden or was deleted under Abstracts.')
            ->assertDontSee('not in your file');
    }

    public function test_nothing_private_is_in_the_file(): void
    {
        $row = $this->accepted(['email' => 'secret.address@example.org', 'strand' => 'SECRETSTRAND', 'unavailable_days' => ['2028-11-09'], 'before_revision' => ['title' => 'SECRETFIRSTVERSION']]);
        $row->decisions()->update(['feedback' => 'SECRETFEEDBACK']);
        DB::table('submission_reviews')->insert(['submission_id' => $row->id, 'reviewer_id' => $this->admin->id, 'comments' => 'SECRETREVIEW', 'created_at' => now(), 'updated_at' => now()]);

        $csv = $this->file();

        foreach (['secret', 'example.org', '2028-11-09'] as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $csv);
        }
    }

    public function test_a_row_that_does_not_fit_keeps_its_line_with_empty_cells(): void
    {
        $row = $this->accepted();
        DB::table('submissions')->where('id', $row->id)->update(['title' => '']);

        $this->assertSame(['ID' => $row->reference, 'Conference' => 'ERNC28', 'Status' => 'Accepted'] + array_fill_keys(AbstractExportCsv::COLUMNS, ''), $this->table()[0]);
    }

    /** @return array<string, array{string, string}> */
    public static function formulas(): array
    {
        return ['equals' => ['=1+1', "'=1+1"], 'plus' => ['+1', "'+1"], 'minus' => ['-1', "'-1"], 'at' => ['@SUM(A1)', "'@SUM(A1)"], 'full width' => ['＝1+1', "'＝1+1"],
            'after a space' => [' =1+1', "'=1+1"], 'after a tab' => ["\t=1+1", "'=1+1"], 'after a line break' => ["\n=1+1", "'=1+1"]];
    }

    #[DataProvider('formulas')]
    public function test_a_cell_never_starts_a_formula(string $typed, string $cell): void
    {
        $this->accepted(['title' => $typed, 'author_name' => $typed, 'keywords' => $typed, 'reference_list' => $typed]);

        $row = $this->table()[0];

        $this->assertSame([$cell, $cell, $cell], [$row['Title'], $row['Keywords'], $row['References']]);
        $this->assertStringStartsWith($cell.',', $row['Authors (byline)']);
    }

    public function test_no_piece_of_a_cell_starts_a_formula_when_a_program_cuts_at_semicolons_and_lines(): void
    {
        $this->accepted(['title' => 'Foo;=1+1;x; "=2+2', 'reference_list' => "Example, A. (2020). One.\n=3+3\nSample; @B", 'coauthors' => "=4+4, Example University (example)\n+5, Example University (example)",
            'affiliation' => 'Dept;-6', 'sections' => [['heading' => 'Introduction', 'text' => "First line.\n=7+7\n- a point\na = b"]]]);

        $csv = $this->file();

        $this->assertDoesNotMatchRegularExpression('/[;\n][\s\x{00A0}"]*[=+\-@]/u', $csv);
        $row = $this->table($csv)[0];
        $this->assertSame("Foo;'=1+1;x; \"'=2+2", $row['Title']);
        $this->assertSame("Example, A. (2020). One.\n'=3+3\nSample; '@B", $row['References']);
        $this->assertSame("Introduction: First line.\n'=7+7\n'- a point\na = b", $row['Abstract']);
        $this->assertStringEndsWith("; '=4+4, Example University (example); '+5, Example University (example)", $row['Authors (byline)']);
    }

    public function test_more_rows_than_one_reading_step_are_all_there_in_order(): void
    {
        $expected = [];
        for ($i = 101; $i > 0; $i--) {
            $this->accepted(['reference' => 'ERNC28-'.$i]);
            $expected[] = 'ERNC28-'.(102 - $i);
        }

        $this->assertSame($expected, array_column($this->table(), 'ID'));
    }

    /** @return array<string, array{array<string, string>, string, list<string>}> */
    public static function authors(): array
    {
        $one = ['author_name' => 'Alex Example', 'affiliation' => 'Sample Institute (example)'];

        return [
            'one author' => [$one, 'Alex Example, Sample Institute (example)', ['Alex Example']],
            'one author with many commas' => [['affiliation' => 'Dept A, Sample Institute (example), Oslo, Viken, Norway'] + $one, 'Alex Example, Dept A, Sample Institute (example), Oslo, Viken, Norway', ['Alex Example']],
            'an institution with "and"' => [['affiliation' => 'School of Arts and Sports, Norway'] + $one, 'Alex Example, School of Arts and Sports, Norway', ['Alex Example']],
            'a semicolon in the institution' => [['affiliation' => 'Dept A; Sample Institute (example)'] + $one, 'Alex Example, Dept A, Sample Institute (example)', ['Alex Example']],
            'three authors' => [['coauthors' => "Sam O'Sample, Example University (example), Norway\nKim van der Test, Test College (example)"] + $one,
                "Alex Example, Sample Institute (example), Sam O'Sample, Example University (example), Norway and Kim van der Test, Test College (example)", ['Alex Example', "Sam O'Sample", 'Kim van der Test']],
            'a line that starts with a comma' => [['coauthors' => ', Sam Sample, Example University (example)'] + $one, 'Alex Example, Sample Institute (example) and Sam Sample, Example University (example)', ['Alex Example', 'Sam Sample']],
        ];
    }

    /**
     * @param  array<string, string>  $typed
     * @param  list<string>  $names
     */
    #[DataProvider('authors')]
    public function test_the_import_reads_the_authors_back(array $typed, string $printed, array $names): void
    {
        $row = $this->accepted($typed);

        $read = $this->readBack()[$row->reference];

        $this->assertSame([$printed, $names], [$read['byline'], $read['authors']]);
    }

    public function test_the_import_reads_the_texts_back_as_the_draft_would_have_them(): void
    {
        $rows = [];
        foreach (['talk', 'online', 'poster'] as $format) {
            $rows[] = $this->accepted(['format' => $format, 'title' => 'A "quoted", invented title', 'author_name' => 'Alex Example', 'affiliation' => 'Sample Institute (example)',
                'coauthors' => 'Sam Sample, Example University (example)', 'keywords' => 'one, two words, three',
                'reference_list' => "Example, A. (2020). An \"invented\" paper, 1(1).\nSample, B. (2021). Another one."]);
        }

        $read = $this->readBack();

        foreach ($rows as $row) {
            $draft = AbstractFromSubmission::attributes($row->fresh());
            foreach (['ref', 'title', 'sections', 'keywords', 'references', 'format', 'authors'] as $field) {
                $this->assertSame($draft[$field], $read[$row->reference][$field], $field);
            }
            $this->assertCount(6, $draft['sections']);
            // The one known difference: the import prints " and " before the last author, the draft a semicolon.
            $this->assertSame('Alex Example, Sample Institute (example); Sam Sample, Example University (example)', $draft['byline']);
            $this->assertSame('Alex Example, Sample Institute (example) and Sam Sample, Example University (example)', $read[$row->reference]['byline']);
        }
    }

    public function test_lines_that_look_like_headings_stay_in_their_section(): void
    {
        $text = "The first line.\n\nLimitations: only invented data.\n**Ethics:** none.\n\nSample A: one\nSample B: two\nSample C: three\nSample D: four\x0B end.";
        $sections = [['heading' => 'Introduction', 'text' => $text], ['heading' => 'Conclusion', 'text' => 'Note: this starts like a heading.']];
        $row = $this->accepted(['sections' => $sections]);

        $read = $this->readBack()[$row->reference]['sections'];

        $this->assertSame(['Introduction', 'Conclusion'], array_column($read, 'heading'));
        // What stays different: every line is a paragraph, bold marks are gone, and the no-break space in front.
        $this->assertSame("The first line.\n\nLimitations: only invented data.\n\nEthics: none.\n\nSample A: one\n\nSample B: two\n\nSample C: three\n\nSample D: four end.",
            preg_replace('/ +/', ' ', str_replace("\u{00A0}", '', $read[0]['text'])));
        $this->assertSame('Note: this starts like a heading.', $read[1]['text']);
    }

    public function test_the_import_command_accepts_the_file(): void
    {
        $this->accepted(['coauthors' => 'Sam Sample, Example University (example)']);
        $this->accepted();
        $csv = $this->file();
        Storage::fake('local');
        Storage::disk('local')->put(AbstractImportFile::PATH, $csv);
        $this->app['env'] = 'production';
        config(['app.env' => 'production']);

        $code = Artisan::call('ern:import-abstracts', ['conference' => 'ernc28', '--dry-run' => true]);

        $out = Artisan::output();
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Ready to import: 2', $out);
    }

    public function test_the_answer_is_a_private_download_and_writes_one_log_line(): void
    {
        $this->accepted();

        $response = $this->actingAs($this->team)->get(self::LIST.'/export.csv')->assertOk();

        $this->assertSame('text/csv; charset=UTF-8', $response->headers->get('Content-Type'));
        $this->assertSame('attachment; filename="ernc28-accepted-abstracts-2028-12-01.csv"', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $log = ContentLog::sole();
        $this->assertSame(['submission', 'exported', $this->team->id, $this->conference->id], [$log->kind, $log->action, $log->actor_id, $log->item_id]);
        $this->actingAs($this->admin)->get('/admin/system/logs/content')->assertOk()->assertSee('Downloaded the accepted abstracts of conference '.$this->conference->id);
    }

    public function test_the_eleventh_download_in_an_hour_is_refused_for_this_account_only(): void
    {
        $this->accepted();
        for ($i = 0; $i < 10; $i++) {
            $this->file();
        }

        $this->actingAs($this->team)->get(self::LIST.'/export.csv')->assertRedirect(self::LIST)
            ->assertSessionHas('status', 'You downloaded this file ten times in the last hour. Please try again later.');
        $this->assertSame(10, ContentLog::count());
        $this->actingAs(User::factory()->withRoles(Role::ConferenceTeam)->create())->get(self::LIST.'/export.csv')->assertOk();
        $this->travel(61)->minutes();
        $this->file();
    }

    public function test_without_accepted_abstracts_there_is_no_button_and_no_file(): void
    {
        $this->actingAs($this->team)->get(self::LIST)->assertOk()->assertSee('Book of Abstracts')->assertDontSee('export.csv');
        $this->actingAs($this->team)->get(self::LIST.'/export.csv')->assertRedirect(self::LIST)->assertSessionHas('status', 'There is no accepted abstract to download.');
        $this->assertSame(0, ContentLog::count());

        $this->accepted();
        $this->accepted();
        $this->actingAs($this->team)->get(self::LIST)->assertSee('holds 2 accepted abstracts,')->assertSee('Download the accepted abstracts (CSV)')
            ->assertSee('Delete your copy when the book is done.')->assertDontSee('left out:');
    }
}
