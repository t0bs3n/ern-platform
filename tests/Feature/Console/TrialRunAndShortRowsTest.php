<?php

namespace Tests\Feature\Console;

use App\Atlas\LiteratureAbstractsFile;
use App\Atlas\LiteratureLinksFile;
use App\Atlas\LiteraturePeopleFile;
use App\Atlas\LiteratureWorksFile;
use App\Conference\AbstractImportFile;
use App\Database\PublicationImportFile;
use App\Members\MemberImportFile;
use App\Members\MembershipKindsFile;
use App\Models\Conference;
use App\Models\Researcher;
use App\Models\SystemValue;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R1-92: the two rules that all imports share. Each run here is a real one, as on the server. Invented data only. */
class TrialRunAndShortRowsTest extends TestCase
{
    use RefreshDatabase;

    private const PEOPLE = "person,name,family_name,institution,orcid,objected\n";

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->app['env'] = 'production';
        config(['app.env' => 'production', 'ern.version' => '20270101-100000-aaaaaaa']);
        Conference::factory()->create(['slug' => 'ernc27']);
        User::factory()->create(['email' => 'h@example.org', 'honorary' => true]);
    }

    /** @return array{int, string} */
    private function run1(string $command, array $arguments = [], bool $dry = false): array
    {
        // Every run on the server is a new process: it knows the file and the database, and nothing else.
        foreach (array_column(self::imports(), 2) as $path) {
            $this->app->forgetInstance('ern.csv-read.'.$path);
        }

        return [Artisan::call($command, $arguments + ['--dry-run' => $dry]), Artisan::output()];
    }

    /** @return array{int, string} */
    private function people(string $rows, bool $dry = false): array
    {
        Storage::disk('local')->put(LiteraturePeopleFile::PATH, self::PEOPLE.$rows);

        return $this->run1('ern:import-literature', ['part' => 'people'], $dry);
    }

    /** @return array<string, array{string, array<string, string>, string, string, string}> command, arguments, place, a header, a row that ends too early */
    public static function imports(): array
    {
        return [
            'members' => ['ern:import-members', [], MemberImportFile::PATH, 'first_name,last_name,email,kind,honorary', 'Nora,Probe,nora@example.org,ordinary'],
            'kinds' => ['ern:import-membership-kinds', [], MembershipKindsFile::PATH, 'email,kind,honorary', 'h@example.org,ordinary'],
            'publications' => ['ern:import-publications', [], PublicationImportFile::PATH, 'title,authors,year,type,venue,doi', 'An invented title,Alex Example,2021,article,An invented journal'],
            'abstracts' => ['ern:import-abstracts', ['conference' => 'ernc27'], AbstractImportFile::PATH, 'ID,Conference,Status,Title,Format,Authors (byline),Abstract,Keywords', 'ERNC27-001,ERNC27,Accepted,A title,Talk,Alex Example,An invented text'],
            'atlas people' => ['ern:import-literature', ['part' => 'people'], LiteraturePeopleFile::PATH, implode(',', LiteraturePeopleFile::COLUMNS), 'p1,Alex Example,Example,Sample Institute (example),'],
            'atlas works' => ['ern:import-literature', ['part' => 'works'], LiteratureWorksFile::PATH, implode(',', LiteratureWorksFile::COLUMNS), 'w1,An invented title,Alex Example,2021'],
            'atlas abstracts' => ['ern:import-literature', ['part' => 'abstracts'], LiteratureAbstractsFile::PATH, implode(',', LiteratureAbstractsFile::COLUMNS), 'a1,ERNC27,An invented title'],
            'atlas links' => ['ern:import-literature', ['part' => 'links'], LiteratureLinksFile::PATH, implode(',', LiteratureLinksFile::COLUMNS), 'w1,w2'],
        ];
    }

    #[DataProvider('imports')]
    public function test_a_row_that_ends_too_early_stops_every_import(string $command, array $arguments, string $path, string $header, string $short): void
    {
        foreach ([[',', "\n", ''], [';', "\r\n", "\u{FEFF}"]] as [$comma, $end, $start]) {
            $content = $start.str_replace(',', $comma, $header.$end.$short).$end;
            Storage::disk('local')->put($path, $content);
            foreach ([true, false] as $dry) {
                [$code, $out] = $this->run1($command, $arguments, $dry);
                $this->assertSame(1, $code, $out);
                $this->assertStringContainsString("Problems: 1\nRow 2: fewer cells than the first row\n", $out);
                $this->assertStringNotContainsString('nvented', $out);
            }
            $this->assertSame($content, Storage::disk('local')->get($path));
            $this->assertSame(1, User::query()->count());
            $this->assertTrue(User::query()->sole()->honorary);
        }
    }

    /** The worst case: the objection of a person was in the cell that is missing. */
    public function test_an_objection_is_never_lost_with_the_end_of_a_row(): void
    {
        foreach (['p1,Alex Example,Example,yes', 'p1,Alex Example,Example,Sample Institute (example),'] as $row) {
            $this->assertSame(1, $this->people($row."\n", true)[0]);
            $this->assertSame(1, $this->people($row."\n")[0]);
            $this->assertSame(0, Researcher::query()->count());
        }
        $whole = "p1,Alex Example,Example,Sample Institute (example),,yes\n";
        $this->assertSame(0, $this->people($whole, true)[0]);
        $this->assertSame(0, $this->people($whole)[0]);
        $this->assertSame('objected', Researcher::query()->sole()->state);
    }

    public function test_empty_rows_are_still_skipped_and_empty_last_cells_still_count(): void
    {
        Storage::disk('local')->put(MembershipKindsFile::PATH, "email,kind,honorary\n\n  \n,\n,,\nh@example.org,ordinary,\n");
        [$code, $out] = $this->run1('ern:import-membership-kinds', dry: true);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Would change: 1', $out);
        $this->assertStringContainsString('Problems: 0', $out);
    }

    /** Excel leaves out the empty end of many rows. The advice in docs/DEPLOY.md: a column that is filled in every row goes to the end. */
    public function test_the_advice_for_rows_shortened_by_a_spreadsheet_works(): void
    {
        Storage::disk('local')->put(MembershipKindsFile::PATH, "honorary,kind,email\n,ordinary,h@example.org\n");
        $this->assertSame(0, $this->run1('ern:import-membership-kinds', dry: true)[0]);
        $this->assertSame(0, $this->run1('ern:import-membership-kinds')[0]);
        $this->assertFalse(User::query()->sole()->honorary);
    }

    public function test_only_a_green_trial_run_of_the_same_file_opens_the_import(): void
    {
        $good = "p1,Alex Example,Example,,,\n";
        $refused = fn (string $rows) => $this->assertStringContainsString('There is no green trial run for exactly this file.', $this->people($rows)[1]);

        $refused($good);
        $this->people($good, true);
        $refused($good."p2,Sam Sample,Sample,,,\n");
        // A red trial run takes the note away, also one without a file.
        $this->assertSame(1, $this->people("p1,Alex Example\n", true)[0]);
        $refused($good);
        $this->people($good, true);
        Storage::disk('local')->delete(LiteraturePeopleFile::PATH);
        $this->assertSame(1, $this->run1('ern:import-literature', ['part' => 'people'], true)[0]);
        $refused($good);
        // Another version of the platform can have other rules.
        $this->people($good, true);
        config(['ern.version' => '20270102-100000-bbbbbbb']);
        $refused($good);
        config(['ern.version' => '20270101-100000-aaaaaaa']);
        $this->assertSame(0, Researcher::query()->count());

        $this->assertSame(0, $this->people($good)[0]);
        $this->assertSame(1, Researcher::query()->count());
        // Used up: the same file again needs a new trial run.
        $refused($good);
    }

    public function test_a_refused_or_failed_import_keeps_the_note(): void
    {
        $good = "p1,Alex Example,Example,,,\n";
        $this->people($good, true);
        $this->assertSame(1, $this->people("p1,Alex Example\n")[0]);
        $broken = true;
        DB::listen(function ($query) use (&$broken): void {
            if ($broken && preg_match('/^insert into .?researchers/', $query->sql)) {
                throw new \RuntimeException('broken');
            }
        });
        $this->assertStringContainsString('(RuntimeException). Nothing was imported.', $this->people($good)[1]);
        $broken = false;
        $this->assertSame(0, Researcher::query()->count());
        $this->assertSame(0, $this->people($good)[0]);
        $this->assertSame(1, Researcher::query()->count());
    }

    public function test_the_trial_run_of_one_part_does_not_open_another_one_and_outside_live_there_is_no_note(): void
    {
        $this->people("p1,Alex Example,Example,,,\n", true);
        $this->assertSame(['trial_run.imports/literature-people.csv'], SystemValue::query()->pluck('key')->all());

        $this->app['env'] = 'staging';
        config(['app.env' => 'staging']);
        Storage::disk('local')->put(MembershipKindsFile::PATH, "email,kind\nh@example.org,ordinary\n");
        $this->assertSame(1, $this->run1('ern:import-membership-kinds', dry: true)[0]);
        $this->assertSame(1, SystemValue::query()->count());
    }

    public function test_a_note_that_cannot_be_stored_makes_the_trial_run_red(): void
    {
        SystemValue::saving(fn () => throw new \RuntimeException('no secret text'));
        try {
            [$code, $out] = $this->people("p1,Alex Example,Example,,,\n", true);
        } finally {
            SystemValue::flushEventListeners();
        }
        $this->assertSame(1, $code);
        $this->assertStringContainsString('The result of the trial run could not be kept (RuntimeException). Start it again.', $out);
        $this->assertStringNotContainsString('no secret text', $out);
    }
}
