<?php

namespace Tests\Feature;

use App\Backup\SqlDumper;
use App\Models\Conference;
use App\Models\MembershipApplication;
use App\Models\News;
use App\Models\User;
use Database\Seeders\ContentSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** R0-12: the nightly database backup and the restore. */
class BackupTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('backups');
    }

    /** @return list<string> */
    private function backups(): array
    {
        return collect(Storage::disk('backups')->files())->sort()->values()->all();
    }

    /** A table name quoted as the database in use writes it. */
    private function q(string $name): string
    {
        return DB::getDriverName() === 'mysql' ? '`'.$name.'`' : '"'.$name.'"';
    }

    private function lines(string $file): string
    {
        return (string) gzdecode(Storage::disk('backups')->get($file));
    }

    public function test_the_backup_writes_a_dated_compressed_file_with_every_table(): void
    {
        $this->travelTo('2027-02-03 01:30:00');
        User::factory()->create(['first_name' => 'Ada']);

        $this->artisan('ern:backup-database')->assertSuccessful();

        $this->assertSame(['db-2027-02-03-013000.sql.gz'], $this->backups());
        $sql = $this->lines('db-2027-02-03-013000.sql.gz');
        $this->assertStringContainsString('CREATE TABLE '.$this->q('users'), $sql);
        $this->assertStringContainsString('INSERT INTO '.$this->q('users'), $sql);
        $this->assertStringContainsString('CREATE TABLE '.$this->q('migrations'), $sql);
    }

    public function test_session_and_cache_rows_are_left_out_but_their_tables_are_kept(): void
    {
        DB::table('sessions')->insert(['id' => 'abc', 'payload' => 'secret-session', 'last_activity' => 1]);
        DB::table('cache')->insert(['key' => 'k', 'value' => 'cached', 'expiration' => 1]);

        $this->artisan('ern:backup-database');
        $sql = $this->lines($this->backups()[0]);

        $this->assertStringContainsString('CREATE TABLE '.$this->q('sessions'), $sql);
        $this->assertStringNotContainsString('INSERT INTO '.$this->q('sessions'), $sql);
        $this->assertStringNotContainsString('INSERT INTO '.$this->q('cache'), $sql);
    }

    public function test_backups_older_than_30_days_are_deleted_and_nothing_else(): void
    {
        $disk = Storage::disk('backups');
        $disk->put('db-2027-01-01-023000.sql.gz', 'old');
        $disk->put('db-2027-01-05-023000.sql.gz', 'recent');
        $disk->put('notes.txt', 'not a backup');
        $this->travelTo('2027-02-03 02:30:00');

        $this->artisan('ern:backup-database')->expectsOutputToContain('Deleted 1 old backup(s).');

        $this->assertSame(['db-2027-01-05-023000.sql.gz', 'db-2027-02-03-023000.sql.gz', 'notes.txt'], $this->backups());
    }

    public function test_a_restore_brings_back_every_row_exactly_also_with_quotes_and_line_breaks(): void
    {
        (new News)->forceFill(['title' => "It's \"quoted\"", 'slug' => 'quoted', 'body' => "Line one\nLine 'two'\r\n\\ back slash, emoji 🎮, Ünïcode", 'summary' => 'Summary', 'status' => News::PUBLISHED, 'published_at' => now()])->save();
        $user = User::factory()->create(['first_name' => 'Ada', 'interests' => null]);
        $this->artisan('ern:backup-database');
        $backup = $this->backups()[0];

        News::query()->delete();
        $user->update(['first_name' => 'Changed']);
        $this->travel(1)->minutes();

        $this->artisan('ern:restore-backup', ['file' => $backup])->assertSuccessful();

        $news = News::sole();
        $this->assertSame("It's \"quoted\"", $news->title);
        $this->assertSame("Line one\nLine 'two'\r\n\\ back slash, emoji 🎮, Ünïcode", $news->body);
        $this->assertSame('Ada', $user->fresh()->first_name);
        $this->assertNull($user->fresh()->interests);
    }

    public function test_a_restore_saves_the_current_state_first(): void
    {
        $this->artisan('ern:backup-database');
        User::factory()->create(['first_name' => 'Added later']);
        $this->travel(1)->minutes();

        $this->artisan('ern:restore-backup', ['file' => 'latest'])->assertSuccessful();

        $this->assertCount(2, $this->backups());
        $this->assertStringContainsString(bin2hex('Added later'), $this->lines($this->backups()[1]));
        $this->assertSame(0, User::where('first_name', 'Added later')->count());
    }

    public function test_a_restore_does_not_bring_back_data_the_platform_had_already_deleted(): void
    {
        $this->travelTo('2027-01-01 10:00');
        MembershipApplication::factory()->create(['status' => MembershipApplication::DECLINED, 'decided_at' => now()]);
        $this->artisan('ern:backup-database');

        $this->travelTo('2027-02-15 10:00');
        $this->artisan('ern:delete-declined-applications');
        $this->assertDatabaseCount('membership_applications', 0);

        $this->artisan('ern:restore-backup', ['file' => 'db-2027-01-01-100000.sql.gz'])->assertSuccessful();

        $this->assertDatabaseCount('membership_applications', 0);
    }

    public function test_on_the_live_site_a_restore_needs_force(): void
    {
        $this->artisan('ern:backup-database');
        User::factory()->create(['first_name' => 'Stays']);
        $this->app['env'] = 'production';

        // Without a person to say yes (as over SSH or GitHub), the question is answered "no".
        $code = $this->withoutMockingConsoleOutput()->artisan('ern:restore-backup', ['file' => 'latest', '--no-interaction' => true]);
        $this->assertSame(1, $code);
        $this->assertSame(1, User::where('first_name', 'Stays')->count());

        $this->travel(1)->minutes();
        $this->assertSame(0, $this->artisan('ern:restore-backup', ['file' => 'latest', '--force' => true]));
        $this->assertSame(0, User::where('first_name', 'Stays')->count());
    }

    public function test_an_unknown_file_or_a_path_is_refused(): void
    {
        $this->artisan('ern:backup-database');
        User::factory()->create(['first_name' => 'Stays']);

        foreach (['db-1999-01-01-000000.sql.gz', '../app/private/x.sql.gz', '/etc/passwd'] as $file) {
            $this->artisan('ern:restore-backup', ['file' => $file])->expectsOutput('There is no such backup. Nothing was changed.')->assertFailed();
        }
        $this->assertSame(1, User::where('first_name', 'Stays')->count());
    }

    public function test_the_backup_runs_every_night_and_never_twice_at_once(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command ?? '', 'ern:backup-database'));

        $this->assertNotNull($event);
        $this->assertSame('0 3 * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(60, $event->expiresAt);
    }

    public function test_only_the_owner_can_read_a_backup(): void
    {
        $this->artisan('ern:backup-database');

        $this->assertSame('0600', substr(sprintf('%o', fileperms(Storage::disk('backups')->path($this->backups()[0]))), -4));
    }

    public function test_a_failed_backup_leaves_no_half_written_file(): void
    {
        $this->app->instance(SqlDumper::class, new class extends SqlDumper
        {
            public function dump($out): void
            {
                gzwrite($out, "INSERT INTO users VALUES ('personal data');\n");
                throw new \RuntimeException('disk full');
            }
        });

        try {
            $this->artisan('ern:backup-database');
            $this->fail('The backup should have failed.');
        } catch (\RuntimeException) {
        }

        $this->assertSame([], $this->backups());
    }

    public function test_a_restore_brings_back_more_rows_than_one_batch(): void
    {
        $rows = [];
        for ($i = 1; $i <= 2500; $i++) {
            $rows[] = ['kind' => 'Note', 'title' => 'Notice '.$i, 'body' => "Line one\nline 'two'", 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('notices')->insert($chunk);
        }
        $this->artisan('ern:backup-database')->assertSuccessful();
        DB::table('notices')->delete();

        $this->travel(1)->minutes();
        $this->artisan('ern:restore-backup', ['file' => $this->backups()[0]])->assertSuccessful();

        $this->assertSame(2500, DB::table('notices')->count());
        $this->assertSame("Line one\nline 'two'", DB::table('notices')->where('title', 'Notice 2500')->value('body'));
    }

    public function test_every_backup_ends_with_the_end_line(): void
    {
        $this->artisan('ern:backup-database')->assertSuccessful();

        $lines = array_values(array_filter(explode("\n", $this->lines($this->backups()[0]))));
        $this->assertSame(SqlDumper::END, end($lines));
    }

    public function test_a_cut_off_backup_is_refused_before_anything_changes(): void
    {
        User::factory()->create(['first_name' => 'Kept']);
        $this->artisan('ern:backup-database')->assertSuccessful();
        $complete = $this->lines($this->backups()[0]);

        // Cut off at a line boundary, as a full disk or a killed process would leave it.
        $lines = explode("\n", $complete);
        Storage::disk('backups')->put('db-2027-01-01-000000.sql.gz', gzencode(implode("\n", array_slice($lines, 0, intdiv(count($lines), 2)))."\n"));
        // And a file that is not even complete as a compressed file.
        Storage::disk('backups')->put('db-2027-01-02-000000.sql.gz', substr(gzencode($complete), 0, 200));

        foreach (['db-2027-01-01-000000.sql.gz', 'db-2027-01-02-000000.sql.gz'] as $file) {
            $this->artisan('ern:restore-backup', ['file' => $file])
                ->expectsOutput('The backup '.$file.' is incomplete or damaged. Nothing was changed.')
                ->assertFailed();
        }
        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertSame(1, User::where('first_name', 'Kept')->count());
        $this->assertCount(3, $this->backups(), 'No safety copy was needed, because nothing changed.');
    }

    public function test_a_backup_made_before_the_end_line_existed_can_still_be_restored(): void
    {
        $this->artisan('ern:backup-database')->assertSuccessful();
        $old = str_replace(SqlDumper::END."\n", '', $this->lines($this->backups()[0]));
        Storage::disk('backups')->put('db-2026-11-01-000000.sql.gz', gzencode($old));

        $this->travel(1)->minutes();
        $this->artisan('ern:restore-backup', ['file' => 'db-2026-11-01-000000.sql.gz'])->assertSuccessful();
    }

    public function test_half_written_files_left_by_a_killed_backup_are_deleted_after_a_day(): void
    {
        $disk = Storage::disk('backups');
        $disk->put('db-2027-02-01-030000.sql.gz.part', 'killed two days ago');
        $disk->put('db-2027-02-03-020000.sql.gz.part', 'maybe still being written');
        $this->travelTo('2027-02-03 03:00:00');

        $this->artisan('ern:backup-database')->assertSuccessful();

        $this->assertSame(['db-2027-02-03-020000.sql.gz.part', 'db-2027-02-03-030000.sql.gz'], $this->backups());
    }

    public function test_a_failed_restore_keeps_the_maintenance_page_and_names_the_safety_copy(): void
    {
        User::factory()->create(['first_name' => 'Before']);
        // A complete file whose statement fails only while it is restored.
        Storage::disk('backups')->put('db-2027-01-01-000000.sql.gz', gzencode("INSERT INTO table_that_does_not_exist VALUES (1);\n".SqlDumper::END."\n"));

        try {
            $this->artisan('ern:restore-backup', ['file' => 'db-2027-01-01-000000.sql.gz'])
                ->expectsOutputToContain('The site stays on the maintenance page.')
                ->expectsOutputToContain('To go back to the state before, restore db-')
                ->assertFailed();

            $this->assertTrue(app()->isDownForMaintenance());
            $safety = collect($this->backups())->reject(fn ($f) => $f === 'db-2027-01-01-000000.sql.gz')->sole();
            $this->assertStringContainsString(bin2hex('Before'), $this->lines($safety));

            // The safety copy brings the state back.
            $this->travel(1)->minutes();
            $this->artisan('ern:restore-backup', ['file' => $safety])->assertSuccessful();
            $this->assertSame(1, User::where('first_name', 'Before')->count());
            $this->assertFalse(app()->isDownForMaintenance());
        } finally {
            $this->artisan('up');
        }
    }

    public function test_a_failed_safety_copy_changes_nothing_and_brings_the_site_back_up(): void
    {
        $this->artisan('ern:backup-database');
        $backup = $this->backups()[0];
        User::factory()->create(['first_name' => 'Stays']);
        $this->app->instance(SqlDumper::class, new class extends SqlDumper
        {
            public function dump($out): void
            {
                throw new \RuntimeException('disk full');
            }
        });

        $this->artisan('ern:restore-backup', ['file' => $backup])
            ->expectsOutputToContain('The safety copy could not be saved')
            ->assertFailed();

        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertSame(1, User::where('first_name', 'Stays')->count());
    }

    public function test_automatic_timestamps_keep_their_value_through_a_restore(): void
    {
        DB::table('member_admin_log')->insert(['action' => 'list_exported', 'detail' => 'rows:3', 'created_at' => '2026-01-15 09:30:00']);
        $this->artisan('ern:backup-database');
        $this->travel(1)->minutes();

        $this->artisan('ern:restore-backup', ['file' => $this->backups()[0]])->assertSuccessful();

        $this->assertSame('2026-01-15 09:30:00', (string) DB::table('member_admin_log')->value('created_at'));
    }

    public function test_the_restore_takes_only_real_backup_files(): void
    {
        Storage::disk('backups')->put('notes.txt', 'INSERT INTO users VALUES (1);');
        Storage::disk('backups')->put('db-2027-01-01-000000.sql.gz.part', 'half');

        foreach (['notes.txt', 'db-2027-01-01-000000.sql.gz.part', 'latest'] as $file) {
            $this->artisan('ern:restore-backup', ['file' => $file])->expectsOutput('There is no such backup. Nothing was changed.')->assertFailed();
        }
        $this->assertFalse(app()->isDownForMaintenance());
    }

    public function test_structured_conference_data_survives_a_restore(): void
    {
        $this->seed(ContentSeeder::class);
        $conference = Conference::firstOrFail();
        $facts = $conference->facts;
        $dates = $conference->key_dates;
        $this->artisan('ern:backup-database');
        $conference->update(['facts' => [], 'key_dates' => []]);
        $this->travel(1)->minutes();

        $this->artisan('ern:restore-backup', ['file' => $this->backups()[0]])->assertSuccessful();

        $this->assertEquals($facts, $conference->fresh()->facts);
        $this->assertEquals($dates, $conference->fresh()->key_dates);
    }

    public function test_backups_are_kept_where_the_site_never_serves_them(): void
    {
        $this->assertSame(storage_path('app/backups'), config('filesystems.disks.backups.root'));
        $this->assertArrayNotHasKey('serve', config('filesystems.disks.backups'));
    }
}
