<?php

namespace Tests\Feature;

use App\Atlas\Objection;
use App\Atlas\People;
use App\Atlas\PeopleDesk;
use App\Backup\SqlDumper;
use App\Models\PublicationReport;
use App\Models\Researcher;
use App\Models\User;
use App\Teaching\WithdrawalRecord;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\MakesAtlas;
use Tests\Support\MakesLiteratureFiles;
use Tests\TestCase;

/**
 * R9-14: whoever objected to being named in the atlas after the backup is taken out again by a restore. The backup is made on
 * 1 December 2028, 12:00 UTC. Invented people only. The restore runs the real commands.
 */
class RestoreObjectionsTest extends TestCase
{
    use DatabaseMigrations;
    use MakesAtlas, MakesLiteratureFiles {
        MakesLiteratureFiles::person as row;
        MakesAtlas::person insteadof MakesLiteratureFiles;
    }

    private const COUNTS = 'Objections to the atlas applied again: %d. Objections that found nobody: %d. People to check again: %d.';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('backups');
        Storage::fake('local');
        $this->travelTo('2028-12-01 12:00:00');
    }

    private function backup(): string
    {
        $this->artisan('ern:backup-database')->assertSuccessful();
        $file = collect(Storage::disk('backups')->files())->sort()->last();
        $this->travel(1)->hours();

        return $file;
    }

    private function restore(string $file, int $code = 0): string
    {
        $this->travel(1)->minutes();
        $buffer = new BufferedOutput;
        $this->assertSame($code, Artisan::call('ern:restore-backup', ['file' => $file], $buffer));

        return $buffer->fetch();
    }

    private function record(): string
    {
        return config('ern.withdrawal_folder').'/researchers-2028-12.txt';
    }

    /** @param  list<array{string, Researcher|int, string}>  $lines  time, person or creation time, word */
    private function lines(array $lines, int $id): void
    {
        File::ensureDirectoryExists(dirname($this->record()));
        File::put($this->record(), implode('', array_map(fn (array $line) => strtotime($line[0].' UTC').' researcher '.$id.' '.(is_int($line[1]) ? $line[1] : $line[1]->created_at->getTimestamp()).' '.$line[2]."\n", $lines)));
    }

    /** @return array{string, int, ?string} */
    private function standing(Researcher $person): array
    {
        return [$person->fresh()->state, DB::table('work_researchers')->where('researcher_id', $person->id)->count(), $person->fresh()->institution];
    }

    public function test_somebody_who_objected_after_the_backup_is_named_nowhere_and_has_no_works(): void
    {
        $person = $this->person('Alex Example');
        $this->person('Kim Sample');
        $file = $this->backup();
        Objection::store($person);
        $before = file_get_contents($this->record());
        $this->travel(2)->days();

        $atCleanUp = null;
        DB::listen(function ($query) use (&$atCleanUp, $person): void {
            if ($atCleanUp === null && app()->isDownForMaintenance() && preg_match('/^delete from .researchers./', $query->sql)) {
                $atCleanUp = DB::table('researchers')->where('id', $person->id)->value('state');
            }
        });
        $output = $this->restore($file);

        $this->assertSame([Researcher::OBJECTED, 0, null], $this->standing($person));
        $this->assertSame(Researcher::OBJECTED, $atCleanUp, 'Before the clean-up.');
        // The time of the objection, not of the restore.
        $this->assertSame('2028-12-01 13:00:00', $person->fresh()->objected_at->format('Y-m-d H:i:s'));
        $this->assertNull(People::find($person->slug));
        $this->assertSame(['Kim Sample'], People::public()->pluck('name')->all());
        $this->build(quick: true);
        $this->assertSame(['Kim Sample'], array_column($this->file('meta')['people'], 0));
        $this->assertStringNotContainsString('Alex Example', json_encode($this->file('meta')['people']));
        $this->assertStringContainsString(sprintf(self::COUNTS, 1, 0, 0), $output);
        $this->assertStringContainsString('Atlas: changes made after the backup date are lost.', $output);
        $this->assertStringNotContainsString('Some objections belong to people', $output);
        $this->assertStringNotContainsString('older than the record of objections', $output);
        $this->assertDatabaseHas('database_log', ['action' => 'person_objected', 'actor_id' => null, 'detail' => 'person '.$person->id.', 4 works']);
        $this->assertSame($before, file_get_contents($this->record()), 'The restore writes nothing to the record.');
    }

    public function test_a_wish_that_was_open_in_the_backup_is_closed_when_the_person_is_taken_out_again(): void
    {
        [$person, $other] = [$this->person('Alex Example'), $this->person('Kim Sample')];
        foreach ([$person, $other] as $one) {
            (new PublicationReport)->forceFill(['about' => PublicationReport::OBJECTION, 'researcher_id' => $one->id, 'status' => PublicationReport::OPEN])->save();
        }
        $file = $this->backup();
        Objection::store($person);
        $this->restore($file);

        $this->assertSame([Researcher::OBJECTED, 0, null], $this->standing($person));
        $this->assertSame([$person->id => PublicationReport::DONE, $other->id => PublicationReport::OPEN], PublicationReport::orderBy('id')->pluck('status', 'researcher_id')->all());
    }

    public function test_an_objection_through_the_people_file_survives_and_a_later_import_does_not_bring_the_person_back(): void
    {
        $this->imported('people', [$this->row()]);
        $this->imported('works', [$this->work(['people' => 'p1001'])]);
        $file = $this->backup();
        $this->imported('people', [$this->row(['objected' => 'yes'])]);
        $this->assertStringContainsString(sprintf(self::COUNTS, 1, 0, 0), $this->restore($file));
        $this->imported('people', [$this->row()]);
        $this->imported('works', [$this->work(['people' => 'p1001'])]);
        $this->assertSame([Researcher::OBJECTED, 0, null], $this->standing($this->p('p1001')));
    }

    /** Why the import writes no line for them. */
    public function test_a_person_who_came_in_as_objected_never_needs_a_line(): void
    {
        $before = $this->backup();
        $this->imported('people', [$this->row(['objected' => 'yes'])]);
        $after = $this->backup();
        $this->assertStringContainsString(sprintf(self::COUNTS, 0, 0, 0), $this->restore($after));
        $this->assertSame(Researcher::OBJECTED, $this->p('p1001')->state);
        $output = $this->restore($before);
        $this->assertStringContainsString(sprintf(self::COUNTS, 0, 0, 0), $output);
        // Nobody is counted, so the warning about the people file must not depend on the count.
        $this->assertStringContainsString('Do not import the people file again before everybody who objected is marked in it', $output);
        $this->assertSame(0, Researcher::count());
    }

    /** The limit that docs/DEPLOY.md describes: the row is gone, and the works are with the old person again. */
    public function test_somebody_who_was_separated_after_the_backup_and_objected_is_counted_as_missing(): void
    {
        $person = $this->person('Alex Example');
        $file = $this->backup();
        $keys = PeopleDesk::works($person)['works']->pluck('key')->take(3)->all();
        $new = app(PeopleDesk::class)->separate($person->id, $keys, ['name' => 'Alex Example', 'family_name' => 'Example', 'institution' => null], PeopleDesk::stamp($person->fresh()), User::factory()->create());
        $other = Researcher::query()->whereKeyNot($person->id)->sole();
        $this->assertNotSame(PeopleDesk::OLD_PAGE, $new['message']);
        Objection::store($other);

        $output = $this->restore($file);
        $this->assertStringContainsString(sprintf(self::COUNTS, 0, 1, 0), $output);
        $this->assertStringContainsString('or they had been separated from somebody after it', $output);
        $this->assertSame([Researcher::SHOWN, 4], array_slice($this->standing($person), 0, 2));
    }

    public function test_a_shown_line_never_shows_anybody_and_is_counted(): void
    {
        $lead = User::factory()->create();
        $person = Researcher::factory()->held()->withWorks(4)->create();
        $file = $this->backup();
        app(PeopleDesk::class)->show($person->id, PeopleDesk::stamp($person->fresh()), $lead);
        $this->assertSame(Researcher::SHOWN, $person->fresh()->state);
        $this->assertStringContainsString(sprintf(self::COUNTS, 0, 0, 1), $this->restore($file));
        $this->assertSame([Researcher::HELD, 4], array_slice($this->standing($person), 0, 2));
    }

    public function test_a_shown_line_after_an_objection_does_not_cancel_it(): void
    {
        $person = $this->person('Alex Example');
        $file = $this->backup();
        $this->lines([['2028-12-01 12:30:00', $person, 'objected'], ['2028-12-01 12:40:00', $person, 'shown'], ['2028-12-01 12:50:00', $person, 'objected']], $person->id);
        $this->assertStringContainsString(sprintf(self::COUNTS, 1, 0, 0), $this->restore($file));
        $this->assertSame('2028-12-01 12:30:00', $person->fresh()->objected_at->format('Y-m-d H:i:s'));
    }

    public function test_another_creation_time_or_a_missing_person_is_counted_and_nobody_is_touched(): void
    {
        $person = $this->person('Alex Example');
        $file = $this->backup();
        $this->lines([['2028-12-01 12:30:00', 1767000000, 'objected'], ['2028-12-01 12:30:00', 1767000001, 'shown']], $person->id);
        $late = $this->person('Kim Late');
        Objection::store($late);
        $output = $this->restore($file);
        $this->assertStringContainsString(sprintf(self::COUNTS, 0, 2, 0), $output);
        $this->assertStringContainsString('Some objections belong to people who are not in this backup: they came in after it', $output);
        $this->assertSame([Researcher::SHOWN, 4], array_slice($this->standing($person), 0, 2));
    }

    public function test_the_margin_before_the_backup_is_five_minutes(): void
    {
        $person = $this->person('Alex Example');
        $file = $this->backup();
        $this->lines([['2028-12-01 11:54:00', $person, 'objected']], $person->id);
        $this->restore($file);
        $this->assertSame(Researcher::SHOWN, $person->fresh()->state);
        $this->lines([['2028-12-01 11:56:00', $person, 'objected']], $person->id);
        $this->restore($file);
        $this->assertSame(Researcher::OBJECTED, $person->fresh()->state);
    }

    public function test_a_deleted_row_comes_back_taken_out(): void
    {
        $person = $this->person('Alex Example');
        $file = $this->backup();
        Objection::store($person);
        app(PeopleDesk::class)->delete($person->id, PeopleDesk::stamp($person->fresh()), User::factory()->create());
        $this->assertNull($person->fresh());
        $this->assertStringContainsString('A person\'s row that an admin deleted is back too', $this->restore($file));
        $this->assertSame([Researcher::OBJECTED, 0, null], $this->standing($person));
    }

    public function test_a_damaged_file_stops_the_restore_before_anything_changes(): void
    {
        $person = $this->person('Alex Example');
        $file = $this->backup();
        Objection::store($person);
        File::append($this->record(), "Alex Example objected\n");
        $output = $this->restore($file, 1);
        $this->assertStringContainsString('is damaged. Nothing was changed.', $output);
        $this->assertStringNotContainsString('Alex', $output);
        $this->assertSame(Researcher::OBJECTED, $person->fresh()->state);
        $this->assertFalse(app()->isDownForMaintenance());
    }

    public function test_a_cut_off_last_line_is_skipped_and_the_rest_is_applied(): void
    {
        $person = $this->person('Alex Example');
        $file = $this->backup();
        Objection::store($person);
        File::append($this->record(), '1859290000 researcher 9 18');
        $this->assertStringContainsString(sprintf(self::COUNTS, 1, 0, 0), $this->restore($file));
    }

    public function test_a_second_restore_after_a_failed_one_applies_the_objection(): void
    {
        $person = $this->person('Alex Example');
        $file = $this->backup();
        Objection::store($person);
        $real = app(SqlDumper::class);
        $this->mock(SqlDumper::class, function ($mock) use ($real): void {
            $mock->shouldReceive('verify')->andReturnUsing(fn ($in) => $real->verify($in));
            $mock->shouldReceive('dump')->andReturnUsing(fn (...$all) => $real->dump(...$all));
            $mock->shouldReceive('isEmpty')->andReturnFalse();
            $mock->shouldReceive('restore')->once()->andThrow(new \RuntimeException('broken'));
        });
        $this->restore($file, 1);
        $this->assertTrue(app()->isDownForMaintenance());
        $this->app->instance(SqlDumper::class, $real);
        Artisan::call('migrate', ['--force' => true]);
        $this->assertStringContainsString(sprintf(self::COUNTS, 1, 0, 0), $this->restore($file));
        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertSame(Researcher::OBJECTED, $person->fresh()->state);
    }

    public function test_the_old_backup_sentence(): void
    {
        $file = $this->backup();
        $this->travel(WithdrawalRecord::KEEP_DAYS)->days();
        $this->assertStringContainsString('The backup is older than the record of objections to the atlas. Compare the people with the board\'s mailbox', $this->restore($file));
    }

    public function test_no_name_key_or_orcid_in_the_record_the_output_or_the_log(): void
    {
        $logged = '';
        Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$logged): void {
            $logged .= $line->message.json_encode($line->context);
        });
        $person = $this->person('Alex Secretname');
        $person->forceFill(['literature_key' => 'keysecret', 'orcid' => '0000-0002-1825-0097'])->save();
        $file = $this->backup();
        Objection::store($person);
        $all = $this->restore($file).$logged.file_get_contents($this->record()).json_encode(DB::table('database_log')->get());
        foreach (['Secretname', 'keysecret', '1825-0097'] as $secret) {
            $this->assertStringNotContainsString($secret, $all);
        }
    }
}
