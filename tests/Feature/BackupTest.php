<?php

namespace Tests\Feature;

use App\Assembly\Attendance;
use App\Assembly\CastBallot;
use App\Assembly\UnfinishedVotes;
use App\Backup\NewestBackup;
use App\Backup\SqlDumper;
use App\Backup\UnfinishedRestore;
use App\Console\Commands\BackupDatabase;
use App\Enums\Role;
use App\Mail\BackupFailed;
use App\Members\MemberSwitches;
use App\Models\Assembly;
use App\Models\AssemblyAttendance;
use App\Models\AssemblyCandidate;
use App\Models\AssemblyVote;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceAbstractClaim;
use App\Models\ConferenceSession;
use App\Models\ConferenceSlot;
use App\Models\LectureProposal;
use App\Models\MembershipApplication;
use App\Models\News;
use App\Models\Publication;
use App\Models\TeamSignIn;
use App\Models\User;
use Database\Seeders\ContentSeeder;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Output\BufferedOutput;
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

    public function test_a_restore_does_not_bring_back_a_refused_claim_older_than_90_days(): void
    {
        $this->travelTo('2027-01-01 10:00');
        $conference = Conference::factory()->create(['status' => 'past']);
        $abstract = ConferenceAbstract::factory()->make(['authors' => ['A One']]);
        $abstract->conference_id = $conference->id;
        $abstract->status = 'published';
        $abstract->save();
        (new ConferenceAbstractClaim)->forceFill([
            'conference_abstract_id' => $abstract->id, 'user_id' => User::factory()->create()->id, 'author_position' => 0,
            'author_name' => 'A One', 'status' => 'refused', 'refusal_reason' => 'No.', 'decided_at' => now(),
        ])->save();
        $this->artisan('ern:backup-database');

        $this->travelTo('2027-04-15 10:00');
        $this->artisan('ern:restore-backup', ['file' => 'db-2027-01-01-100000.sql.gz'])->assertSuccessful();

        $this->assertDatabaseCount('conference_abstract_claims', 0);
    }

    public function test_a_restore_deletes_agenda_rows_older_than_90_days_again(): void
    {
        $this->travelTo('2027-01-12 10:00');
        $conference = Conference::factory()->create(['status' => 'past', 'start_date' => '2027-01-08', 'end_date' => '2027-01-10', 'program_published_at' => now()]);
        $session = (new ConferenceSession(['title' => 'Invented session (example)', 'kind' => 'parallel']));
        $session->forceFill(['conference_id' => $conference->id, 'starts_at' => '2027-01-08 15:00:00', 'ends_at' => '2027-01-08 16:00:00'])->save();
        $slot = (new ConferenceSlot(['title' => 'Invented keynote (example)']));
        $slot->forceFill(['conference_session_id' => $session->id, 'starts_at' => '2027-01-08 15:00:00', 'ends_at' => '2027-01-08 15:30:00'])->save();
        DB::table('conference_agenda_items')->insert(['user_id' => User::factory()->create()->id, 'conference_slot_id' => $slot->id, 'created_at' => now()]);
        $this->artisan('ern:backup-database');

        $this->travelTo('2027-04-15 10:00');
        $this->artisan('ern:restore-backup', ['file' => 'db-2027-01-12-100000.sql.gz'])->assertSuccessful();

        $this->assertDatabaseCount('conference_agenda_items', 0);
        $this->assertDatabaseCount('conference_slots', 1);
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

    public function test_unsure_copies_and_their_parts_are_deleted_like_the_others(): void
    {
        $disk = Storage::disk('backups');
        foreach (['unsure-2027-01-01-030000.sql.gz', 'unsure-2027-02-01-030000.sql.gz', 'unsure-2027-02-01-040000.sql.gz.part'] as $file) {
            $disk->put($file, 'x');
        }
        $this->travelTo('2027-02-03 03:00:00');

        $this->artisan('ern:backup-database')->assertSuccessful();

        $this->assertSame(['db-2027-02-03-030000.sql.gz', 'unsure-2027-02-01-030000.sql.gz'], $this->backups());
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
        Mail::fake();
        User::factory()->withRoles(Role::Admin)->create(['email' => 'admin-alert@example.test']);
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

        Mail::assertSent(BackupFailed::class, fn (BackupFailed $m) => $m->hasTo('admin-alert@example.test'));

        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertSame(1, User::where('first_name', 'Stays')->count());
    }

    private function failingDump(string $message = 'disk full'): SqlDumper
    {
        return new class($message) extends SqlDumper
        {
            public function __construct(private string $message) {}

            public function dump($out): void
            {
                gzwrite($out, "INSERT INTO users VALUES ('personal data');\n");
                throw new \RuntimeException($this->message);
            }
        };
    }

    /** Runs the backup and returns the exception it threw. The test fails if nothing was thrown. */
    private function failBackup(): \RuntimeException
    {
        $thrown = null;
        try {
            $this->artisan('ern:backup-database')->run();
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }
        $this->assertNotNull($thrown, 'The backup should have failed.');

        return $thrown;
    }

    public function test_a_failed_backup_e_mails_every_admin_naming_the_step(): void
    {
        Mail::fake();
        $admin = User::factory()->withRoles(Role::Admin)->create(['email' => 'one@example.test']);
        $other = User::factory()->withRoles(Role::Admin)->create(['email' => 'two@example.test']);
        $ended = User::factory()->withRoles(Role::Admin)->create(['email' => 'ended@example.test', 'membership_ended_at' => now()]);
        $editor = User::factory()->withRoles(Role::Editor)->create(['email' => 'editor@example.test']);
        $member = User::factory()->create(['email' => 'member@example.test']);
        $this->app->instance(SqlDumper::class, $this->failingDump());

        $this->failBackup();

        Mail::assertSent(BackupFailed::class, 2);
        Mail::assertSent(BackupFailed::class, fn (BackupFailed $m) => $m->hasTo('one@example.test') && count($m->to) === 1 && $m->cc === [] && $m->bcc === [] && $m->step === 'writing the backup file');
        Mail::assertSent(BackupFailed::class, fn (BackupFailed $m) => $m->hasTo('two@example.test'));
        Mail::assertNotSent(BackupFailed::class, fn (BackupFailed $m) => $m->hasTo('ended@example.test') || $m->hasTo('editor@example.test') || $m->hasTo('member@example.test'));
        $this->assertSame([], $this->backups());
        $this->assertSame([], array_values(array_filter(Storage::disk('backups')->allFiles(), fn ($f) => str_ends_with($f, '.part'))));
    }

    /** The half-written file can be gone already. The admins must still hear about the failure, and about the right step. */
    public function test_a_failure_after_the_half_written_file_is_gone_still_reaches_the_admins(): void
    {
        Mail::fake();
        User::factory()->withRoles(Role::Admin)->create(['email' => 'one@example.test']);
        $this->app->instance(SqlDumper::class, new class extends SqlDumper
        {
            public function verify($in): void
            {
                array_map(unlink(...), glob(Storage::disk('backups')->path('*.part')));
            }
        });

        try {
            $this->artisan('ern:backup-database')->run();
            $this->fail('The backup should have failed.');
        } catch (\ErrorException) {
            Mail::assertSent(BackupFailed::class, fn (BackupFailed $m) => $m->step === 'keeping the backup file');
        }
        $this->assertSame([], $this->backups());
    }

    public function test_a_failed_check_names_the_checking_step(): void
    {
        Mail::fake();
        User::factory()->withRoles(Role::Admin)->create();
        $this->app->instance(SqlDumper::class, new class extends SqlDumper
        {
            public function verify($in): void
            {
                throw new \RuntimeException('cut off');
            }
        });

        $this->failBackup();

        Mail::assertSent(BackupFailed::class, fn (BackupFailed $m) => $m->step === 'checking the backup file');
    }

    public function test_the_failure_e_mail_holds_no_error_text_path_or_address(): void
    {
        Mail::fake();
        User::factory()->withRoles(Role::Admin)->create(['email' => 'one@example.test']);
        $this->app->instance(SqlDumper::class, $this->failingDump('disk full at /var/secret/storage/x.sql for root@db.test'));

        $this->failBackup();

        Mail::assertSent(BackupFailed::class, function (BackupFailed $m) {
            $bodies = [$m->render(), view('mail.backup-failed-text', ['host' => $m->host, 'step' => $m->step, 'at' => $m->at])->render()];
            foreach ($bodies as $body) {
                foreach (['disk full', 'storage', '.sql', 'secret', '@', 'RuntimeException'] as $word) {
                    $this->assertStringNotContainsString($word, $body);
                }
            }

            return true;
        });
    }

    public function test_a_mail_server_failure_does_not_hide_the_backup_failure(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create(['email' => 'one@example.test']);
        $this->app->instance(SqlDumper::class, $this->failingDump());
        Log::spy();
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('550 <one@example.test> rejected'));

        $this->assertSame('disk full', $this->failBackup()->getMessage());

        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message, $context) => $context === ['recipient' => $admin->id, 'error' => \RuntimeException::class]);
    }

    public function test_a_successful_backup_sends_nothing(): void
    {
        Mail::fake();
        User::factory()->withRoles(Role::Admin)->create();

        $this->artisan('ern:backup-database')->assertSuccessful();

        Mail::assertNothingSent();
    }

    public function test_a_restore_deletes_log_lines_that_expired_since_the_backup(): void
    {
        $user = User::factory()->create();
        (new TeamSignIn)->forceFill(['member_id' => $user->id, 'network_hash' => str_repeat('a', 64), 'created_at' => now()->subDays(80)])->save();
        $this->artisan('ern:backup-database')->assertSuccessful();
        $backup = $this->backups()[0];

        $this->travelTo(now()->addDays(20));
        $this->artisan('ern:restore-backup', ['file' => $backup, '--force' => true])->assertSuccessful();

        $this->assertSame(0, TeamSignIn::count());
    }

    public function test_a_restore_deletes_due_proposals_again_and_prints_the_teaching_warning(): void
    {
        $due = LectureProposal::factory()->create(['step' => 1, 'outcome' => 'declined', 'outcome_at' => now()->subDays(60)]);
        $kept = LectureProposal::factory()->create(['step' => 1]);
        $this->artisan('ern:backup-database')->assertSuccessful();
        $backup = $this->backups()[0];

        $this->travelTo(now()->addDays(40));
        $this->artisan('ern:restore-backup', ['file' => $backup, '--force' => true])
            ->expectsOutputToContain('Teaching: changes made after the backup date are lost. Private links that were renewed, speaker addresses that were changed and proposals that were deleted by hand are back as they were. Check them by hand, see docs/DEPLOY.md.')
            ->assertSuccessful();

        $this->assertNull(LectureProposal::find($due->id));
        $this->assertNotNull(LectureProposal::find($kept->id));
    }

    public function test_the_restore_output_holds_no_proposal_data(): void
    {
        LectureProposal::factory()->create(['step' => 1, 'name' => 'Quentin Invented', 'email' => 'quentin.invented@example.test', 'title' => 'An invented secret title', 'outcome' => 'declined', 'outcome_at' => now()->subDays(60)]);
        $this->artisan('ern:backup-database')->assertSuccessful();
        $backup = $this->backups()[0];
        $this->travelTo(now()->addDays(40));

        $this->artisan('ern:restore-backup', ['file' => $backup, '--force' => true])
            ->doesntExpectOutputToContain('Quentin')
            ->doesntExpectOutputToContain('quentin.invented')
            ->doesntExpectOutputToContain('secret title')
            ->assertSuccessful();
    }

    public function test_automatic_timestamps_keep_their_value_through_a_restore(): void
    {
        // A restore deletes what is past its retention time, so the clock stands near the fixed day.
        $this->travelTo(now()->setDateTime(2026, 6, 1, 12, 0));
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

    /** An open assembly with one question (open) and one closed vote that already holds its counts, for the tests of R8-11. */
    private function votesInOneAssembly(): array
    {
        $assembly = (new Assembly)->forceFill(['title' => 'Invented', 'format' => Assembly::IN_PERSON, 'timezone' => 'Europe/Berlin', 'starts_at' => now(), 'place' => 'Hall', 'agenda' => 'A', 'status' => Assembly::OPEN]);
        $assembly->save();
        $open = (new AssemblyVote)->forceFill(['assembly_id' => $assembly->id, 'position' => 1, 'kind' => 'question', 'topic' => 'general', 'title' => 'Open question', 'majority' => 'simple', 'status' => AssemblyVote::OPEN]);
        $open->save();
        $closed = (new AssemblyVote)->forceFill([
            'assembly_id' => $assembly->id, 'position' => 2, 'kind' => 'question', 'topic' => 'general', 'title' => 'Closed question', 'majority' => 'simple', 'status' => AssemblyVote::CLOSED,
            'ballots_count' => 3, 'yes_count' => 2, 'no_count' => 1, 'abstain_count' => 0,
        ]);
        $closed->save();

        return [$assembly, $open, $closed];
    }

    public function test_the_backup_leaves_out_voter_and_ballot_rows_but_keeps_their_tables(): void
    {
        [$assembly, $open] = $this->votesInOneAssembly();
        $member = User::factory()->ordinary()->create();
        (new AssemblyAttendance)->forceFill(['assembly_id' => $assembly->id, 'user_id' => $member->id, 'name' => 'Invented', 'kind' => 'ordinary', 'checked_in_at' => now()])->save();
        $this->assertNull(app(CastBallot::class)->question($member, $open, 'abstain'));
        $this->assertSame(1, DB::table('assembly_voters')->count());

        $this->artisan('ern:backup-database')->assertSuccessful();
        $sql = $this->lines($this->backups()[0]);

        foreach (['assembly_voters', 'assembly_ballots'] as $table) {
            $this->assertStringContainsString('CREATE TABLE '.$this->q($table), $sql);
            $this->assertStringNotContainsString('INSERT INTO '.$this->q($table), $sql);
        }
        $this->assertStringContainsString('INSERT INTO '.$this->q('assembly_votes'), $sql);
        $this->assertStringNotContainsString(bin2hex('abstain'), $sql);
        $in = gzopen(Storage::disk('backups')->path($this->backups()[0]), 'rb');
        try {
            app(SqlDumper::class)->verify($in);
        } finally {
            gzclose($in);
        }
        $this->assertContains('assembly_voters', SqlDumper::SKIP_ROWS);
        $this->assertContains('assembly_ballots', SqlDumper::SKIP_ROWS);
    }

    public function test_a_restore_cancels_open_votes_and_deletes_their_secret_rows_and_says_how_many(): void
    {
        [$assembly, $open, $closed] = $this->votesInOneAssembly();
        $member = User::factory()->ordinary()->create();
        (new AssemblyAttendance)->forceFill(['assembly_id' => $assembly->id, 'user_id' => $member->id, 'name' => 'Invented', 'kind' => 'ordinary', 'checked_in_at' => now()])->save();
        $left = User::factory()->ordinary()->create();
        DB::table('assembly_vote_exclusions')->insert([['vote_id' => $open->id, 'user_id' => $left->id], ['vote_id' => $closed->id, 'user_id' => $left->id]]);
        $this->artisan('ern:backup-database')->assertSuccessful();
        // A hand-made backup that holds voter and ballot rows of the open vote (the real dump leaves them out), so the
        // restore itself has to delete them. Without its delete lines this test fails.
        $lines = explode("\n", rtrim($this->lines($this->backups()[0]), "\n"));
        $this->assertSame(SqlDumper::END, array_pop($lines));
        $lines[] = "INSERT INTO assembly_voters (vote_id, user_id) VALUES ({$open->id}, {$member->id});";
        $lines[] = "INSERT INTO assembly_ballots (id, vote_id, answer, choices) VALUES ('".str_repeat('a', 32)."', {$open->id}, 'yes', NULL);";
        $lines[] = SqlDumper::END;
        $backup = 'db-2027-01-01-000000.sql.gz';
        Storage::disk('backups')->put($backup, gzencode(implode("\n", $lines)."\n"));
        $this->travel(1)->minutes();

        $this->artisan('ern:restore-backup', ['file' => $backup, '--force' => true])
            ->expectsOutputToContain('Votes that were open in the backup and are canceled now: 1. Hold them again.')
            ->doesntExpectOutputToContain('Open question')
            ->assertSuccessful();

        $this->assertSame(AssemblyVote::CANCELED, $open->fresh()->status);
        $this->assertSame(AssemblyVote::CONFIRMED, $closed->fresh()->status);
        $this->assertSame([3, 2, 1, 0], [$closed->fresh()->ballots_count, $closed->fresh()->yes_count, $closed->fresh()->no_count, $closed->fresh()->abstain_count]);
        $this->assertSame(0, DB::table('assembly_voters')->count());
        $this->assertSame(0, DB::table('assembly_ballots')->count());
        $this->assertSame(0, DB::table('assembly_vote_exclusions')->count(), 'the exclusions of the closed vote are deleted as well');
        $this->assertSame(0, app(UnfinishedVotes::class)->count($assembly), 'the open vote is canceled and the closed vote is confirmed');
        // The member may vote again in a vote that is held anew.
        $again = (new AssemblyVote)->forceFill(['assembly_id' => $assembly->id, 'position' => 3, 'kind' => 'question', 'topic' => 'general', 'title' => 'Held again', 'majority' => 'simple', 'status' => AssemblyVote::OPEN]);
        $again->save();
        $this->assertNull(app(CastBallot::class)->question($member, $again, 'yes'));
    }

    public function test_a_restore_without_open_votes_cancels_none(): void
    {
        $this->artisan('ern:backup-database')->assertSuccessful();

        $this->artisan('ern:restore-backup', ['file' => $this->backups()[0], '--force' => true])
            ->expectsOutputToContain('Votes that were open in the backup and are canceled now: 0. Hold them again.')
            ->expectsOutputToContain('Votes that were closed in the backup are confirmed now with their counts: 0.')
            ->assertSuccessful();
    }

    public function test_a_restore_confirms_closed_votes_with_their_counts_and_the_assembly_can_end(): void
    {
        [$assembly, $open, $closed] = $this->votesInOneAssembly();
        $closed->forceFill(['present_count' => 4])->save();
        $confirmed = (new AssemblyVote)->forceFill([
            'assembly_id' => $assembly->id, 'position' => 3, 'kind' => 'question', 'topic' => 'general', 'title' => 'Done', 'majority' => 'simple', 'status' => AssemblyVote::CONFIRMED,
            'confirmed_at' => '2027-01-01 08:00:00', 'ballots_count' => 1, 'yes_count' => 1, 'no_count' => 0, 'abstain_count' => 0,
        ]);
        $confirmed->save();
        $left = User::factory()->ordinary()->create();
        DB::table('assembly_vote_exclusions')->insert(['vote_id' => $closed->id, 'user_id' => $left->id]);
        $this->artisan('ern:backup-database')->assertSuccessful();
        // A hand-made backup that holds a voter row and a ballot row of the closed vote (the real dump leaves them out), so the
        // restore itself has to delete them.
        $lines = explode("\n", rtrim($this->lines($this->backups()[0]), "\n"));
        $this->assertSame(SqlDumper::END, array_pop($lines));
        $lines[] = "INSERT INTO assembly_voters (vote_id, user_id) VALUES ({$closed->id}, {$left->id});";
        $lines[] = "INSERT INTO assembly_ballots (id, vote_id, answer, choices) VALUES ('".str_repeat('b', 32)."', {$closed->id}, 'yes', NULL);";
        $lines[] = SqlDumper::END;
        $backup = 'db-2027-01-01-000000.sql.gz';
        Storage::disk('backups')->put($backup, gzencode(implode("\n", $lines)."\n"));
        $this->travel(1)->minutes();

        $this->artisan('ern:restore-backup', ['file' => $backup, '--force' => true])
            ->expectsOutputToContain('Votes that were closed in the backup are confirmed now with their counts: 1.')
            ->doesntExpectOutputToContain('Closed question')
            ->assertSuccessful();

        $vote = $closed->fresh();
        $this->assertSame(AssemblyVote::CONFIRMED, $vote->status);
        $this->assertSame([4, 3, 2, 1, 0], [$vote->present_count, $vote->ballots_count, $vote->yes_count, $vote->no_count, $vote->abstain_count], 'no recount');
        $this->assertNotNull($vote->confirmed_at);
        $this->assertTrue($vote->confirmed_at->greaterThan(now()->subMinutes(5)));
        $this->assertNull($vote->confirmed_by);
        $this->assertSame(0, DB::table('assembly_voters')->count());
        $this->assertSame(0, DB::table('assembly_ballots')->count());
        $this->assertSame(0, DB::table('assembly_vote_exclusions')->count());
        $this->assertSame(AssemblyVote::CANCELED, $open->fresh()->status);
        // A vote that was confirmed before keeps its own time.
        $this->assertSame('2027-01-01 08:00:00', $confirmed->fresh()->confirmed_at->format('Y-m-d H:i:s'));

        // "End the assembly" works afterwards.
        $admin = User::factory()->withRoles(Role::Admin)->create();
        $this->assertNull(app(Attendance::class)->end($assembly->fresh(), $admin));
        $this->assertSame(Assembly::ENDED, $assembly->fresh()->status);
    }

    public function test_restore_confirms_closed_unopposed_keeping_outcome(): void
    {
        [$assembly] = $this->votesInOneAssembly();
        $solo = (new AssemblyVote)->forceFill([
            'assembly_id' => $assembly->id, 'position' => 3, 'kind' => 'question', 'topic' => 'election', 'title' => 'Auditor (example)', 'places' => 1, 'majority' => 'simple',
            'status' => AssemblyVote::CLOSED, 'ballots_count' => 3, 'yes_count' => 2, 'no_count' => 1, 'abstain_count' => 0, 'passed' => true, 'present_count' => 3,
        ]);
        $solo->save();
        (new AssemblyCandidate)->forceFill(['vote_id' => $solo->id, 'user_id' => null, 'name' => 'Una Solo (example)', 'position' => 1, 'votes' => 2, 'rank' => 1, 'outcome' => AssemblyCandidate::ELECTED])->save();
        $this->artisan('ern:backup-database')->assertSuccessful();
        $this->travel(1)->minutes();

        $this->artisan('ern:restore-backup', ['file' => $this->backups()[0], '--force' => true])->assertSuccessful();

        $vote = $solo->fresh();
        $this->assertSame([AssemblyVote::CONFIRMED, 2, 1, true], [$vote->status, $vote->yes_count, $vote->no_count, $vote->passed]);
        $candidate = AssemblyCandidate::query()->where('vote_id', $solo->id)->firstOrFail();
        $this->assertSame([2, 1, AssemblyCandidate::ELECTED, 'Una Solo (example)'], [(int) $candidate->votes, (int) $candidate->rank, $candidate->outcome, $candidate->name]);
    }

    public function test_a_failed_safety_copy_leaves_a_site_that_was_down_on_the_maintenance_page(): void
    {
        $this->artisan('ern:backup-database');
        $backup = $this->backups()[0];
        Mail::fake();
        $this->app->instance(SqlDumper::class, $this->failingDump());
        Artisan::call('down');

        try {
            $this->artisan('ern:restore-backup', ['file' => $backup])
                ->expectsOutputToContain('stays there: an earlier restore may have left it half filled')
                ->assertFailed();
            $this->assertTrue(app()->isDownForMaintenance());
        } finally {
            Artisan::call('up');
        }
    }

    public function test_latest_is_refused_while_the_site_is_down(): void
    {
        $this->artisan('ern:backup-database');
        Artisan::call('down');

        try {
            $this->artisan('ern:restore-backup')->expectsOutputToContain('not "latest". If its name begins with "unsure-", do not type it: tell Claude. Nothing was changed.')->assertFailed();
            $this->assertCount(1, $this->backups());
            $this->assertTrue(app()->isDownForMaintenance());
        } finally {
            Artisan::call('up');
        }
    }

    // R1-62: the mark of an unfinished restore, and the backup of every upload.

    private function brokenBackup(string $name = 'db-2027-01-01-000000.sql.gz'): string
    {
        Storage::disk('backups')->put($name, gzencode("INSERT INTO table_that_does_not_exist VALUES (1);\n".SqlDumper::END."\n"));

        return $name;
    }

    public function test_the_mark_is_there_before_the_database_is_emptied_and_goes_when_the_restore_is_complete(): void
    {
        $this->travelTo('2027-02-03 01:30:00');
        $this->artisan('ern:backup-database');
        $mark = app(UnfinishedRestore::class);
        $seen = null;
        $this->app->instance(SqlDumper::class, new class($seen, $mark) extends SqlDumper
        {
            public function __construct(private mixed &$seen, private UnfinishedRestore $mark)
            {
                parent::__construct();
            }

            public function restore($in): void
            {
                $this->seen = [$this->mark->exists(), $this->isEmpty()];
                parent::restore($in);
            }
        });
        $this->travel(1)->minutes();

        $this->artisan('ern:restore-backup')->assertSuccessful();

        $this->assertSame([true, true], $seen);
        $this->assertFalse($mark->exists());
        $this->assertFalse(app()->isDownForMaintenance());
    }

    public function test_a_failed_restore_keeps_the_mark_with_the_first_safety_copy_also_after_a_second_failure(): void
    {
        $path = config('ern.restore_mark');
        $mark = app(UnfinishedRestore::class);
        User::factory()->create(['first_name' => 'Before']);
        $broken = $this->brokenBackup();

        try {
            $this->travelTo('2027-02-03 10:15:00');
            $this->artisan('ern:restore-backup', ['file' => $broken])->assertFailed();
            $good = 'db-2027-02-03-101500.sql.gz';
            $this->assertSame($good, $mark->safetyCopy());
            $this->assertSame('0600', substr(sprintf('%o', fileperms($path)), -4));
            $this->assertStringNotContainsString('Before', (string) file_get_contents($path));

            // Something ended the maintenance page: "latest" is refused all the same, and names the right file.
            Artisan::call('up');
            $this->artisan('ern:restore-backup')->expectsOutputToContain($good.', not "latest"')->assertFailed();

            $this->travel(1)->minutes();
            $this->artisan('ern:restore-backup', ['file' => $broken])
                ->expectsOutputToContain('restore '.$good.'.')
                ->expectsOutputToContain('The newest copy, unsure-2027-02-03-101600.sql.gz, holds the half-filled database. Do not use it.')->assertFailed();
            $this->assertSame($good, $mark->safetyCopy());
            $this->assertTrue(app()->isDownForMaintenance());

            $this->travel(1)->minutes();
            $this->artisan('ern:restore-backup', ['file' => $good])
                ->expectsOutputToContain('It is saved as unsure-2027-02-03-101700.sql.gz, and "latest" never takes it.')->assertSuccessful();
            // R1-65: the copies of the half-filled database are there, and nothing takes them for a backup.
            $this->assertContains('unsure-2027-02-03-101700.sql.gz', $this->backups());
            $this->assertSame('2027-02-03 10:15:00', app(NewestBackup::class)->at()?->format('Y-m-d H:i:s'));
            $this->artisan('ern:restore-backup', ['file' => 'unsure-2027-02-03-101600.sql.gz'])->expectsOutput('There is no such backup. Nothing was changed.')->assertFailed();
            $this->travel(1)->minutes();
            $this->artisan('ern:restore-backup')->expectsOutputToContain('Restored '.$good.'.')->assertSuccessful();
            $this->assertFalse($mark->exists());
            $this->assertFalse(app()->isDownForMaintenance());
            $this->assertSame(1, User::where('first_name', 'Before')->count());
        } finally {
            Artisan::call('up');
        }
    }

    public function test_a_restore_from_a_site_that_was_down_without_a_mark_does_not_name_a_copy_as_good(): void
    {
        $broken = $this->brokenBackup();
        Artisan::call('down');
        try {
            $this->artisan('ern:restore-backup', ['file' => $broken])->expectsOutputToContain('the safety copy that the first red step named')->assertFailed();
            $this->assertTrue(app(UnfinishedRestore::class)->exists());
            $this->assertNull(app(UnfinishedRestore::class)->safetyCopy());
            $this->assertCount(1, preg_grep('/^unsure-/', $this->backups()));
            $this->assertSame([$broken], array_values(preg_grep('/^db-/', $this->backups())));
        } finally {
            Artisan::call('up');
            // The tables back, for the clean-up of this test class.
            Artisan::call('migrate:fresh', ['--force' => true]);
        }
    }

    public function test_a_stop_before_the_database_changes_leaves_no_mark(): void
    {
        $this->artisan('ern:backup-database');
        $backup = $this->backups()[0];
        Mail::fake();
        $this->app->instance(SqlDumper::class, $this->failingDump());

        $this->artisan('ern:restore-backup', ['file' => $backup])->assertFailed();
        $this->assertFalse(app(UnfinishedRestore::class)->exists());
    }

    public function test_a_mark_that_cannot_be_written_stops_before_the_database_changes(): void
    {
        $this->artisan('ern:backup-database');
        User::factory()->create(['first_name' => 'Stays']);
        config(['ern.restore_mark' => sys_get_temp_dir().'/no-such-folder-'.bin2hex(random_bytes(4)).'/mark.txt']);
        $this->travel(1)->minutes();

        $this->artisan('ern:restore-backup')->expectsOutputToContain('The database was not changed.')->assertFailed();

        $this->assertSame(1, User::where('first_name', 'Stays')->count());
        $this->assertFalse(app()->isDownForMaintenance());
    }

    private function commandThatFails(string $signature): void
    {
        app(Kernel::class)->registerCommand(new class($signature) extends Command
        {
            public function __construct(string $signature)
            {
                $this->signature = $signature;
                parent::__construct();
            }

            public function handle(): int
            {
                return self::FAILURE;
            }
        });
    }

    public function test_a_second_restore_does_not_start_while_one_runs(): void
    {
        $this->artisan('ern:backup-database');
        $this->travel(1)->minutes();
        $lock = fopen(config('ern.restore_lock'), 'c');
        flock($lock, LOCK_EX);

        $this->artisan('ern:restore-backup')->expectsOutputToContain('Another restore or an upload is still running on the server.')->assertFailed();
        $this->assertCount(1, $this->backups());
        $this->assertFalse(app()->isDownForMaintenance());
        fclose($lock);

        $this->artisan('ern:restore-backup')->assertSuccessful();
    }

    public function test_a_restore_stops_when_the_maintenance_page_cannot_be_shown(): void
    {
        $this->artisan('ern:backup-database');
        User::factory()->create(['first_name' => 'Stays']);
        $this->commandThatFails('down {--retry=}');

        $this->artisan('ern:restore-backup')->expectsOutputToContain('The maintenance page could not be shown. Nothing was changed.')->assertFailed();
        $this->assertSame(1, User::where('first_name', 'Stays')->count());
        $this->assertCount(1, $this->backups());
    }

    public function test_a_site_that_was_opened_during_the_safety_copy_is_closed_before_the_database_is_emptied(): void
    {
        $this->artisan('ern:backup-database');
        $this->travel(1)->minutes();
        // An upload whose connection was lost ends the maintenance page while the restore reads the lists.
        $this->app->bind(MemberSwitches::class, fn () => new class extends MemberSwitches
        {
            public function write(array $off, bool $known = true): void
            {
                Artisan::call('up');
                parent::write($off, $known);
            }
        });
        $this->commandThatFails('db:wipe {--force}');
        try {
            $this->artisan('ern:restore-backup')->assertFailed();
            $this->assertTrue(app()->isDownForMaintenance());
        } finally {
            Artisan::call('up');
        }
    }

    public function test_if_the_site_cannot_be_closed_again_the_database_stays_and_the_mark_goes(): void
    {
        $this->artisan('ern:backup-database');
        $this->travel(1)->minutes();
        User::factory()->create(['first_name' => 'Stays']);
        $this->app->bind(MemberSwitches::class, fn () => new class extends MemberSwitches
        {
            public function write(array $off, bool $known = true): void
            {
                Artisan::call('up');
                app(Kernel::class)->registerCommand(new class extends Command
                {
                    protected $signature = 'down {--retry=}';

                    public function handle(): int
                    {
                        return self::FAILURE;
                    }
                });
            }
        });

        $this->artisan('ern:restore-backup')->expectsOutputToContain('The database was not changed.')->assertFailed();
        $this->assertSame(1, User::where('first_name', 'Stays')->count());
        $this->assertFalse(app(UnfinishedRestore::class)->exists());
    }

    public function test_a_clean_up_that_fails_is_named_at_the_end(): void
    {
        $this->artisan('ern:backup-database');
        $this->travel(1)->minutes();
        $this->commandThatFails('ern:delete-old-press');

        $this->artisan('ern:restore-backup')->expectsOutputToContain('These steps failed: ern:delete-old-press.')->assertSuccessful();
        $this->assertFalse(app()->isDownForMaintenance());
    }

    public function test_a_backup_that_cannot_be_read_to_its_end_fails_the_restore(): void
    {
        $dumper = new SqlDumper;
        $file = sys_get_temp_dir().'/ern-cut-'.bin2hex(random_bytes(4)).'.gz';
        file_put_contents($file, gzencode("CREATE TABLE cut_off_example (id integer);\n"));
        $in = gzopen($file, 'rb');
        try {
            $dumper->restore($in);
            $this->fail('Without the end line the restore is not complete.');
        } catch (\RuntimeException $e) {
            $this->assertSame('The backup file could not be read to its end.', $e->getMessage());
        } finally {
            gzclose($in);
            unlink($file);
            DB::statement('DROP TABLE cut_off_example');
        }
    }

    public function test_a_mark_that_cannot_be_deleted_keeps_the_site_closed(): void
    {
        $this->artisan('ern:backup-database');
        $this->travel(1)->minutes();
        $this->app->instance(UnfinishedRestore::class, new class extends UnfinishedRestore
        {
            public function finish(): void
            {
                throw new \RuntimeException('no');
            }
        });
        try {
            $this->artisan('ern:restore-backup')->expectsOutputToContain('The site stays on the maintenance page.')->assertFailed();
            $this->assertTrue(app()->isDownForMaintenance());
        } finally {
            Artisan::call('up');
        }
    }

    public function test_a_step_that_ends_with_an_error_code_fails_the_restore(): void
    {
        $this->artisan('ern:backup-database');
        $this->travel(1)->minutes();
        $this->commandThatFails('db:wipe {--force}');

        try {
            $this->artisan('ern:restore-backup')->expectsOutputToContain('The site stays on the maintenance page.')->assertFailed();
            $this->assertTrue(app(UnfinishedRestore::class)->exists());
        } finally {
            Artisan::call('up');
        }
    }

    public function test_the_backup_of_an_upload_saves_nothing_only_when_there_are_no_tables(): void
    {
        $this->artisan('ern:backup-database', ['--no-prune' => true, '--skip-empty' => true])->expectsOutputToContain('Saved db-')->assertSuccessful();
        $this->assertCount(1, $this->backups());

        Mail::fake();
        $this->app->instance(SqlDumper::class, new class extends SqlDumper
        {
            public function isEmpty(): bool
            {
                throw new \RuntimeException('not reachable');
            }
        });
        try {
            Artisan::call('ern:backup-database', ['--skip-empty' => true]);
            $this->fail('An unreachable database is never "empty".');
        } catch (\RuntimeException $e) {
            $this->assertSame('not reachable', $e->getMessage());
        }

        $this->app->forgetInstance(SqlDumper::class);
        Artisan::call('db:wipe', ['--force' => true]);
        $this->travel(1)->minutes();
        $this->artisan('ern:backup-database', ['--no-prune' => true, '--skip-empty' => true])->expectsOutput(BackupDatabase::NOTHING_TO_SAVE)->assertSuccessful();
        $this->assertCount(1, $this->backups());
        Artisan::call('migrate', ['--force' => true]);
    }

    /** R1-69: three clean-ups after a restore that no test had looked at. */
    public function test_a_restore_repeats_the_clean_up_of_address_changes_reports_and_reset_links(): void
    {
        $this->travelTo('2027-01-01 10:00');
        $member = User::factory()->create();
        $member->forceFill(['pending_email' => 'new@example.test', 'pending_email_requested_at' => now()])->save();
        DB::table('publication_reports')->insert(['publication_id' => Publication::factory()->create()->id, 'note' => 'An invented problem.', 'status' => 'done', 'closed_at' => now(), 'created_at' => now()]);
        DB::table('password_reset_tokens')->insert(['email' => $member->email, 'token' => 'invented', 'created_at' => now()]);
        $this->artisan('ern:backup-database');

        $this->travelTo('2027-12-31 10:00');
        $this->artisan('ern:restore-backup', ['file' => 'db-2027-01-01-100000.sql.gz'])->assertSuccessful();

        $this->assertNull($member->fresh()->pending_email);
        $this->assertDatabaseCount('publication_reports', 0);
        $this->assertDatabaseCount('password_reset_tokens', 0);
    }

    /** R1-83: on a full disk `down` does not end with an error code, it throws. */
    public function test_a_restore_stops_when_the_maintenance_page_throws(): void
    {
        $this->artisan('ern:backup-database');
        User::factory()->create(['first_name' => 'Stays']);
        app(Kernel::class)->registerCommand(new class extends Command
        {
            protected $signature = 'down {--retry=}';

            public function handle(): int
            {
                // The half-written mark of a full disk.
                app()->maintenanceMode()->activate([]);
                throw new \RuntimeException('No space left on device');
            }
        });

        $this->artisan('ern:restore-backup')->expectsOutputToContain('The maintenance page could not be shown. Nothing was changed.')->assertFailed();

        $this->assertSame(1, User::where('first_name', 'Stays')->count());
        $this->assertCount(1, $this->backups());
        $this->assertFalse(app()->isDownForMaintenance());
    }

    /** R1-83: the framework reconnects by itself, and the rest of the backup would be read outside the snapshot. */
    public function test_a_backup_whose_connection_was_lost_half_way_is_not_kept(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Only MySQL and MariaDB have a connection that can be lost.');
        }
        config(['database.connections.other' => config('database.connections.'.config('database.default'))]);
        $id = DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
        $lost = false;
        DB::listen(function ($query) use ($id, &$lost): void {
            if (! $lost && $query->connectionName !== 'other' && str_contains($query->sql, 'from `users`')) {
                $lost = true;
                DB::connection('other')->statement('KILL '.(int) $id);
            }
        });

        try {
            Artisan::call('ern:backup-database');
            $this->fail('The backup must stop.');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('connection was lost during the backup', $e->getMessage().' '.$e->getPrevious()?->getMessage());
        }

        $this->assertTrue($lost);
        $this->assertSame([], $this->backups());
    }

    /** R1-86: after a total loss there is nothing to save, and an empty copy must never be named as the way back. */
    public function test_a_restore_into_an_empty_database_makes_no_copy_and_names_none(): void
    {
        $this->travelTo('2027-02-03 01:30:00');
        User::factory()->create(['first_name' => 'Ada']);
        $this->artisan('ern:backup-database')->assertSuccessful();
        $file = $this->backups()[0];
        Schema::dropAllTables();

        $this->travel(1)->hours();
        $this->artisan('ern:restore-backup', ['file' => $file, '--force' => true])
            ->expectsOutputToContain('The database has no tables, so there is no current state to save.')
            ->expectsOutputToContain('The database had no tables before it.')
            ->assertSuccessful();
        $this->assertSame([$file], $this->backups());
        $this->assertSame(['Ada'], User::query()->pluck('first_name')->all());
        $this->assertFalse(app()->isDownForMaintenance());
    }

    /** R1-86: a clock that was wrong once can have left a file with a later date. */
    public function test_the_safety_copy_is_the_file_made_now_and_not_a_later_name(): void
    {
        $this->travelTo('2027-02-03 01:30:00');
        User::factory()->create();
        $this->artisan('ern:backup-database')->assertSuccessful();
        $file = $this->backups()[0];
        $later = str_replace('2027-02-03', '2031-02-03', $file);
        Storage::disk('backups')->copy($file, $later);

        $this->travel(1)->hours();
        $this->artisan('ern:restore-backup', ['file' => $file, '--force' => true])
            ->doesntExpectOutputToContain($later)
            ->expectsOutputToContain('2027-02-03-0230')
            ->assertSuccessful();
    }

    public function test_a_backup_brings_numbers_quotes_line_breaks_and_empty_values_back_unchanged(): void
    {
        $body = "It's \"quoted\"; \\ ä 漢 😀\nsecond line\r\n-- no comment\n";
        $news = new News(['title' => 'Round trip (example)', 'summary' => '', 'body' => $body, 'status' => News::DRAFT]);
        $news->slug = 'round-trip';
        $news->save();
        $before = (array) DB::table('news')->where('id', $news->id)->first();

        $file = storage_path('framework/testing/round-trip.sql.gz');
        File::ensureDirectoryExists(dirname($file));
        $out = gzopen($file, 'wb');
        app(SqlDumper::class)->dump($out);
        gzclose($out);
        $sql = (string) gzdecode((string) File::get($file));
        $line = collect(explode("\n", $sql))->first(fn (string $l) => str_starts_with($l, 'INSERT') && str_contains($l, bin2hex('Round trip (example)')) || str_contains($l, strtoupper(bin2hex('Round trip (example)'))));
        $this->assertNotNull($line);
        DB::table('news')->where('id', $news->id)->delete();
        DB::unprepared((string) $line);

        $this->assertSame($before, (array) DB::table('news')->where('id', $news->id)->first());

        $in = gzopen($file, 'rb');
        $this->assertTrue($this->isWhole($in));
        gzclose($in);
        // Anything behind the last line means that the file is not what the backup wrote.
        File::put($file, (string) gzencode($sql."DELETE FROM users;\n"));
        $in = gzopen($file, 'rb');
        $this->assertFalse($this->isWhole($in));
        gzclose($in);
        File::delete($file);
    }

    /** @param  resource  $in */
    private function isWhole($in): bool
    {
        try {
            app(SqlDumper::class)->verify($in);

            return true;
        } catch (\RuntimeException) {
            return false;
        }
    }

    /** R1-86: on a new server the first upload has made the tables. A failed restore must not name the copy of the empty platform. */
    public function test_a_failed_restore_on_a_new_server_does_not_name_an_empty_copy(): void
    {
        $this->travelTo('2027-02-03 01:30:00');
        $member = User::factory()->create();
        $this->artisan('ern:backup-database')->assertSuccessful();
        $file = $this->backups()[0];
        $member->delete();
        $real = app(SqlDumper::class);
        $this->mock(SqlDumper::class, function ($mock) use ($real): void {
            $mock->shouldReceive('isEmpty')->andReturnFalse();
            $mock->shouldReceive('verify')->andReturnUsing(fn ($in) => $real->verify($in));
            $mock->shouldReceive('dump')->once()->andReturnUsing(fn ($out) => $real->dump($out));
            $mock->shouldReceive('restore')->once()->andThrow(new \RuntimeException('broken'));
        });

        $this->travel(1)->hours();
        $this->artisan('ern:restore-backup', ['file' => $file, '--force' => true])
            ->expectsOutputToContain('Restore '.$file.' again.')
            ->expectsOutputToContain('There was no member before. What else was there is saved as unsure-2027-02-03-023000.sql.gz. Tell Claude before you use it.')
            ->assertFailed();

        $this->assertSame([$file, 'unsure-2027-02-03-023000.sql.gz'], $this->backups());
        $this->assertSame($file, app(UnfinishedRestore::class)->safetyCopy());
        app(UnfinishedRestore::class)->finish();
        Artisan::call('up');
        // The tables back, for the clean-up of this test class.
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    /** R1-92: a new site without a member can hold applications already. They are saved, under a name that nothing takes for a backup. */
    public function test_a_restore_saves_what_a_site_without_members_holds(): void
    {
        $this->travelTo('2027-02-03 01:30:00');
        $this->artisan('ern:backup-database')->assertSuccessful();
        $file = $this->backups()[0];
        $address = 'zora.invented@example.test';
        MembershipApplication::factory()->create(['email' => $address]);
        $this->assertFalse(User::query()->exists());

        $this->travel(1)->hours();
        $this->artisan('ern:restore-backup', ['file' => $file, '--force' => true])
            ->expectsOutputToContain('There were no members before it. What else was there, for example an application, is saved as unsure-2027-02-03-023000.sql.gz')
            ->assertSuccessful();

        $this->assertFalse(MembershipApplication::where('email', $address)->exists());
        $this->assertSame([$file, 'unsure-2027-02-03-023000.sql.gz'], $this->backups());
        $this->assertStringContainsString(bin2hex($address), $this->lines('unsure-2027-02-03-023000.sql.gz'));
        $this->assertFalse(app()->isDownForMaintenance());
        // "latest" takes the backup and never this copy.
        $this->travel(1)->hours();
        $this->artisan('ern:restore-backup', ['file' => 'latest', '--force' => true])->expectsOutputToContain('Restored '.$file.'.')->assertSuccessful();
    }

    /** R1-92: when that copy cannot be saved, nothing is emptied. */
    public function test_a_restore_of_a_site_without_members_stops_when_the_copy_fails(): void
    {
        $this->travelTo('2027-02-03 01:30:00');
        $this->artisan('ern:backup-database')->assertSuccessful();
        $file = $this->backups()[0];
        MembershipApplication::factory()->create();
        $real = app(SqlDumper::class);
        $this->mock(SqlDumper::class, function ($mock) use ($real): void {
            $mock->shouldReceive('isEmpty')->andReturnFalse();
            $mock->shouldReceive('verify')->andReturnUsing(fn ($in) => $real->verify($in));
            $mock->shouldReceive('dump')->once()->andThrow(new \RuntimeException('disk full'));
            $mock->shouldReceive('restore')->never();
        });

        $this->travel(1)->hours();
        $this->artisan('ern:restore-backup', ['file' => $file, '--force' => true])
            ->expectsOutputToContain('The safety copy could not be saved (RuntimeException). Nothing was changed.')
            ->assertFailed();
        $this->assertSame(1, MembershipApplication::query()->count());
        $this->assertSame([$file], $this->backups());
        $this->assertFalse(app()->isDownForMaintenance());
    }

    /** R1-92: the settings can name a wrong database. What is in there is saved, and never under the name of a backup. */
    public function test_a_restore_over_tables_without_a_members_table_saves_them_under_a_name_that_nothing_takes(): void
    {
        $this->travelTo('2027-02-03 01:30:00');
        User::factory()->create(['first_name' => 'Ada']);
        $this->artisan('ern:backup-database')->assertSuccessful();
        $file = $this->backups()[0];
        Schema::dropAllTables();
        Schema::create('something_else', fn ($table) => $table->string('word'));
        DB::table('something_else')->insert(['word' => 'kept-word']);

        $this->travel(1)->hours();
        $this->artisan('ern:restore-backup', ['file' => $file, '--force' => true])
            ->expectsOutputToContain('There is no member in the database. What else is there is saved as unsure-2027-02-03-023000.sql.gz.')
            ->assertSuccessful();
        $this->assertSame([$file, 'unsure-2027-02-03-023000.sql.gz'], $this->backups());
        $this->assertStringContainsString(bin2hex('kept-word'), $this->lines('unsure-2027-02-03-023000.sql.gz'));
        $this->assertSame(['Ada'], User::query()->pluck('first_name')->all());
    }

    /** R1-93, from an independent report: both files would have had the name of the same second. */
    public function test_a_safety_copy_cannot_replace_the_selected_backup(): void
    {
        Sleep::fake();
        $this->travelTo('2027-02-03 01:30:00');
        $member = User::factory()->create(['first_name' => 'Ada']);
        $this->artisan('ern:backup-database')->assertSuccessful();
        $file = $this->backups()[0];
        $bytes = Storage::disk('backups')->get($file);
        $member->forceFill(['first_name' => 'Bea'])->save();

        $this->artisan('ern:restore-backup', ['file' => $file, '--force' => true])
            ->expectsOutputToContain('The state before the restore is saved as db-2027-02-03-013001.sql.gz.')
            ->assertSuccessful();

        $this->assertTrue($bytes === Storage::disk('backups')->get($file), 'The restore changed its own source file.');
        $this->assertSame([$file, 'db-2027-02-03-013001.sql.gz'], $this->backups());
        $this->assertSame('Ada', $member->fresh()->first_name);
        // The newest backup is the state from before the restore, as always: the way back.
        $this->artisan('ern:restore-backup', ['file' => 'latest', '--force' => true])->assertSuccessful();
        $this->assertSame('Bea', $member->fresh()->first_name);
    }

    /** A second is taken by a finished file of both kinds and by one that somebody else is still writing, which is never touched. */
    public function test_a_backup_takes_the_next_free_second_and_leaves_the_files_of_others_alone(): void
    {
        Sleep::fake();
        $this->travelTo('2027-02-03 01:30:00');
        $disk = Storage::disk('backups');
        $others = ['db-2027-02-03-013000.sql.gz', 'unsure-2027-02-03-013001.sql.gz', 'db-2027-02-03-013002.sql.gz.part'];
        foreach ($others as $name) {
            $disk->put($name, 'of somebody else');
        }

        $this->artisan('ern:backup-database', ['--no-prune' => true])->expectsOutputToContain('Saved db-2027-02-03-013003.sql.gz')->assertSuccessful();
        // It waits until that second has come: a restore compares the time in the name with what members did.
        Sleep::assertSlept(fn ($duration) => (int) round($duration->totalSeconds) === 3);
        foreach ($others as $name) {
            $this->assertSame('of somebody else', $disk->get($name));
        }
        $this->assertCount(4, $disk->files());

        // A backup that fails deletes its own half-written file only.
        $this->mock(SqlDumper::class)->shouldReceive('dump')->andThrow(new \RuntimeException('broken'));
        try {
            Artisan::call('ern:backup-database', ['--no-prune' => true]);
            $this->fail('The backup must fail.');
        } catch (\RuntimeException $e) {
            $this->assertSame('broken', $e->getMessage());
        }
        $this->assertCount(4, $disk->files());
        $this->assertSame('of somebody else', $disk->get($others[2]));
    }

    public function test_a_backup_without_a_free_name_fails_and_a_restore_then_changes_nothing(): void
    {
        $this->travelTo('2027-02-03 01:30:00');
        $member = User::factory()->create(['first_name' => 'Ada']);
        $this->artisan('ern:backup-database')->assertSuccessful();
        $file = $this->backups()[0];
        $member->forceFill(['first_name' => 'Bea'])->save();
        for ($i = 1; $i < 10; $i++) {
            Storage::disk('backups')->put('unsure-2027-02-03-0130'.sprintf('%02d', $i).'.sql.gz', 'x');
        }
        $this->artisan('ern:restore-backup', ['file' => $file, '--force' => true])
            ->expectsOutputToContain('The safety copy could not be saved (RuntimeException). Nothing was changed.')->assertFailed();
        $this->assertSame('Bea', $member->fresh()->first_name);
        $this->assertFalse(app()->isDownForMaintenance());
    }

    /** A restore empties the database while the nightly backup waits for its name, or while it reads the tables. */
    #[DataProvider('momentsOfARestore')]
    public function test_a_backup_is_not_kept_when_a_restore_started_meanwhile(bool $whileWaiting): void
    {
        Mail::fake();
        $this->travelTo('2027-02-03 01:30:00');
        User::factory()->withRoles(Role::Admin)->create();
        $this->artisan('ern:backup-database')->assertSuccessful();
        $before = $this->backups();
        $restore = fn () => app(UnfinishedRestore::class)->begin($before[0]);
        Sleep::fake();
        $real = new SqlDumper;
        $this->mock(SqlDumper::class, function ($mock) use ($real, $restore, $whileWaiting): void {
            $mock->shouldReceive('verify')->andReturnUsing(fn ($in) => $real->verify($in));
            $mock->shouldReceive('dump')->times($whileWaiting ? 0 : 1)->andReturnUsing(function ($out) use ($real, $restore): void {
                $real->dump($out);
                $restore();
            });
        });
        if ($whileWaiting) {
            Sleep::whenFakingSleep($restore);
        }
        try {
            Artisan::call('ern:backup-database', ['--no-prune' => true]);
            $this->fail('The backup must fail.');
        } catch (\RuntimeException $e) {
            $this->assertSame('A restore started while this backup was made.', $e->getMessage());
        } finally {
            app(UnfinishedRestore::class)->finish();
        }
        $this->assertSame($before, Storage::disk('backups')->files());
        Mail::assertSent(BackupFailed::class);
    }

    /** @return array<string, array{bool}> */
    public static function momentsOfARestore(): array
    {
        return ['while it waits for its name' => [true], 'while it reads' => [false]];
    }

    /** The nightly clean-up deletes the oldest backup right after the restore has checked it. */
    public function test_a_backup_deleted_after_its_check_is_still_restored(): void
    {
        $member = User::factory()->create(['first_name' => 'Ada']);
        $this->artisan('ern:backup-database')->assertSuccessful();
        $file = $this->backups()[0];
        $member->forceFill(['first_name' => 'Bea'])->save();
        $this->travel(1)->minutes();
        DB::listen(function () use ($file): void {
            if (app(UnfinishedRestore::class)->exists() && Storage::disk('backups')->exists($file)) {
                Storage::disk('backups')->delete($file);
            }
        });

        $this->artisan('ern:restore-backup', ['file' => $file, '--force' => true])->assertSuccessful();
        Storage::disk('backups')->assertMissing($file);
        $this->assertSame('Ada', $member->fresh()->first_name);
    }

    /** Whatever the reason: no new file, no wipe. */
    public function test_a_restore_without_a_new_safety_copy_changes_nothing(): void
    {
        $member = User::factory()->create(['first_name' => 'Ada']);
        $this->artisan('ern:backup-database')->assertSuccessful();
        $file = $this->backups()[0];
        $member->forceFill(['first_name' => 'Bea'])->save();
        // The command says that it worked, and there is no file.
        Artisan::swap(new class(Artisan::getFacadeRoot())
        {
            public function __construct(private Kernel $kernel) {}

            /** @param  array<int, mixed>  $arguments */
            public function __call(string $method, array $arguments): mixed
            {
                return $method === 'call' && $arguments[0] === 'ern:backup-database' ? 0 : $this->kernel->{$method}(...$arguments);
            }
        });

        $output = new BufferedOutput;
        $this->assertSame(1, Artisan::call('ern:restore-backup', ['file' => $file, '--force' => true], $output));
        $this->assertStringContainsString('The safety copy was not found after it was saved. Nothing was changed.', $output->fetch());
        $this->assertSame([$file], $this->backups());
        $this->assertSame('Bea', $member->fresh()->first_name);
        $this->assertFalse(app()->isDownForMaintenance());
    }

    /** Both kinds of backup share the seconds, also while the other one is still being written (R1-94). */
    public function test_an_in_progress_unsure_copy_reserves_its_second_for_both_prefixes(): void
    {
        Sleep::fake();
        $this->travelTo('2027-02-03 01:30:00');
        $disk = Storage::disk('backups');
        $part = 'unsure-2027-02-03-013000.sql.gz.part';
        $disk->put($part, 'another writer');

        $this->artisan('ern:backup-database', ['--no-prune' => true])->assertSuccessful();
        $this->assertSame('another writer', $disk->get($part));
        $disk->assertMissing('db-2027-02-03-013000.sql.gz');
        $disk->assertExists('db-2027-02-03-013001.sql.gz');
    }

    public function test_an_unsure_backup_waits_for_the_second_of_a_backup_that_is_being_written(): void
    {
        Sleep::fake();
        $this->travelTo('2027-02-03 01:30:00');
        $disk = Storage::disk('backups');
        $disk->put('db-2027-02-03-013000.sql.gz.part', 'another writer');

        $this->artisan('ern:backup-database', ['--no-prune' => true, '--unsure' => true])->assertSuccessful();
        $this->assertSame(['db-2027-02-03-013000.sql.gz.part', 'unsure-2027-02-03-013001.sql.gz'], $this->backups());
        $this->assertSame('another writer', $disk->get('db-2027-02-03-013000.sql.gz.part'));
    }
}
