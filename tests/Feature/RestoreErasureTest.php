<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Members\ApproveApplication;
use App\Members\EndMembership;
use App\Members\ErasureList;
use App\Members\MembershipKind;
use App\Models\ContentLog;
use App\Models\LectureProposal;
use App\Models\MemberAdminLog;
use App\Models\MembershipApplication;
use App\Models\RestoreRoleDifference;
use App\Models\SystemValue;
use App\Models\TeamMember;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/** R1-32: a restore applies the ended memberships again and notices changed roles. */
class RestoreErasureTest extends TestCase
{
    use DatabaseMigrations;

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('backups');
        $this->admin = User::factory()->withRoles(Role::Admin)->create(['first_name' => 'Ann', 'last_name' => 'Admin']);
        $this->member = User::factory()->create([
            'first_name' => 'Lukas', 'last_name' => 'Brandt', 'slug' => 'lukas-brandt', 'email' => 'lukas.brandt@uni-example.test',
            'institution' => 'Nordfjord University (example)', 'interests' => 'streaming', 'listed_in_directory' => true,
        ]);
    }

    /** @return list<string> */
    private function backups(): array
    {
        return collect(Storage::disk('backups')->files())->sort()->values()->all();
    }

    private function backup(): string
    {
        $this->artisan('ern:backup-database')->assertSuccessful();

        return $this->backups()[array_key_last($this->backups())];
    }

    private function end(User $member): void
    {
        app(EndMembership::class)($this->admin, $member);
    }

    private function restore(string $file): void
    {
        $this->travel(1)->minutes();
        $this->artisan('ern:restore-backup', ['file' => $file])->assertSuccessful();
    }

    private function listFile(): string
    {
        return is_file(config('ern.erasure_list')) ? (string) file_get_contents(config('ern.erasure_list')) : '';
    }

    public function test_a_member_ended_after_the_backup_is_anonymized_again_by_the_restore(): void
    {
        $file = $this->backup();
        $this->end($this->member);

        $this->restore($file);

        $row = (array) DB::table('users')->where('id', $this->member->id)->first();
        $this->assertSame('', $row['first_name']);
        $this->assertSame('', $row['last_name']);
        $this->assertNull($row['institution']);
        $this->assertNull($row['interests']);
        $this->assertNull($row['approved_at']);
        $this->assertSame('ended-'.$this->member->id.'@members.invalid', $row['email']);
        $this->assertNotNull($row['membership_ended_at']);
        $this->assertSame(0, DB::table('user_roles')->where('user_id', $this->member->id)->count());
        $this->assertSame(1, MemberAdminLog::where('action', MemberAdminLog::MEMBERSHIP_ENDED_AGAIN)->where('member_id', $this->member->id)->count());
        $this->assertSame('Ann', $this->admin->fresh()->first_name);
    }

    public function test_a_restore_unlinks_the_proposals_of_an_ended_member_again(): void
    {
        $proposal = LectureProposal::factory()->create(['user_id' => $this->member->id, 'step' => 1]);
        $file = $this->backup();
        $this->end($this->member);

        $this->restore($file);

        // The backup still had the link; the list of ended memberships removes it again.
        $this->assertNotNull(LectureProposal::find($proposal->id));
        $this->assertNull(LectureProposal::find($proposal->id)->user_id);
    }

    public function test_a_restore_removes_a_linked_volunteer_entry_again_and_keeps_the_board_entry(): void
    {
        $volunteer = TeamMember::create(['group' => 'governance', 'name' => 'Lukas Brandt', 'role_title' => 'Volunteer (example)']);
        $board = TeamMember::create(['group' => 'board', 'name' => 'Lukas Brandt', 'role_title' => 'Treasurer', 'term_from' => '2024-01-01']);
        foreach ([$volunteer, $board] as $entry) {
            $entry->forceFill(['user_id' => $this->member->id])->save();
        }
        $file = $this->backup();
        $this->end($this->member);
        $day = $board->fresh()->term_until->toDateString();

        $this->restore($file);

        $this->assertNull(TeamMember::find($volunteer->id));
        $row = $board->fresh();
        $this->assertNull($row->user_id);
        $this->assertSame('Lukas Brandt', $row->name);
        $this->assertSame($day, $row->term_until->toDateString());
        $this->assertSame(1, ContentLog::where('action', 'deleted')->where('item_id', $volunteer->id)->whereNull('actor_id')->count());
    }

    /** @return array<string, array{string, string}> */
    public static function nearMidnightEndings(): array
    {
        return [
            'winter, 00:30 in Berlin' => ['2026-12-13 23:30:00', '2026-12-14'],
            'summer, 00:30 in Berlin' => ['2026-07-01 22:30:00', '2026-07-02'],
            'winter, 23:30 in Berlin' => ['2026-12-13 22:30:00', '2026-12-13'],
        ];
    }

    private function linkedBoardEntry(): TeamMember
    {
        $board = TeamMember::create(['group' => 'board', 'name' => 'Lukas Brandt', 'role_title' => 'Treasurer', 'term_from' => '2024-01-01']);
        $board->forceFill(['user_id' => $this->member->id])->save();

        return $board;
    }

    #[DataProvider('nearMidnightEndings')]
    public function test_an_ending_near_midnight_keeps_its_berlin_day_after_a_restore(string $utcMoment, string $berlinDay): void
    {
        $this->travelTo(CarbonImmutable::parse($utcMoment, 'UTC'));
        $board = $this->linkedBoardEntry();
        $file = $this->backup();
        $this->end($this->member);
        $before = $this->listFile();
        $hash = (new ErasureList)->hash($this->member);

        $this->assertSame($berlinDay, $board->fresh()->term_until->toDateString());
        $lines = explode("\n", rtrim($before));
        $this->assertCount(2, $lines);
        $this->assertSame($hash.' '.$berlinDay, $lines[1]);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64} \d{4}-\d{2}-\d{2}$/', $lines[1]);

        $this->restore($file);

        $this->assertSame($berlinDay, $board->fresh()->term_until->toDateString());
        $this->assertSame($before, $this->listFile());
    }

    public function test_a_list_line_in_the_old_utc_format_is_still_read_and_applied(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-14 09:00:00', 'UTC'));
        $board = $this->linkedBoardEntry();
        $file = $this->backup();
        $key = (string) config('ern.erasure_key');
        File::ensureDirectoryExists(dirname(config('ern.erasure_list')));
        // A line as the code before R8-34 wrote it for an ending at 2026-12-13 23:30 UTC.
        File::put(config('ern.erasure_list'), 'ern-ended-memberships v1 '.hash_hmac('sha256', 'ern-ended-memberships-check', $key)."\n".(new ErasureList)->hash($this->member)." 2026-12-13\n");

        $this->restore($file);

        $this->assertSame('', DB::table('users')->where('id', $this->member->id)->value('first_name'));
        $this->assertSame(1, MemberAdminLog::where('action', MemberAdminLog::MEMBERSHIP_ENDED_AGAIN)->where('member_id', $this->member->id)->count());
        // The known limit of old lines: they hold the UTC day, so the result is the same as before R8-34.
        $this->assertSame('2026-12-13', $board->fresh()->term_until->toDateString());
    }

    public function test_the_reapplied_ending_moment_is_the_start_of_the_berlin_day(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-13 23:30:00', 'UTC'));
        $file = $this->backup();
        $this->end($this->member);

        $this->restore($file);

        $ended = User::find($this->member->id)->membership_ended_at;
        $this->assertTrue($ended->equalTo(CarbonImmutable::parse('2026-12-14 00:00:00', 'Europe/Berlin')));
        $this->assertSame('2026-12-13 23:00:00', $ended->copy()->utc()->format('Y-m-d H:i:s'));
    }

    public function test_the_list_survives_the_database_wipe_of_a_restore(): void
    {
        $file = $this->backup();
        $this->end($this->member);
        $before = $this->listFile();
        $this->assertNotSame('', $before);

        $this->restore($file);

        $this->assertSame($before, $this->listFile());
    }

    public function test_a_restore_with_a_missing_list_works(): void
    {
        $file = $this->backup();
        User::query()->whereKey($this->member->id)->update(['first_name' => 'Changed']);

        $this->travel(1)->minutes();
        $this->artisan('ern:restore-backup', ['file' => $file])
            ->expectsOutputToContain('Ended memberships applied again: 0.')
            ->assertSuccessful();

        $this->assertSame('Lukas', $this->member->fresh()->first_name);
    }

    public function test_a_restore_with_an_empty_list_file_works(): void
    {
        $file = $this->backup();
        File::ensureDirectoryExists(dirname(config('ern.erasure_list')));
        File::put(config('ern.erasure_list'), '');

        $this->travel(1)->minutes();
        $this->artisan('ern:restore-backup', ['file' => $file])->assertSuccessful();

        $this->assertSame('', $this->listFile());
    }

    public function test_a_restore_with_a_missing_key_and_no_list_works(): void
    {
        $file = $this->backup();
        config(['ern.erasure_key' => '']);

        $this->travel(1)->minutes();
        $this->artisan('ern:restore-backup', ['file' => $file])->assertSuccessful();

        $this->assertSame('Lukas', $this->member->fresh()->first_name);
    }

    private function assertRestoreStopsAndChangesNothing(string $file, string $message): void
    {
        $count = count($this->backups());
        $before = $this->listFile();
        User::query()->whereKey($this->member->id)->update(['first_name' => 'Changed']);

        $this->travel(1)->minutes();
        $command = $this->artisan('ern:restore-backup', ['file' => $file])->expectsOutputToContain($message);
        if (! str_contains($message, 'Nothing was changed')) {
            $command->expectsOutputToContain('Nothing was changed.');
        }
        $command->assertFailed();

        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertCount($count, $this->backups());
        $this->assertSame('Changed', $this->member->fresh()->first_name);
        $this->assertSame($before, $this->listFile());
    }

    public function test_a_restore_with_a_wrong_erasure_key_stops_and_changes_nothing(): void
    {
        $file = $this->backup();
        $this->end($this->member);
        config(['ern.erasure_key' => str_repeat('w', 40)]);

        $this->assertRestoreStopsAndChangesNothing($file, "The erasure key does not match the list. Put back ERN_ERASURE_KEY from the key holders' copy first.");
    }

    public function test_a_restore_with_a_missing_key_and_a_list_stops_and_changes_nothing(): void
    {
        $file = $this->backup();
        $this->end($this->member);
        config(['ern.erasure_key' => '']);

        $this->assertRestoreStopsAndChangesNothing($file, 'The erasure key does not match the list.');
    }

    public function test_a_restore_with_a_damaged_list_stops_and_changes_nothing(): void
    {
        $file = $this->backup();
        $this->end($this->member);
        file_put_contents(config('ern.erasure_list'), "garbage\n", FILE_APPEND);

        $this->assertRestoreStopsAndChangesNothing($file, 'The list of ended memberships is damaged. Nothing was changed. Tell the person who maintains the platform.');
    }

    public function test_a_changed_application_key_does_not_stop_the_reapplication(): void
    {
        $file = $this->backup();
        $this->end($this->member);
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);

        $this->restore($file);

        $this->assertSame('', $this->member->fresh()->first_name);
        $this->assertNotNull($this->member->fresh()->membership_ended_at);
    }

    public function test_running_the_restore_twice_gives_the_same_result(): void
    {
        $file = $this->backup();
        $this->end($this->member);
        $this->restore($file);
        $first = (array) DB::table('users')->where('id', $this->member->id)->first();

        $this->travel(1)->minutes();
        $this->artisan('ern:restore-backup', ['file' => $file])
            ->expectsOutputToContain('Ended memberships applied again: 1.')
            ->assertSuccessful();

        $this->assertSame(1, MemberAdminLog::where('action', MemberAdminLog::MEMBERSHIP_ENDED_AGAIN)->count());
        $second = (array) DB::table('users')->where('id', $this->member->id)->first();
        foreach (['first_name', 'last_name', 'email', 'slug', 'institution', 'membership_ended_at'] as $column) {
            $this->assertSame($first[$column], $second[$column], $column);
        }
    }

    public function test_a_member_already_ended_in_the_backup_is_not_counted_again(): void
    {
        $this->end($this->member);
        $file = $this->backup();

        $this->travel(1)->minutes();
        $this->artisan('ern:restore-backup', ['file' => $file])
            ->expectsOutputToContain('Ended memberships applied again: 0.')
            ->assertSuccessful();

        $this->assertSame(0, MemberAdminLog::where('action', MemberAdminLog::MEMBERSHIP_ENDED_AGAIN)->count());
        $this->assertSame('', $this->member->fresh()->first_name);
    }

    public function test_a_new_member_with_a_reused_id_is_not_touched(): void
    {
        // The list holds an ending for id 5 and one creation time. A restored row with id 5 and another
        // creation time (a fresh database) is another person.
        $old = new User;
        $old->forceFill(['id' => 5, 'created_at' => '2026-01-01 10:00:00']);
        (new ErasureList)->append($old, now());
        $other = User::factory()->create(['id' => 5, 'first_name' => 'Newcomer', 'created_at' => '2027-06-01 12:00:00']);
        $file = $this->backup();

        $this->restore($file);

        $this->assertSame('Newcomer', $other->fresh()->first_name);
        $this->assertNull($other->fresh()->membership_ended_at);
    }

    public function test_a_failure_while_reapplying_keeps_the_maintenance_page(): void
    {
        $file = $this->backup();
        $this->end($this->member);
        $this->app->instance(ErasureList::class, new class extends ErasureList
        {
            public function hash(User $member): ?string
            {
                throw new \RuntimeException('failure while reapplying');
            }
        });

        try {
            $this->travel(1)->minutes();
            $this->artisan('ern:restore-backup', ['file' => $file])
                ->expectsOutputToContain('The site stays on the maintenance page.')
                ->expectsOutputToContain('To go back to the state before, restore db-')
                ->assertFailed();
            $this->assertTrue(app()->isDownForMaintenance());
        } finally {
            $this->artisan('up');
        }
    }

    public function test_a_role_difference_is_printed_as_a_number(): void
    {
        $file = $this->backup();
        $this->member->giveRole(Role::Admin);

        $this->travel(1)->minutes();
        $this->artisan('ern:restore-backup', ['file' => $file])
            ->expectsOutputToContain('differ from before the restore: 1.')
            ->assertSuccessful();
    }

    public function test_role_differences_are_stored_for_the_system_page(): void
    {
        $file = $this->backup();
        $this->member->giveRole(Role::Admin);

        $this->restore($file);

        $row = RestoreRoleDifference::sole();
        $this->assertSame($this->member->id, $row->member_id);
        $this->assertSame('admin', $row->roles_before);
        $this->assertSame('', $row->roles_after);
        $this->assertNotNull(SystemValue::time(SystemValue::LAST_RESTORE_AT));
        $this->assertSame($file, SystemValue::find(SystemValue::LAST_RESTORE_FILE)->value);
        $this->assertSame('0', SystemValue::find(SystemValue::LAST_RESTORE_REAPPLIED)->value);
    }

    public function test_the_previous_role_differences_are_replaced_by_the_next_restore(): void
    {
        $file = $this->backup();
        $this->member->giveRole(Role::Admin);
        $this->restore($file);
        $this->assertSame(1, RestoreRoleDifference::count());

        // The state before this restore equals the restored one now: nothing differs.
        $this->restore($file);

        $this->assertSame(0, RestoreRoleDifference::count());
    }

    public function test_the_output_holds_no_member_id_name_or_address(): void
    {
        $big = User::factory()->withRoles(Role::Admin)->create(['id' => 987654, 'first_name' => 'Yara']);
        $file = $this->backup();
        app(EndMembership::class)($big, $this->member);
        User::factory()->withRoles(Role::Admin)->create(['id' => 987655, 'first_name' => 'Zebulon', 'email' => 'zebulon@uni-example.test']);

        $this->travel(1)->minutes();
        $output = new BufferedOutput;
        $code = Artisan::call('ern:restore-backup', ['file' => $file], $output);
        $text = $output->fetch();

        $this->assertSame(0, $code, $text);
        $this->assertStringContainsString('Ended memberships applied again: 1.', $text);
        foreach (['987654', '987655', 'Zebulon', 'Yara', 'Lukas', 'Brandt', 'lukas', 'uni-example', 'Ann'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $text);
        }
        $this->assertDoesNotMatchRegularExpression('/[0-9a-f]{64}/', $text);
        $this->assertStringNotContainsString((string) config('ern.erasure_key'), $text);
    }

    public function test_a_list_that_fails_the_second_reading_leaves_the_site_up_and_the_database_unchanged(): void
    {
        $file = $this->backup();
        $this->end($this->member);
        $this->app->instance(ErasureList::class, new class extends ErasureList
        {
            private int $reads = 0;

            public function entries(): array
            {
                if (++$this->reads > 1) {
                    throw new \RuntimeException('second reading fails');
                }

                return parent::entries();
            }
        });
        $count = count($this->backups());

        $this->travel(1)->minutes();
        $this->artisan('ern:restore-backup', ['file' => $file])
            ->expectsOutputToContain('The database was not changed. The safety copy db-')
            ->assertFailed();

        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertCount($count + 1, $this->backups());
        $this->assertSame('', $this->member->fresh()->first_name);
        $this->assertSame('Ann', $this->admin->fresh()->first_name);
    }

    public function test_a_restore_says_when_no_admin_is_left(): void
    {
        // The list holds the only admin, for example after an ending that was later undone by hand.
        $file = $this->backup();
        (new ErasureList)->append($this->admin, now());

        $this->travel(1)->minutes();
        $output = new BufferedOutput;
        $code = Artisan::call('ern:restore-backup', ['file' => $file], $output);
        $text = $output->fetch();

        $this->assertSame(0, $code, $text);
        $this->assertStringContainsString('No admin is left. Run "Create the first admin".', $text);
        $this->assertStringNotContainsString('Ann', $text);
    }

    public function test_a_restore_with_an_admin_left_does_not_say_so(): void
    {
        $file = $this->backup();

        $this->travel(1)->minutes();
        $output = new BufferedOutput;
        Artisan::call('ern:restore-backup', ['file' => $file], $output);

        $this->assertStringNotContainsString('No admin is left', $output->fetch());
    }

    public function test_a_restore_after_a_cut_off_write_still_works_and_applies_the_new_entry(): void
    {
        $file = $this->backup();
        $list = new ErasureList;
        $list->append($this->admin, now());
        $list->withdraw($this->admin, now());
        file_put_contents(config('ern.erasure_list'), substr(hash('sha256', 'x'), 0, 20), FILE_APPEND);
        $list->append($this->member, now());

        $this->restore($file);

        $this->assertSame('', $this->member->fresh()->first_name);
        $this->assertSame('Ann', $this->admin->fresh()->first_name);
    }

    public function test_a_backup_from_before_the_change_to_utc_restores_with_the_same_times_and_finds_the_ended_member(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->markTestSkipped('SQLite has no time zone.');
        }
        // As the version before R1-60 left it: TIMESTAMP columns, written and dumped in the server's own zone.
        DB::statement('SET time_zone = DEFAULT');
        DB::statement('ALTER TABLE users MODIFY created_at timestamp NULL DEFAULT NULL, MODIFY approved_at timestamp NULL DEFAULT NULL');
        DB::table('users')->where('id', $this->member->id)->update(['created_at' => '2026-07-15 12:00:00']);
        DB::table('users')->where('id', $this->admin->id)->update(['created_at' => '2026-01-15 12:00:00']);
        DB::table('migrations')->where('migration', '2027_01_31_100000_keep_times_as_plain_utc_text')->delete();
        $file = $this->backup();
        $this->end($this->member->fresh());
        DB::statement("SET time_zone = '+00:00'");

        $this->restore($file);

        $this->assertSame('', DB::table('users')->where('id', $this->member->id)->value('first_name'));
        $this->assertSame('2026-07-15 12:00:00', DB::table('users')->where('id', $this->member->id)->value('created_at'));
        $this->assertSame('2026-01-15 12:00:00', DB::table('users')->where('id', $this->admin->id)->value('created_at'));
        $this->assertSame('datetime', DB::selectOne("SELECT DATA_TYPE AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'created_at'")->t);
    }

    private function application(): MembershipApplication
    {
        return MembershipApplication::factory()->create(['first_name' => 'Zora', 'last_name' => 'Invented', 'email' => 'zora.invented@example.test', 'agreed_at' => '2027-01-05 08:09:10']);
    }

    private function restoreOutput(string $file): string
    {
        $this->travel(1)->minutes();
        $buffer = new BufferedOutput;
        $this->assertSame(0, Artisan::call('ern:restore-backup', ['file' => $file], $buffer));

        return $buffer->fetch();
    }

    public function test_the_application_of_an_ended_member_does_not_come_back(): void
    {
        $application = $this->application();
        $other = MembershipApplication::factory()->create();
        $file = $this->backup();
        $member = app(ApproveApplication::class)($application, $this->admin, MembershipKind::Ordinary);
        $this->end($member);

        // The application's line stands before the member's own, and neither names anybody.
        $lines = explode("\n", trim($this->listFile()));
        $this->assertCount(3, $lines);
        $this->assertStringStartsWith((string) (new ErasureList)->hash($member->fresh()), $lines[2]);
        $this->assertDoesNotMatchRegularExpression('/zora|invented/i', $this->listFile());

        $out = $this->restoreOutput($file);

        $this->assertSame([$other->id], MembershipApplication::query()->pluck('id')->all());
        $this->assertStringContainsString('Applications of ended members deleted again: 1.', $out);
        $this->assertStringContainsString('Applications that were decided after the backup are open again.', $out);
        $this->assertDoesNotMatchRegularExpression('/zora|invented/i', $out);
    }

    public function test_the_application_of_a_member_who_has_not_ended_comes_back_open(): void
    {
        $application = $this->application();
        $file = $this->backup();
        app(ApproveApplication::class)($application, $this->admin, MembershipKind::Ordinary);

        $out = $this->restoreOutput($file);

        $this->assertSame(MembershipApplication::OPEN, $application->fresh()?->status);
        $this->assertStringContainsString('Applications of ended members deleted again: 0.', $out);
    }

    public function test_an_application_with_a_reused_id_stays(): void
    {
        $application = $this->application();
        $this->end(app(ApproveApplication::class)($application, $this->admin, MembershipKind::Ordinary));
        $newcomer = MembershipApplication::factory()->create(['id' => $application->id, 'agreed_at' => '2027-01-06 08:09:10']);

        $this->restoreOutput($this->backup());

        $this->assertNotNull($newcomer->fresh());
    }

    public function test_a_withdrawn_ending_withdraws_the_line_of_the_application_too(): void
    {
        $list = new ErasureList;
        $hash = (string) $list->applicationHash(7, CarbonImmutable::parse('2027-01-05 08:09:10'));
        $list->append($this->member, now(), [$hash]);
        $this->assertCount(2, $list->entries());

        $list->withdraw($this->member, now(), [$hash]);

        $this->assertSame([], $list->entries());
    }
}
