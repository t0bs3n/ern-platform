<?php

namespace Tests\Feature;

use App\Backup\BeforeRestore;
use App\Backup\SqlDumper;
use App\Backup\UnfinishedRestore;
use App\Enums\Role;
use App\Models\Conference;
use App\Models\LectureProposal;
use App\Models\RestoreRoleDifference;
use App\Models\SystemValue;
use App\Models\User;
use App\Teaching\ProposalDeleter;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/** R1-65: what a restore knows about the state before it survives a failed first try, and slides survive a wrong restore. Invented data only. */
class RestoreBeforeTest extends TestCase
{
    use DatabaseMigrations;

    private Conference $conference;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('backups');
        Storage::fake('local');
        Mail::fake();
        $this->travelTo('2027-02-03 01:30:00');
        User::factory()->withRoles(Role::Admin)->create();
        $this->conference = Conference::factory()->create();
        $this->next(101);
    }

    protected function tearDown(): void
    {
        Artisan::call('up');
        parent::tearDown();
    }

    private function next(int $number): void
    {
        $this->conference->forceFill(['submissions_next_number' => $number])->save();
    }

    private function backup(bool $keepAll = false): string
    {
        $this->artisan('ern:backup-database', ['--no-prune' => $keepAll])->assertSuccessful();
        $file = (string) collect(Storage::disk('backups')->files())->sort()->last();
        $this->travel(1)->minutes();

        return $file;
    }

    private function restore(string $file, int $code = 0): string
    {
        $buffer = new BufferedOutput;
        $result = Artisan::call('ern:restore-backup', ['file' => $file], $buffer);
        $out = $buffer->fetch();
        $this->assertSame($code, $result, $out);
        $this->travel(1)->minutes();

        return $out;
    }

    /** The same backup, but it breaks off after all its rows: the older conference is in the database already. */
    private function breaking(string $file): string
    {
        $sql = (string) gzdecode((string) Storage::disk('backups')->get($file));
        $broken = str_replace(SqlDumper::END, "INSERT INTO table_that_does_not_exist VALUES (1);\n".SqlDumper::END, $sql);
        $this->assertNotSame($sql, $broken);
        Storage::disk('backups')->put('db-2027-01-01-000000.sql.gz', (string) gzencode($broken));

        return 'db-2027-01-01-000000.sql.gz';
    }

    public function test_counters_and_roles_survive_a_failed_restore_and_a_second_try(): void
    {
        $back = User::factory()->withRoles(Role::Admin)->create();
        $file = $this->backup();
        $this->next(111);
        $back->roles()->where('role', Role::Admin->value)->delete();

        $this->restore($this->breaking($file), 1);
        $path = config('ern.restore_before');
        $this->assertSame('0600', substr(sprintf('%o', fileperms($path)), -4));
        $this->assertStringNotContainsString($back->email, (string) file_get_contents($path));
        $this->assertSame(101, $this->conference->fresh()->submissions_next_number, 'the half-filled database has the old counter');

        $out = $this->restore($file);

        $this->assertSame(111, $this->conference->fresh()->submissions_next_number);
        $this->assertSame([$back->id], RestoreRoleDifference::query()->pluck('member_id')->all());
        $this->assertFileDoesNotExist($path);
        $this->assertStringNotContainsString('The reference numbers and roles of before may not be known.', $out);
    }

    public function test_the_higher_counter_wins_and_another_conference_with_the_same_id_does_not_count(): void
    {
        $list = app(BeforeRestore::class);
        $created = $this->conference->created_at->getTimestamp();
        app(UnfinishedRestore::class)->begin(null);

        foreach ([[$created, 90, 101], [$created, 120, 120], [$created - 5, 90, 90]] as [$time, $kept, $expected]) {
            $list->write(['known' => true, 'numbers' => [$this->conference->id => ['created' => $time, 'next' => $kept]], 'roles' => []]);
            $this->assertSame($expected, $list->collect(true, true)['numbers'][$this->conference->id]['next']);
        }
    }

    public function test_a_damaged_list_stops_before_the_database_changes(): void
    {
        $file = $this->backup();
        app(UnfinishedRestore::class)->begin($file);
        Artisan::call('down');
        foreach (['', 'no list', '{"version":2,"known":true,"numbers":[],"roles":[]}', '{"version":1,"known":true,"numbers":{"1":5},"roles":[]}'] as $content) {
            file_put_contents(config('ern.restore_before'), $content);
            $this->next(555);

            $out = $this->restore($file, 1);

            $this->assertStringContainsString('The list '.basename(config('ern.restore_before')).', with the number counters and roles', $out);
            $this->assertStringContainsString('The database was not changed.', $out);
            $this->assertSame(555, $this->conference->fresh()->submissions_next_number);
            $this->assertTrue(app()->isDownForMaintenance());
        }
    }

    public function test_a_missing_list_is_said_and_every_role_holder_is_listed(): void
    {
        $file = $this->backup();
        app(UnfinishedRestore::class)->begin($file);
        Artisan::call('down');

        $out = $this->restore($file);

        $this->assertStringContainsString('The reference numbers and roles of before may not be known. Check every role on the System page', $out);
        $this->assertSame(1, RestoreRoleDifference::query()->count());
    }

    public function test_a_restore_on_a_site_that_was_down_without_a_mark_says_that_the_numbers_may_not_be_known(): void
    {
        $file = $this->backup();
        Artisan::call('down');

        $out = $this->restore($file);

        $this->assertStringContainsString('The reference numbers and roles of before may not be known.', $out);
        $this->assertStringContainsString('It is saved as unsure-', $out);
    }

    public function test_the_nightly_run_after_a_wrong_restore_leaves_slides_that_the_old_row_does_not_name(): void
    {
        $id = LectureProposal::factory()->create(['step' => 1, 'created_at' => now()->subMonths(13), 'step_changed_at' => now()->subMonths(13)])->id;
        $folder = 'teaching/proposals/'.$id.'/slides-';
        [$own, $newer] = [$folder.Str::random(40).'.pdf', $folder.Str::random(40).'.pdf'];
        foreach ([$own, $newer] as $path) {
            Storage::disk('local')->put($path, 'slides');
        }
        LectureProposal::query()->whereKey($id)->toBase()->update(['slides_path' => $own]);

        $this->artisan('ern:delete-old-proposals')->assertSuccessful();

        $this->assertNull(LectureProposal::find($id));
        $this->assertSame([$newer], Storage::disk('local')->allFiles('teaching/proposals'));
    }

    public function test_a_list_without_a_mark_does_not_count_and_goes_after_a_day(): void
    {
        $file = $this->backup();
        app(BeforeRestore::class)->write(['known' => false, 'numbers' => [$this->conference->id => ['created' => $this->conference->created_at->getTimestamp(), 'next' => 999]], 'roles' => []]);

        $this->restore($file);
        $this->assertSame(101, $this->conference->fresh()->submissions_next_number);

        app(BeforeRestore::class)->write(['known' => true, 'numbers' => [], 'roles' => []]);
        touch(config('ern.restore_before'), now()->subHours(20)->getTimestamp());
        $this->backup();
        $this->assertFileExists(config('ern.restore_before'));
        $this->travel(5)->hours();
        $this->backup();
        $this->assertFileDoesNotExist(config('ern.restore_before'));
    }

    public function test_newer_slides_survive_a_wrong_restore_and_its_undo_and_go_60_days_after_it_otherwise(): void
    {
        $slides = fn (LectureProposal $p) => 'teaching/proposals/'.$p->id.'/slides-'.Str::random(40).'.pdf';
        $proposal = LectureProposal::factory()->create(['step' => 1, 'created_at' => now()->subMonths(11), 'step_changed_at' => now()->subMonths(11)]);
        $file = $this->backup();

        // After the backup the speaker is active again and uploads slides.
        $path = $slides($proposal);
        Storage::disk('local')->put($path, 'slides');
        touch(Storage::disk('local')->path($path), now()->getTimestamp());
        $proposal->forceFill(['slides_path' => $path, 'step_changed_at' => now()])->save();
        $this->travel(45)->days();
        $safety = $this->backup(keepAll: true);

        $this->restore($file);
        $this->assertNull(LectureProposal::find($proposal->id));
        Storage::disk('local')->assertExists($path);

        // Not too early either: the days count from the restore, not from the upload.
        $this->travel(20)->days();
        $this->artisan('ern:delete-leftover-slides')->assertSuccessful();
        Storage::disk('local')->assertExists($path);

        $this->restore($safety);
        $this->assertSame($path, $proposal->fresh()?->slides_path);

        $this->restore($file);
        $this->travel(61)->days();
        $this->artisan('ern:delete-leftover-slides')->assertSuccessful();
        Storage::disk('local')->assertMissing($path);
    }

    /** R1-92: the whole way. A new proposal gets the number of one that is not in the restored backup, and is deleted as spam. */
    public function test_a_deletion_by_hand_after_a_wrong_restore_leaves_the_slides_that_its_undo_needs(): void
    {
        $file = $this->backup(true);
        $real = LectureProposal::factory()->create(['step' => 0]);
        $slides = 'teaching/proposals/'.$real->id.'/slides-'.str_repeat('a', 40).'.pdf';
        Storage::disk('local')->put($slides, 'real slides');
        $real->forceFill(['slides_path' => $slides, 'slides_ext' => 'pdf'])->save();

        $this->restore($file);
        $safety = (string) collect(Storage::disk('backups')->files())->sort()->last();
        $this->assertSame(0, LectureProposal::query()->count());
        $spam = LectureProposal::factory()->create(['id' => $real->id, 'step' => 0]);
        ProposalDeleter::delete($spam->id, '0', '', User::query()->firstOrFail()->id);
        $this->assertNull($spam->fresh());

        $this->restore($safety);
        $this->assertSame($slides, LectureProposal::query()->sole()->slides_path);
        $this->assertSame('real slides', Storage::disk('local')->get($slides));
    }

    /** R1-92: the database is another one now, so the numbers that a trial run has shown do not hold any more. */
    public function test_a_restore_deletes_the_notes_of_the_trial_runs(): void
    {
        SystemValue::put('trial_run.imports/members.csv', str_repeat('a', 64));
        SystemValue::put('trialrun', 'something else');
        $this->restore($this->backup(true));
        $this->assertSame(['trialrun'], SystemValue::query()->where('key', 'like', 'trial%')->pluck('key')->all());
    }
}
