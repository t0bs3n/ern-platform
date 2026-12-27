<?php

namespace Tests\Feature\Console;

use App\Atlas\BuildStatus;
use App\Atlas\ImportPeople;
use App\Atlas\LiteraturePeopleFile;
use App\Atlas\Objection;
use App\Atlas\People;
use App\Atlas\PeopleDesk;
use App\Backup\UnfinishedRestore;
use App\Enums\Role;
use App\Models\DatabaseLog;
use App\Models\Publication;
use App\Models\Researcher;
use App\Models\SystemValue;
use App\Models\User;
use App\Teaching\WithdrawalRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MakesLiteratureFiles;
use Tests\TestCase;

/** R9-09: ern:import-literature people. Everybody here is invented. */
class ImportLiteraturePeopleTest extends TestCase
{
    use MakesLiteratureFiles;
    use RefreshDatabase;

    private const ORCID = '0000-0002-1825-0097';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo('2026-12-24 12:00');
    }

    public function test_the_invented_file_brings_people_with_key_orcid_and_address(): void
    {
        $output = $this->imported('people', [
            $this->person(['orcid' => self::ORCID]),
            $this->person(['person' => 'p1002', 'name' => 'Sam B. Sample', 'family_name' => 'Sample', 'institution' => '']),
            $this->person(['person' => 'p1003', 'name' => 'Kim van der Test', 'family_name' => 'van der Test', 'institution' => 'Test Institute (example)', 'objected' => 'yes']),
        ]);

        $alex = $this->p('p1001');
        $this->assertSame(['alex-example', self::ORCID, 'University of Example (example)', 'shown', 'example a'], [$alex->slug, $alex->orcid, $alex->institution, $alex->state, $alex->match_name]);
        $this->assertNotNull($alex->created_at);
        $this->assertNull($this->p('p1002')->institution);
        $kim = $this->p('p1003');
        $this->assertSame(['objected', null, 'Kim van der Test'], [$kim->state, $kim->institution, $kim->name]);
        $this->assertNotNull($kim->objected_at);
        $this->assertStringContainsString('New people: 3', $output);
        $this->assertStringContainsString('Objections in this file that are new: 1', $output);
        $this->assertSame('people: 2 new, 1 objected', $this->logged());
        Storage::disk('local')->assertMissing(LiteraturePeopleFile::PATH);
    }

    /** R9-25: the link is the member's own. Only an objection empties it. */
    public function test_the_link_of_a_member_stays_through_an_import(): void
    {
        $this->imported('people', [$this->person()]);
        $member = User::factory()->create(['listed_in_directory' => true]);
        $other = User::factory()->create(['first_name' => 'Alex', 'last_name' => 'Example', 'listed_in_directory' => true]);
        $link = fn (User $user) => DB::table('users')->where('id', $user->id)->value('researcher_id');
        DB::table('users')->where('id', $member->id)->update(['researcher_id' => $this->p('p1001')->id]);
        $this->imported('people', [$this->person(['institution' => 'Another Institute (example)']), $this->person(['person' => 'p1002', 'name' => 'Sam Sample', 'family_name' => 'Sample'])]);
        $this->assertSame([$this->p('p1001')->id, null], [$link($member), $link($other)]);
        $this->imported('people', [$this->person(['objected' => 'yes'])]);
        $this->assertNull($link($member));
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function wrong(): array
    {
        return [
            'no id' => [['person' => ''], 'person id missing'],
            'id with a capital' => [['person' => 'P1'], 'person id not in the form'],
            'id too long' => [['person' => str_repeat('a', 33)], 'person id not in the form'],
            'no name' => [['name' => ''], 'name missing'],
            'long name' => [['name' => str_repeat('a', 151)], 'name too long'],
            'name of digits' => [['name' => '12'], 'name without letters'],
            'family name first' => [['name' => 'Example, Alex'], 'comma in name'],
            'title' => [['name' => 'Dr. Alex Example'], 'title in name'],
            'no family name' => [['family_name' => ''], 'family name missing'],
            'long family name' => [['family_name' => str_repeat('a', 101)], 'family name too long'],
            'family name of signs' => [['family_name' => '--'], 'family name without letters'],
            'long institution' => [['institution' => str_repeat('a', 201)], 'institution too long'],
            'orcid with address' => [['orcid' => 'https://orcid.org/'.self::ORCID], 'ORCID not in the form'],
            'objected no' => [['objected' => 'no'], 'objected not yes or empty'],
            'control character' => [['name' => "Alex\x07 Example"], 'control character in a field'],
            'line break' => [['name' => "Alex\nExample"], 'line break in name'],
            'html' => [['institution' => '<b>Example</b>'], 'HTML in institution'],
        ];
    }

    /** @param  array<string, string>  $change */
    #[DataProvider('wrong')]
    public function test_each_wrong_value_refuses_the_file(array $change, string $word): void
    {
        [$code, $output] = $this->import('people', [$this->person(['person' => 'p1']), $this->person($change + ['person' => 'p2'])]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString("Problems: 1\nRow 3: ".$word."\n", $output);
        $this->assertSame(0, Researcher::count());
        $this->assertNull($this->logged());
        Storage::disk('local')->assertExists(LiteraturePeopleFile::PATH);
    }

    public function test_an_id_or_orcid_twice_in_the_file_refuses_it(): void
    {
        [, $output] = $this->import('people', [$this->person(['orcid' => self::ORCID]), $this->person(), $this->person(['person' => 'p2', 'orcid' => self::ORCID])]);
        $this->assertStringContainsString("Row 3: person twice in the file\nRow 4: ORCID twice in the file\n", $output);
        $this->assertSame(0, Researcher::count());
    }

    public function test_another_column_or_a_missing_one_refuses_the_file(): void
    {
        Storage::disk('local')->put(LiteraturePeopleFile::PATH, "person,name,family_name,institution,orcid,objected,email\n");
        $this->assertStringContainsString('(column 7)', $this->start('people')[1]);
        Storage::disk('local')->put(LiteraturePeopleFile::PATH, "person,name,family_name,institution,orcid\n");
        $this->assertStringContainsString('The first row must name the columns person,', $this->start('people')[1]);
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $file = [$this->person(['orcid' => self::ORCID]), $this->person(['person' => 'p2', 'name' => 'A. Example']), $this->person(['person' => 'p3', 'name' => 'Kim Test', 'family_name' => 'Test', 'objected' => 'yes'])];
        $this->imported('people', $file);
        $before = $this->everything();

        $this->travelTo('2026-12-30 12:00');
        $output = $this->imported('people', $file);

        $this->assertSame($before, $this->everything());
        $this->assertStringContainsString('Known people without changes: 3', $output);
        Storage::disk('local')->assertMissing(LiteraturePeopleFile::PATH);
    }

    public function test_somebody_who_objected_does_not_come_back_by_key(): void
    {
        $this->imported('people', [$this->person()]);
        Objection::store($this->p('p1001'));

        $this->imported('people', [$this->person(['name' => 'Alexandra Example'])]);

        $alex = $this->p('p1001');
        $this->assertSame(['objected', 'Alex Example', null], [$alex->state, $alex->name, $alex->institution]);
        $this->assertSame(1, Researcher::count());
    }

    public function test_somebody_who_objected_does_not_come_back_by_orcid_under_another_key(): void
    {
        $this->imported('people', [$this->person(['orcid' => self::ORCID])]);
        Objection::store($this->p('p1001'));

        $this->imported('people', [$this->person(['person' => 'p9', 'orcid' => self::ORCID])]);

        $this->assertSame(1, Researcher::count());
        $this->assertSame('objected', $this->p('p9')->state);
    }

    public function test_somebody_who_objected_does_not_come_back_by_name_and_is_held(): void
    {
        $this->imported('people', [$this->person()]);
        Objection::store($this->p('p1001'));

        $output = $this->imported('people', [$this->person(['person' => 'p9', 'name' => 'A. Example']), $this->person(['person' => 'p10', 'name' => 'Bo Example'])]);

        $this->assertSame('held', $this->p('p9')->state);
        $this->assertFalse(People::isPublic($this->p('p9')));
        $this->assertSame('shown', $this->p('p10')->state);
        $this->assertStringContainsString('could be somebody who objected: 1', $output);
        // Whoever is held is only counted: a row number would name them.
        $this->assertDoesNotMatchRegularExpression('/^Of these held.*row/m', $output);
    }

    public function test_the_order_of_rows_does_not_matter_for_an_objection_in_the_file(): void
    {
        $this->imported('people', [$this->person(['person' => 'p1', 'name' => 'A. Example']), $this->person(['person' => 'p2', 'objected' => 'yes'])]);

        $this->assertSame(['held', 'objected'], [$this->p('p1')->state, $this->p('p2')->state]);
    }

    public function test_a_released_person_is_not_held_again(): void
    {
        $file = [$this->person(['person' => 'p1', 'name' => 'A. Example']), $this->person(['person' => 'p2', 'objected' => 'yes'])];
        $this->imported('people', $file);
        $this->p('p1')->forceFill(['state' => Researcher::SHOWN])->save();

        $this->imported('people', $file);
        $this->assertSame('shown', $this->p('p1')->state);
    }

    public function test_objected_in_the_file_removes_works_institution_and_place_at_once(): void
    {
        $this->imported('people', [$this->person(), $this->person(['person' => 'p2', 'name' => 'Alexis Example'])]);
        $alex = $this->p('p1001');
        $alex->forceFill(['map_x' => 1.5, 'map_y' => 2.5])->save();
        $work = Publication::factory()->create();
        $work->setPeople([$alex->id]);

        $output = $this->imported('people', [$this->person(['objected' => 'Yes'])]);

        $alex->refresh();
        $this->assertSame(['objected', null, null, null], [$alex->state, $alex->institution, $alex->map_x, $alex->map_y]);
        $this->assertSame(0, DB::table('work_researchers')->count());
        $this->assertStringContainsString('name fits a new objection: 1.', $output);
        $this->assertSame('shown', $this->p('p2')->state);

        // The time of the objection never changes.
        $time = $alex->objected_at->toDateTimeString();
        $this->travelTo('2027-01-10 12:00');
        $this->assertStringNotContainsString('fits a new objection', $this->imported('people', [$this->person(['objected' => 'yes'])]));
        $this->assertSame($time, Objection::store($alex)->objected_at->toDateTimeString());
    }

    public function test_an_objection_holds_when_the_row_has_another_name(): void
    {
        $this->imported('people', [$this->person()]);
        $this->imported('people', [$this->person(['name' => 'Kim Test', 'family_name' => 'Test', 'objected' => 'yes']), $this->person(['person' => 'p2', 'name' => 'K. Test', 'family_name' => 'Test'])]);

        $this->assertSame(['objected', 'held'], [$this->p('p1001')->state, $this->p('p2')->state]);
    }

    public function test_both_names_of_somebody_who_objects_are_compared(): void
    {
        // Married, and objects under the new name: the old one holds somebody new as well.
        $this->imported('people', [$this->person(['name' => 'Ada Example-Sample', 'family_name' => 'Example-Sample']), $this->person(['person' => 'p5', 'name' => 'Ada Example'])]);
        $output = $this->imported('people', [
            $this->person(['name' => 'Ada Miller', 'family_name' => 'Miller', 'objected' => 'yes']),
            $this->person(['person' => 'p2', 'name' => 'Ada Example']),
            $this->person(['person' => 'p3', 'name' => 'A. Miller', 'family_name' => 'Miller']),
            $this->person(['person' => 'p4', 'name' => 'Bo Miller', 'family_name' => 'Miller']),
        ]);
        $this->assertSame(['held', 'held', 'shown'], [$this->p('p2')->state, $this->p('p3')->state, $this->p('p4')->state]);
        $this->assertStringContainsString('name fits a new objection: 1.', $output);
    }

    public function test_the_name_in_the_file_of_somebody_who_objected_earlier_is_compared_too(): void
    {
        $this->imported('people', [$this->person(['name' => 'Ada Example'])]);
        Objection::store($this->p('p1001'));
        $this->imported('people', [$this->person(['name' => 'Ada Miller', 'family_name' => 'Miller']), $this->person(['person' => 'p2', 'name' => 'Ada Miller', 'family_name' => 'Miller'])]);

        $this->assertSame(['objected', 'held'], [$this->p('p1001')->state, $this->p('p2')->state]);
    }

    public function test_an_objection_while_the_import_runs_counts(): void
    {
        foreach ([true, false] as $inTheFile) {
            Researcher::query()->delete();
            $this->imported('people', [$this->person()]);
            $rows = [3 => ['person' => 'p2', 'name' => 'A. Example', 'family_name' => 'Example', 'institution' => null, 'orcid' => null, 'objected' => false]];
            if ($inTheFile) {
                $rows[2] = ['person' => 'p1001', 'name' => 'Alex Example', 'family_name' => 'Example', 'institution' => null, 'orcid' => null, 'objected' => false];
            }
            $import = new ImportPeople;
            $plan = $import->plan($rows);
            Objection::store($this->p('p1001'));
            $import->write($plan);

            $this->assertSame(['objected', 'held'], [$this->p('p1001')->state, $this->p('p2')->state]);
        }
    }

    /** R9-14: only a known person needs a line. A backup holds a person who came in as objected like that, or not at all. */
    public function test_a_known_person_who_objects_in_the_file_gets_a_line_and_a_new_one_none(): void
    {
        $this->imported('people', [$this->person()]);
        $known = $this->p('p1001');
        $rows = [$this->person(['objected' => 'yes']), $this->person(['person' => 'p2', 'name' => 'Kim Sample', 'family_name' => 'Sample', 'objected' => 'yes'])];
        $this->import('people', $rows, dry: true);
        $this->import('people', [...$rows, $this->person(['person' => 'P3'])]);
        $this->assertSame([], (new WithdrawalRecord)->researcherEntries());

        $this->imported('people', $rows);
        $this->assertSame([[$known->id, 'objected']], array_map(fn (array $entry) => [$entry['id'], $entry['word']], (new WithdrawalRecord)->researcherEntries()));
    }

    public function test_an_import_keeps_the_lock_until_its_lines_are_written(): void
    {
        $this->imported('people', [$this->person()]);
        $free = $lines = null;
        DatabaseLog::created(function () use (&$free, &$lines): void {
            DB::afterCommit(function () use (&$free, &$lines): void {
                $lines = count((new WithdrawalRecord)->researcherEntries());
                $other = fopen(config('ern.restore_lock'), 'c');
                $free = flock($other, LOCK_EX | LOCK_NB);
                fclose($other);
            });
        });
        $this->imported('people', [$this->person(['objected' => 'yes'])]);
        $this->assertSame([1, false], [$lines, $free]);
        $after = fopen(config('ern.restore_lock'), 'c');
        $this->assertTrue(flock($after, LOCK_EX | LOCK_NB));
        fclose($after);
    }

    public function test_an_import_refuses_while_a_restore_runs_or_has_not_finished_and_keeps_the_file(): void
    {
        $lock = fopen(config('ern.restore_lock'), 'c');
        flock($lock, LOCK_EX);
        $this->assertSame([1, "A restore, an upload or another import is still running on the server. Wait ten minutes, then start again. Nothing was imported.\n"], $this->import('people', [$this->person()]));
        $this->assertSame(0, $this->import('people', [$this->person()], dry: true)[0], 'A trial run needs no lock.');
        fclose($lock);

        app(UnfinishedRestore::class)->begin(null);
        $this->assertSame([1, "A restore has not finished. Finish it first, see docs/DEPLOY.md. Nothing was imported.\n"], $this->import('people', [$this->person()]));
        app(UnfinishedRestore::class)->finish();
        $this->assertSame(0, Researcher::count());
        Storage::disk('local')->assertExists(LiteraturePeopleFile::PATH);
        $this->imported('people', [$this->person()]);
        $this->assertSame(1, Researcher::count());
    }

    /** R9-15: from then on everybody who hides an abstract waits until the import has ended. */
    public function test_an_objection_closes_the_atlas_only_after_everybody_else_is_written(): void
    {
        $this->imported('people', [$this->person(), $this->person(['person' => 'p2', 'name' => 'Sam Sample', 'family_name' => 'Sample'])]);
        $this->assertSame(0, $this->import('people', [
            $this->person(['objected' => 'yes']), $this->person(['person' => 'p2', 'name' => 'Sam Sample', 'family_name' => 'Sample', 'institution' => 'Test Institute (example)']),
            $this->person(['person' => 'p3', 'name' => 'A. Example']),
        ], dry: true)[0]);
        $steps = [];
        DB::listen(function ($query) use (&$steps): void {
            if (preg_match('/^(insert into|update) .?(researchers|system_values)/', $query->sql, $m)) {
                $steps[] = $m[2] === 'researchers' ? $m[1].' person' : 'close';
            }
        });
        $this->assertSame(0, Artisan::call('ern:import-literature', ['part' => 'people']));

        $this->assertSame(['update person', 'insert into person', 'update person', 'close'], array_slice($steps, 0, 4));
        $this->assertSame(['objected', 'shown', 'held'], [$this->p('p1001')->state, $this->p('p2')->state, $this->p('p3')->state]);
    }

    public function test_an_empty_objected_cell_never_lifts_an_objection(): void
    {
        $this->imported('people', [$this->person(['objected' => 'yes'])]);
        $this->imported('people', [$this->person(['orcid' => self::ORCID])]);

        $alex = $this->p('p1001');
        $this->assertSame(['objected', null, self::ORCID], [$alex->state, $alex->institution, $alex->orcid]);
    }

    public function test_key_and_orcid_of_two_people_refuse_the_file(): void
    {
        $this->imported('people', [$this->person(), $this->person(['person' => 'p2', 'name' => 'Bo Sample', 'family_name' => 'Sample', 'orcid' => self::ORCID])]);
        $before = $this->everything();

        [$code, $output] = $this->import('people', [$this->person(['orcid' => self::ORCID])]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Row 2: id and ORCID belong to two people', $output);

        [, $output] = $this->import('people', [$this->person(['person' => 'p2']), $this->person(['person' => 'p3', 'orcid' => self::ORCID])]);
        $this->assertStringContainsString('Row 3: two rows are one person', $output);
        $this->assertSame($before, $this->everything());
    }

    public function test_a_corrected_name_keeps_the_address_and_a_foreign_name_changes_nothing(): void
    {
        $this->imported('people', [$this->person()]);

        $this->imported('people', [$this->person(['name' => 'Alex B. Example', 'institution' => '', 'orcid' => self::ORCID])]);
        $alex = $this->p('p1001');
        $this->assertSame(['Alex B. Example', 'alex-example', 'University of Example (example)', self::ORCID], [$alex->name, $alex->slug, $alex->institution, $alex->orcid]);

        $before = $this->everything();
        $output = $this->imported('people', [$this->person(['name' => 'Kim Test', 'family_name' => 'Test'])]);
        $this->assertStringContainsString('check by hand before the works): rows 2', $output);
        $output = $this->imported('people', [$this->person(['orcid' => '0000-0001-5109-3700'])]);
        $this->assertStringContainsString('check by hand before the works): rows 2', $output);
        $this->assertSame($before, $this->everything());
    }

    public function test_the_trial_run_counts_held_people_and_writes_nothing(): void
    {
        $file = [$this->person(['person' => 'p1', 'name' => 'A. Example']), $this->person(['person' => 'p2', 'objected' => 'yes'])];
        $before = $this->everything();
        [$code, $output] = $this->import('people', $file, dry: true);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('Trial run: nothing was written.', $output);
        $this->assertStringContainsString('could be somebody who objected: 1', $output);
        $this->assertStringContainsString('holds real names', $output);
        $this->assertSame($before, $this->everything());
        Storage::disk('local')->assertExists(LiteraturePeopleFile::PATH);
    }

    public function test_two_people_with_one_name_get_two_addresses(): void
    {
        $this->imported('people', [$this->person(), $this->person(['person' => 'p2']), $this->person(['person' => 'p3'])]);
        $this->imported('people', [$this->person(['person' => 'p4'])]);

        $this->assertSame(['alex-example', 'alex-example-2', 'alex-example-3', 'alex-example-4'], Researcher::query()->orderBy('id')->pluck('slug')->all());
        $this->assertSame('alex-example-5', Researcher::uniqueSlug('Alex Example'));
    }

    public function test_ids_of_digits_only_work(): void
    {
        $file = [$this->person(['person' => '123']), $this->person(['person' => '0123', 'name' => 'Bo Sample', 'family_name' => 'Sample'])];
        $this->imported('people', $file);
        $this->assertStringContainsString('Known people without changes: 2', $this->imported('people', $file));
        $this->imported('works', [$this->work(['literature_id' => '77', 'people' => '0123; 123'])]);

        $this->assertSame(['Bo Sample', 'Alex Example'], $this->w('77')->researchers->pluck('name')->all());
    }

    public function test_no_name_in_the_output_or_the_log_also_after_a_database_error(): void
    {
        $file = [$this->person(['name' => 'Zebulon Quarkfield', 'family_name' => 'Quarkfield', 'orcid' => self::ORCID, 'institution' => 'Moonbase College (example)']),
            $this->person(['person' => 'p2', 'name' => 'Z. Quarkfield', 'family_name' => 'Quarkfield', 'objected' => 'yes'])];
        $texts = [$this->import('people', $file, dry: true)[1]];
        DB::listen(function ($query): void {
            if (str_starts_with($query->sql, 'insert into') && str_contains($query->sql, 'researchers')) {
                throw new \RuntimeException('Quarkfield');
            }
        });
        [$code, $output] = $this->start('people');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('The database refused rows 2 to 3 (RuntimeException). Nothing was imported.', $output);
        $this->assertSame(0, Researcher::count());
        Storage::disk('local')->assertExists(LiteraturePeopleFile::PATH);
        foreach ([...$texts, $output, (string) $this->logged()] as $text) {
            foreach (['Quarkfield', 'Zebulon', self::ORCID, 'Moonbase'] as $word) {
                $this->assertStringNotContainsStringIgnoringCase($word, $text);
            }
        }
    }

    public function test_an_unknown_part_is_refused_without_repeating_it(): void
    {
        [$code, $output] = [Artisan::call('ern:import-literature', ['part' => 'quarkfield']), Artisan::output()];
        $this->assertSame(1, $code);
        $this->assertSame("This part does not exist. Use people, works, abstracts or links.\n", $output);
    }

    /** R1-83: the same person twice in the data. The second entry gets the first one's name only after the objection. */
    public function test_a_known_person_whose_new_name_fits_an_objection_is_held(): void
    {
        $second = ['person' => 'p2', 'name' => 'Alexandra Sample', 'family_name' => 'Sample'];
        $this->imported('people', [$this->person(), $this->person($second), $this->person(['person' => 'p3', 'name' => 'Bo Test', 'family_name' => 'Test'])]);
        Objection::store($this->p('p1001'));
        $file = [$this->person(['person' => 'p2', 'name' => 'Alexandra Sample-Example', 'family_name' => 'Sample-Example']), $this->person(['person' => 'p3', 'name' => 'Bo C. Test', 'family_name' => 'Test'])];
        $objector = $this->p('p1001');
        $objector->forceFill(['name' => 'Alexandra Example', 'family_name' => 'Example'])->save();

        [, $trial] = $this->import('people', $file, dry: true);
        $this->assertSame('shown', $this->p('p2')->state);
        $epoch = SystemValue::where('key', BuildStatus::EPOCH)->value('value');
        $output = $this->imported('people', $file);
        // The files of the atlas that still name the person are closed at once.
        $this->assertNotSame($epoch, SystemValue::where('key', BuildStatus::EPOCH)->value('value'));

        foreach ([$trial, $output] as $text) {
            $this->assertStringContainsString('because their new name could be somebody who objected: 1.', $text);
            $this->assertStringNotContainsString('Alexandra', $text);
        }
        $this->assertSame(['held', 'shown'], [$this->p('p2')->state, $this->p('p3')->state]);
        $this->assertSame('Alexandra Sample-Example', $this->p('p2')->name);
        $this->assertFalse(People::isPublic($this->p('p2')));

        // Released by hand: the same file, and a small correction of the name, do not hold the person again.
        $this->travel(1)->minutes();
        $lead = User::factory()->withRoles(Role::DatabaseLead)->create();
        app(PeopleDesk::class)->show($this->p('p2')->id, PeopleDesk::stamp($this->p('p2')), $lead);
        $this->assertSame('shown', $this->p('p2')->state);
        $this->imported('people', $file);
        $this->imported('people', [$this->person(['person' => 'p2', 'name' => 'Alexandra B. Sample-Example', 'family_name' => 'Sample-Example'])]);
        $this->assertSame('shown', $this->p('p2')->state);
    }

    public function test_a_renamed_person_is_held_too_when_the_objection_comes_while_the_import_runs(): void
    {
        $this->imported('people', [$this->person(), $this->person(['person' => 'p2', 'name' => 'Kim Test', 'family_name' => 'Test'])]);
        $import = new ImportPeople;
        $this->p('p2')->forceFill(['name' => 'Alex Test', 'family_name' => 'Test'])->save();
        $plan = $import->plan([2 => ['person' => 'p2', 'name' => 'Alex Test-Example', 'family_name' => 'Test-Example', 'institution' => null, 'orcid' => null, 'objected' => false]]);
        $this->assertSame(0, $plan['counts']['held_again']);
        Objection::store($this->p('p1001'));

        $this->assertSame(1, $import->write($plan)['held_again']);
        $this->assertSame('held', $this->p('p2')->state);
    }

    /** R1-84: in the same second nobody knows what came first, so the person is held. */
    public function test_a_release_in_the_same_second_as_the_objection_does_not_count(): void
    {
        $this->freezeSecond();
        $short = fn (string $name): array => $this->person(['person' => 'p2', 'name' => $name, 'family_name' => 'Example']);
        $this->imported('people', [$this->person(), $short('A. Example')]);
        $objector = $this->p('p1001');
        $objector->forceFill(['name' => 'Alex Example', 'family_name' => 'Example'])->save();
        Objection::store($objector);
        $this->p('p2')->forceFill(['released_at' => now()])->save();

        $this->imported('people', [$short('Alex Example')]);
        $this->assertSame('held', $this->p('p2')->state);
    }

    /** R1-84: the short name fitted already, and the full one must not come back on its own. */
    public function test_a_short_name_that_becomes_the_full_name_of_somebody_who_objected_is_held(): void
    {
        $short = fn (string $name): array => $this->person(['person' => 'p2', 'name' => $name, 'family_name' => 'Example']);
        $this->imported('people', [$this->person(), $short('A. Example')]);
        $objector = $this->p('p1001');
        $objector->forceFill(['name' => 'Alex Example', 'family_name' => 'Example'])->save();
        Objection::store($objector);
        // Without a new name nothing changes: the page showed the similar name when the objection was entered.
        $this->imported('people', [$short('A. Example')]);
        $this->assertSame('shown', $this->p('p2')->state);

        [, $trial] = $this->import('people', [$short('Alex Example')], dry: true);
        $this->assertStringContainsString('because their new name could be somebody who objected: 1.', $trial);
        $this->imported('people', [$short('Alex Example')]);
        $this->assertSame('held', $this->p('p2')->state);

        // Another person after all. The next correction does not ask again, but a later objection does.
        $this->travel(1)->minutes();
        app(PeopleDesk::class)->show($this->p('p2')->id, PeopleDesk::stamp($this->p('p2')), User::factory()->withRoles(Role::DatabaseLead)->create());
        // The file still lists the person who objected, as it always does.
        $this->imported('people', [$this->person(), $short('Alex B. Example')]);
        $this->assertSame('shown', $this->p('p2')->state);

        $this->travel(1)->minutes();
        $this->imported('people', [$this->person(['person' => 'p3', 'name' => 'Alexa Example', 'family_name' => 'Example'])]);
        Objection::store($this->p('p3'));
        $this->imported('people', [$short('Alex C. Example')]);
        $this->assertSame('held', $this->p('p2')->state);
    }

    /** R1-93: a person whose row was deleted after the trial run does not come back unseen. */
    public function test_a_person_deleted_after_the_trial_run_does_not_come_back_unseen(): void
    {
        $this->imported('people', [$this->person()]);
        [$code, $output] = $this->import('people', [$this->person()], true);
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('New people: 0', $output);
        Researcher::query()->sole()->delete();
        $before = $this->everything();

        // The import alone, with the note of the trial run above.
        $code = Artisan::call('ern:import-literature', ['part' => 'people']);
        $output = Artisan::output();
        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('Since the trial run, something changed on the platform for the rows of this file. This run changed nothing, and the file stays on the server.', $output);
        $this->assertSame($before, $this->everything());
        Storage::disk('local')->assertExists($this->path('people'));
    }
}
