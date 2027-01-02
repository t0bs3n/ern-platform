<?php

namespace Tests\Feature;

use App\Atlas\Objection;
use App\Backup\SqlDumper;
use App\Backup\UnfinishedRestore;
use App\Enums\Role;
use App\Members\EndMembership;
use App\Members\MailingRecipients;
use App\Members\MemberSwitches;
use App\Members\ProfilePhoto;
use App\Models\Researcher;
use App\Models\TeamMember;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\TestImages;
use Tests\TestCase;

/** R1-63: a restore never shows again what a member had switched off. Invented people only. */
class RestoreSwitchesTest extends TestCase
{
    use DatabaseMigrations;

    private const OFF = ['show_photo_on_about' => false, 'listed_in_directory' => false, 'show_discord_in_directory' => false, 'members_may_write' => false];

    private const ON = ['show_photo_on_about' => true, 'listed_in_directory' => true, 'show_discord_in_directory' => true, 'members_may_write' => true];

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('backups');
        Storage::fake('local');
        Mail::fake();
        $this->travelTo('2027-02-03 01:30:00');
        $this->member = $this->person('Rafael', self::ON);
    }

    protected function tearDown(): void
    {
        Artisan::call('up');
        parent::tearDown();
    }

    /** @param array<string, bool> $switches */
    private function person(string $name, array $switches): User
    {
        $user = User::factory()->create(['first_name' => $name, 'last_name' => 'Monteiro', 'discord_name' => 'invented-'.strtolower($name), 'email' => strtolower($name).'@example.test']);
        $user->forceFill($switches)->save();

        return $user;
    }

    private function backup(): string
    {
        $this->artisan('ern:backup-database')->assertSuccessful();
        $file = (string) collect(Storage::disk('backups')->files())->sort()->last();
        $this->travel(1)->minutes();

        return $file;
    }

    private function restore(string $file, int $code = 0): string
    {
        // An own buffer: the commands that the restore calls would replace the shared one.
        $buffer = new BufferedOutput;
        $result = Artisan::call('ern:restore-backup', ['file' => $file], $buffer);
        $out = $buffer->fetch();
        $this->assertSame($code, $result, $out);
        $this->travel(1)->minutes();

        return $out;
    }

    /** @return array<string, bool> */
    private function switches(User $user): array
    {
        return array_map('boolval', array_intersect_key((array) DB::table('users')->where('id', $user->id)->first(), self::ON));
    }

    private function same(array $expected, User $user): void
    {
        ksort($expected);
        $actual = $this->switches($user);
        ksort($actual);
        $this->assertSame($expected, $actual);
    }

    /** A backup whose restore fails after the database was emptied. */
    private function brokenBackup(): string
    {
        Storage::disk('backups')->put('db-2027-01-01-000000.sql.gz', gzencode("INSERT INTO table_that_does_not_exist VALUES (1);\n".SqlDumper::END."\n"));

        return 'db-2027-01-01-000000.sql.gz';
    }

    /** @return array<string, array{string}> */
    public static function each(): array
    {
        return ['photo' => ['show_photo_on_about'], 'directory' => ['listed_in_directory'], 'discord' => ['show_discord_in_directory'], 'messages' => ['members_may_write']];
    }

    #[DataProvider('each')]
    public function test_a_switch_turned_off_after_the_backup_stays_off_and_the_others_stay_as_they_were(string $column): void
    {
        $file = $this->backup();
        $this->member->forceFill([$column => false])->save();

        $out = $this->restore($file);

        $this->same([$column => false] + self::ON, $this->member);
        $this->assertStringContainsString('Switches that members had turned off are off again (photo on About Us, directory, Discord name, messages from members, link to the atlas): 1 members.', $out);
        $this->assertFileDoesNotExist(config('ern.restore_switches'));
    }

    /** R1-47: a backup from before the switch existed must not bring the messages back. */
    public function test_a_backup_from_before_the_switch_keeps_messages_off(): void
    {
        $other = $this->person('Later', self::ON);
        $ended = $this->person('Ended', self::OFF);
        $ended->forceFill(['membership_ended_at' => now()])->save();
        $migration = 'database/migrations/2027_02_14_100000_add_members_may_write_to_users.php';
        $this->artisan('migrate:rollback', ['--path' => $migration, '--force' => true])->assertSuccessful();
        $this->assertFalse(Schema::hasColumn('users', 'members_may_write'));
        $file = $this->backup();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->assertTrue($this->member->fresh()->members_may_write);
        $this->assertFalse($ended->fresh()->members_may_write);
        $this->member->forceFill(['members_may_write' => false])->save();

        $this->restore($file);

        $this->same(['members_may_write' => false] + self::ON, $this->member);
        $this->same(self::ON, $other);
    }

    /** R1-72: the backup does not know that the member has left, so the member must not be shown again. */
    public function test_a_member_who_asked_to_leave_after_the_backup_is_not_shown_again(): void
    {
        $file = $this->backup();
        $this->member->forceFill(['membership_end_requested_at' => now()])->save();

        $this->restore($file);

        $this->assertFalse($this->member->fresh()->isInDirectory());
        foreach (array_keys(self::ON) as $column) {
            $this->assertFalse((bool) $this->member->fresh()->{$column}, $column);
        }
    }

    public function test_nothing_is_ever_switched_on(): void
    {
        $off = array_fill_keys(array_keys(self::ON), false);
        $hidden = $this->person('Hanna', $off);
        $file = $this->backup();
        $hidden->forceFill(self::ON)->save();

        $out = $this->restore($file);

        $this->same($off, $hidden);
        $this->same(self::ON, $this->member);
        $this->assertStringContainsString('Discord name, messages from members, link to the atlas): 0 members.', $out);
    }

    public function test_a_member_made_after_the_backup_and_a_reused_number_tell_nothing_about_others(): void
    {
        $file = $this->backup();
        $late = $this->person('Late', array_fill_keys(array_keys(self::ON), false));
        // The number of the member now belongs to an account with another creation time.
        $this->member->forceFill(['created_at' => now(), 'listed_in_directory' => false])->save();

        $this->restore($file);

        $this->assertNull(User::find($late->id));
        // What that account had off is not taken for theirs. Their own row was gone, so nobody knows what they had off.
        $this->same(self::OFF, $this->member);
    }

    public function test_an_ended_member_stays_ended_and_is_not_counted(): void
    {
        config(['ern.erasure_key' => str_repeat('k', 64)]);
        $admin = $this->person('Ann', self::ON);
        $file = $this->backup();
        app(EndMembership::class)($admin, $this->member);

        $out = $this->restore($file);

        $this->same(array_fill_keys(array_keys(self::ON), false), $this->member);
        $this->assertStringContainsString('Ended memberships applied again: 1.', $out);
        $this->assertStringContainsString('Discord name, messages from members, link to the atlas): 0 members.', $out);
    }

    public function test_the_photo_address_and_the_directory_do_not_come_back(): void
    {
        app(ProfilePhoto::class)->save($this->member, TestImages::upload(TestImages::jpegBytes(TestImages::draw(300, 300))));
        $entry = TeamMember::create(['group' => 'board', 'name' => 'Rafael Monteiro', 'role_title' => 'Treasurer']);
        $entry->forceFill(['user_id' => $this->member->id])->save();
        $reader = $this->person('Reader', self::ON);
        $photo = '/about/people/'.$entry->id.'/photo';
        $this->get($photo)->assertOk();
        $this->actingAs($reader)->get('/members/directory')->assertOk()->assertSee('Rafael');
        $file = $this->backup();
        $this->member->fresh()->forceFill(['show_photo_on_about' => false, 'listed_in_directory' => false])->save();

        $this->restore($file);

        $this->get($photo)->assertNotFound();
        $this->actingAs($reader->fresh())->get('/members/directory')->assertOk()->assertDontSee('Rafael')->assertSee('>1 member</span>', false);
    }

    public function test_the_switches_survive_a_failed_restore(): void
    {
        $file = $this->backup();
        $this->member->forceFill(['show_photo_on_about' => false])->save();
        $path = config('ern.restore_switches');

        $this->restore($this->brokenBackup(), 1);

        $text = (string) file_get_contents($path);
        $this->assertSame("ern-restore-switches v1\n".$this->member->id.' '.$this->member->created_at->getTimestamp()." photo,atlas\nend\n", $text);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($path)), -4));
        $this->assertTrue(app(UnfinishedRestore::class)->exists());
        $this->restore($this->brokenBackup(), 1);
        $this->assertSame($text, (string) file_get_contents($path), 'A second failure keeps the list.');

        // A half-filled database that says "off" for a switch that was on is not believed.
        Artisan::call('migrate', ['--force' => true]);
        DB::table('users')->insert(['id' => $this->member->id, 'created_at' => $this->member->created_at, 'listed_in_directory' => false] + $this->row());
        $this->restore($file);

        $this->same(['show_photo_on_about' => false] + self::ON, $this->member);
        $this->assertFileDoesNotExist($path);
        $this->assertFalse(app(UnfinishedRestore::class)->exists());
    }

    /** @return array<string, mixed> the columns a user row needs */
    private function row(): array
    {
        $row = User::factory()->make(['email' => 'half@example.test'])->getAttributes();

        return array_diff_key($row, ['id' => 1, 'created_at' => 1, 'listed_in_directory' => 1]);
    }

    public function test_if_something_opened_the_site_in_between_both_lists_count(): void
    {
        $file = $this->backup();
        app(MemberSwitches::class)->write([$this->member->id.' '.$this->member->created_at->getTimestamp() => ['photo']]);
        app(UnfinishedRestore::class)->begin($file);
        $this->member->forceFill(['show_discord_in_directory' => false])->save();

        $this->restore($file);

        $this->same(['show_photo_on_about' => false, 'show_discord_in_directory' => false] + self::ON, $this->member);
    }

    public function test_a_list_without_a_mark_is_not_believed_and_is_deleted_after_a_day(): void
    {
        $file = $this->backup();
        $switches = app(MemberSwitches::class);
        $key = $this->member->id.' '.$this->member->created_at->getTimestamp();
        $switches->write([$key => ['photo', 'directory', 'discord']]);
        $this->restore($file);
        $this->same(self::ON, $this->member);

        $path = config('ern.restore_switches');
        $switches->write([$key => ['photo']]);
        touch($path, now()->getTimestamp());
        $this->travel(23)->hours();
        $this->backup();
        $this->assertFileExists($path);
        $this->travel(2)->hours();
        app(UnfinishedRestore::class)->begin($file);
        $this->backup();
        $this->assertFileExists($path, 'With the mark it is still needed.');
        app(UnfinishedRestore::class)->finish();
        $this->backup();
        $this->assertFileDoesNotExist($path);
    }

    public function test_a_damaged_list_stops_before_the_database_changes_and_a_missing_one_is_said(): void
    {
        $file = $this->backup();
        $path = config('ern.restore_switches');
        app(UnfinishedRestore::class)->begin($file);
        Artisan::call('down');
        foreach (["ern-restore-switches v1\n5 1 photo\n", "ern-restore-switches v1\n5 1 name\nend\n", ''] as $text) {
            file_put_contents($path, $text);
            $out = $this->restore($file, 1);
            $this->assertStringContainsString('restore-switches.txt, with the switches that members had turned off, could not be read.', $out);
            $this->assertStringContainsString('The database was not changed.', $out);
            $this->assertTrue(app()->isDownForMaintenance());
            $this->assertFileExists($path);
        }

        unlink($path);
        $this->assertStringContainsString('What some members had switched off is lost', $this->restore($file));
        $this->assertFalse(app()->isDownForMaintenance());
        $this->same(self::OFF, $this->member);
    }

    public function test_a_failure_while_switching_off_keeps_the_site_closed(): void
    {
        $file = $this->backup();
        $this->member->forceFill(['show_photo_on_about' => false])->save();
        $this->app->instance(MemberSwitches::class, new class extends MemberSwitches
        {
            public function apply(array $off): int
            {
                throw new \RuntimeException('no');
            }
        });

        $this->restore($file, 1);

        $this->assertTrue(app()->isDownForMaintenance());
        $this->assertTrue(app(UnfinishedRestore::class)->exists());
        $this->assertFileExists(config('ern.restore_switches'));
    }

    public function test_a_member_who_is_missing_in_the_first_backup_is_still_hidden_after_a_newer_one(): void
    {
        $old = $this->backup();
        $late = $this->person('Late', self::ON);
        $newer = $this->backup();
        $late->forceFill(['listed_in_directory' => false])->save();
        $kept = $this->keptPath();

        $this->restore($old);
        $this->assertNull(User::find($late->id));
        $this->assertStringContainsString("\n".$late->id.' ', (string) file_get_contents($kept));
        $this->assertSame('0600', substr(sprintf('%o', fileperms($kept)), -4));

        $this->restore($newer);
        $this->same(['listed_in_directory' => false] + self::ON, $late);
        $this->assertFileDoesNotExist($kept);
    }

    private function keptPath(): string
    {
        return str_replace('.txt', '-kept.txt', config('ern.restore_switches'));
    }

    public function test_a_damaged_kept_list_is_named(): void
    {
        $file = $this->backup();
        file_put_contents($this->keptPath(), 'broken');

        $out = $this->restore($file, 1);

        $this->assertStringContainsString('The list '.basename($this->keptPath()).', with the switches', $out);
        $this->assertStringContainsString('The database was not changed.', $out);
        $this->assertFalse(app()->isDownForMaintenance());
    }

    public function test_the_kept_lines_go_after_31_days(): void
    {
        file_put_contents($this->keptPath(), "ern-restore-switches v1\n5 1 photo\nend\n");
        touch($this->keptPath(), now()->getTimestamp());
        $this->travel(30)->days();
        $this->backup();
        $this->assertFileExists($this->keptPath());
        $this->travel(2)->days();
        $this->backup();
        $this->assertFileDoesNotExist($this->keptPath());
    }

    public function test_the_list_stays_as_long_as_the_mark_stays(): void
    {
        $file = $this->backup();
        $this->member->forceFill(['show_photo_on_about' => false])->save();
        $this->app->instance(UnfinishedRestore::class, new class extends UnfinishedRestore
        {
            public function finish(): void
            {
                throw new \RuntimeException('no');
            }
        });
        $this->restore($file, 1);
        $this->assertFileExists(config('ern.restore_switches'));

        $this->app->forgetInstance(UnfinishedRestore::class);
        $this->restore($file);
        $this->same(['show_photo_on_about' => false] + self::ON, $this->member);
    }

    public function test_a_half_filled_database_makes_nobody_known_who_is_not_on_the_list(): void
    {
        $file = $this->backup();
        $other = $this->person('Other', self::ON);
        app(MemberSwitches::class)->write([$other->id.' '.$other->created_at->getTimestamp() => ['on']]);
        app(UnfinishedRestore::class)->begin($file);

        // The site is open, and the row of the member came out of a backup.
        $this->restore($file);
        $this->same(self::OFF, $this->member);
    }

    public function test_a_switch_changed_while_the_site_was_open_survives_a_run_that_stops_early(): void
    {
        $file = $this->backup();
        app(UnfinishedRestore::class)->begin($file);
        $this->member->forceFill(['show_photo_on_about' => false])->save();
        // The safety copy fails.
        $this->app->bind(SqlDumper::class, fn () => throw_if(app()->isDownForMaintenance(), new \RuntimeException('no')) ?: new SqlDumper);
        $this->assertStringContainsString('The safety copy could not be saved', $this->restore($file, 1));
        $this->assertTrue(app()->isDownForMaintenance());

        $this->app->bind(SqlDumper::class, fn () => new SqlDumper);
        $out = $this->restore($file);
        // The list of the first run is gone, so everything is hidden.
        $this->same(self::OFF, $this->member);
        $this->assertStringContainsString('What some members had switched off is lost', $out);
    }

    public function test_a_list_that_cannot_be_written_stops_before_the_database_changes(): void
    {
        $file = $this->backup();
        $this->person('Later', self::ON);
        config(['ern.restore_switches' => '/nowhere/restore-switches.txt']);

        $this->assertStringContainsString('The database was not changed.', $this->restore($file, 1));
        $this->assertSame(1, User::where('first_name', 'Later')->count());
        $this->assertFalse(app(UnfinishedRestore::class)->exists());
        $this->assertFalse(app()->isDownForMaintenance());
    }

    public function test_after_a_lost_database_everything_is_hidden_because_the_switches_are_not_known(): void
    {
        $this->link(Researcher::factory()->withWorks(4)->create());
        $changed = DB::table('users')->where(fn ($query) => $query->where('show_photo_on_about', true)->orWhere('listed_in_directory', true)
            ->orWhere('show_discord_in_directory', true)->orWhere('members_may_write', true))->count();
        $file = $this->backup();
        Artisan::call('db:wipe', ['--force' => true]);

        $out = $this->restore($file);
        $this->assertStringContainsString('everything of theirs is hidden now: photo on About Us, directory, Discord name, messages from members and link to the atlas. Members changed: '.$changed.'.', $out);
        $this->same(self::OFF, $this->member);
        $this->assertNull($this->linked());

        // Whoever switches something on again keeps it through the next restore.
        DB::table('users')->where('id', $this->member->id)->update(['listed_in_directory' => true]);
        $this->assertStringNotContainsString('is hidden now', $this->restore($this->backup()));
        $this->same(['listed_in_directory' => true] + self::OFF, $this->member);
    }

    public function test_after_a_stopped_upload_the_members_are_still_there_and_nobody_is_hidden(): void
    {
        $file = $this->backup();
        $this->member->forceFill(['show_photo_on_about' => false])->save();
        Artisan::call('down');

        $out = $this->restore($file);
        $this->assertStringContainsString('Not all switches that were off before may be known', $out);
        $this->assertStringNotContainsString('is lost', $out);
        $this->same(['show_photo_on_about' => false] + self::ON, $this->member);
    }

    public function test_a_first_try_that_fails_after_a_lost_database_hides_everything_in_the_second(): void
    {
        $good = $this->backup();
        $broken = $this->brokenBackup();
        Artisan::call('db:wipe', ['--force' => true]);
        $this->restore($broken, 1);

        $this->assertStringContainsString('What some members had switched off is lost', $this->restore($good));
        $this->same(self::OFF, $this->member);
    }

    public function test_after_a_loss_an_older_and_then_a_newer_backup_show_nobody_who_is_unknown(): void
    {
        $old = $this->backup();
        $late = $this->person('Late', self::ON);
        $newer = $this->backup();
        $late->forceFill(['show_photo_on_about' => false])->save();
        Artisan::call('db:wipe', ['--force' => true]);

        $this->restore($old);
        DB::table('users')->where('id', $this->member->id)->update(['listed_in_directory' => true]);
        $this->assertStringContainsString('What some members had switched off is lost', $this->restore($newer));

        $this->same(self::OFF, $late);
        $this->same(['listed_in_directory' => true] + self::OFF, $this->member);
    }

    public function test_a_new_admin_on_an_empty_server_does_not_make_the_others_known(): void
    {
        $file = $this->backup();
        Artisan::call('db:wipe', ['--force' => true]);
        Artisan::call('migrate', ['--force' => true]);
        $this->travel(1)->minutes();
        User::factory()->withRoles(Role::Admin)->create();

        $this->assertStringContainsString('What some members had switched off is lost', $this->restore($file));
        $this->same(self::OFF, $this->member);
    }

    public function test_a_list_of_the_version_before_that_knows_nobody_hides_everybody(): void
    {
        $file = $this->backup();
        $this->restore($this->brokenBackup(), 1);
        file_put_contents(config('ern.restore_switches'), "ern-restore-switches v1 not-known\nend\n");

        $this->restore($file);
        $this->same(self::OFF, $this->member);
    }

    public function test_a_newer_backup_after_an_older_one_hides_nobody_who_is_known(): void
    {
        $old = $this->backup();
        $late = $this->person('Late', self::ON);
        $newer = $this->backup();

        $this->restore($old);
        $this->assertStringNotContainsString('is hidden now', $this->restore($newer));
        $this->same(self::ON, $late);
        $this->same(self::ON, $this->member);
    }

    public function test_a_failure_while_hiding_keeps_the_site_closed(): void
    {
        $file = $this->backup();
        $this->app->instance(MemberSwitches::class, new class extends MemberSwitches
        {
            public function hideUnknown(array $off): int
            {
                throw new \RuntimeException('no');
            }
        });

        $this->restore($file, 1);
        $this->assertTrue(app()->isDownForMaintenance());
        $this->assertTrue(app(UnfinishedRestore::class)->exists());
    }

    private function link(?Researcher $person): void
    {
        DB::table('users')->where('id', $this->member->id)->update(['researcher_id' => $person?->id]);
    }

    private function linked(): ?int
    {
        return DB::table('users')->where('id', $this->member->id)->value('researcher_id');
    }

    public function test_a_link_to_the_atlas_that_was_removed_after_the_backup_stays_away(): void
    {
        $this->link(Researcher::factory()->withWorks(1)->create());
        $file = $this->backup();
        $this->link(null);

        $this->assertStringContainsString('link to the atlas): 1 members.', $this->restore($file));
        $this->assertNull($this->linked());
        $this->same(self::ON, $this->member);
    }

    public function test_a_changed_link_does_not_bring_the_old_one_back_and_an_unchanged_one_stays(): void
    {
        [$a, $b] = [Researcher::factory()->withWorks(1)->create(), Researcher::factory()->withWorks(1)->create()];
        $this->link($a);
        $file = $this->backup();
        $this->assertStringContainsString('link to the atlas): 0 members.', $this->restore($file));
        $this->assertSame($a->id, $this->linked());

        $this->link($b);
        $this->restore($file);
        $this->assertNull($this->linked());
    }

    public function test_a_link_removed_before_a_failed_restore_stays_away_after_the_next_one(): void
    {
        $person = Researcher::factory()->withWorks(1)->create();
        $this->link($person);
        $file = $this->backup();
        $this->restore($this->brokenBackup(), 1);
        $this->assertStringContainsString(' atlas-'.$person->id.'-'.$person->created_at->getTimestamp()."\n", (string) file_get_contents(config('ern.restore_switches')));
        $this->restore($file);
        $this->assertSame($person->id, $this->linked());

        $this->link(null);
        $this->restore($this->brokenBackup(), 1);
        $this->restore($file);
        $this->assertNull($this->linked());
    }

    public function test_two_lists_that_contradict_each_other_leave_no_link(): void
    {
        [$a, $b] = [Researcher::factory()->withWorks(1)->create(), Researcher::factory()->withWorks(1)->create()];
        $this->link($a);
        $file = $this->backup();
        $this->link($b);
        app(MemberSwitches::class)->write([$this->member->id.' '.$this->member->created_at->getTimestamp() => ['atlas-'.$a->id.'-'.$a->created_at->getTimestamp()]]);
        app(UnfinishedRestore::class)->begin($file);
        // Something opened the site in between: the list of the first run says A, the database says B.
        $this->restore($file);
        $this->assertNull($this->linked());
    }

    public function test_a_backup_from_before_the_link_existed_is_restored_without_a_link(): void
    {
        $file = $this->backup();
        $text = (string) gzdecode((string) Storage::disk('backups')->get($file));
        $this->assertStringContainsString('researcher_id', $text);
        $this->link(Researcher::factory()->withWorks(1)->create());
        // Nothing in this backup knows a link: the column is empty in every row.
        $this->assertStringContainsString('link to the atlas): 0 members.', $this->restore($file));
        $this->assertNull($this->linked());
    }

    public function test_an_old_list_without_the_word_changes_no_link_and_a_reused_number_is_another_person(): void
    {
        $person = Researcher::factory()->withWorks(1)->create();
        $this->link($person);
        $key = $this->member->id.' '.$this->member->created_at->getTimestamp();
        $switches = app(MemberSwitches::class);
        $this->assertSame(1, $switches->apply([$key => ['photo']]));
        $this->assertSame($person->id, $this->linked());
        $this->assertSame(0, $switches->apply([$key => ['atlas-'.$person->id.'-'.$person->created_at->getTimestamp()]]));
        $this->assertSame(1, $switches->apply([$key => ['atlas-'.$person->id.'-'.($person->created_at->getTimestamp() - 60)]]));
        $this->assertNull($this->linked());
    }

    public function test_an_objection_after_the_backup_and_a_request_to_leave_take_the_link_too(): void
    {
        $person = Researcher::factory()->withWorks(1)->create();
        $this->link($person);
        $file = $this->backup();
        Objection::store($person);
        $this->assertNull($this->linked());
        $this->restore($file);
        $this->assertNull($this->linked());

        $other = Researcher::factory()->withWorks(1)->create();
        $this->link($other);
        $file = $this->backup();
        $this->member->forceFill(['membership_end_requested_at' => now()])->save();
        $this->restore($file);
        $this->assertNull($this->linked());
    }

    public function test_the_output_says_that_addresses_are_old_and_names_nobody(): void
    {
        $file = $this->backup();
        $this->member->forceFill(['email' => 'new-address@example.test', 'show_photo_on_about' => false])->save();

        $out = $this->restore($file);

        $this->assertStringContainsString('E-mail addresses that members changed after the backup are back to the old ones', $out);
        foreach (['Rafael', 'Monteiro', 'invented-', 'example.test'] as $personal) {
            $this->assertStringNotContainsString($personal, $out);
        }
    }

    /** R1-83: whoever left after the backup would be a member again, get e-mails and vote, and nobody would know. */
    public function test_a_request_to_leave_and_invitations_by_post_from_after_the_backup_are_kept_with_their_time(): void
    {
        $other = $this->person('Selma', self::ON);
        $file = $this->backup();
        $asked = now()->toDateTimeString();
        $this->member->forceFill(['membership_end_requested_at' => $asked])->save();
        $other->forceFill(['invite_by_post' => true, 'invite_by_post_at' => $asked])->save();

        $out = $this->restore($file);

        $this->assertSame($asked, $this->member->fresh()->membership_end_requested_at->toDateTimeString());
        $this->assertFalse((bool) $this->member->fresh()->invite_by_post);
        $this->assertNull($other->fresh()->membership_end_requested_at);
        $this->assertTrue($other->fresh()->invite_by_post);
        $this->assertSame($asked, $other->fresh()->invite_by_post_at->toDateTimeString());
        $this->same(self::ON, $other);
        $this->assertStringContainsString('Requests to end the membership put back: 1. Invitations by post switched on again: 1.', $out);
        $this->assertStringNotContainsString('Rafael', $out);
        $this->assertSame([$other->id], (new MailingRecipients)->query()->whereIn('id', [$this->member->id, $other->id])->pluck('id')->all());
    }

    public function test_a_request_to_leave_survives_a_failed_restore_and_a_request_in_the_backup_keeps_its_own_time(): void
    {
        $other = $this->person('Selma', self::ON);
        $early = now()->toDateTimeString();
        $other->forceFill(['membership_end_requested_at' => $early])->save();
        $file = $this->backup();
        $asked = now()->toDateTimeString();
        $this->member->forceFill(['membership_end_requested_at' => $asked])->save();

        $this->restore($this->brokenBackup(), 1);
        $out = $this->restore($file);

        $this->assertSame($asked, $this->member->fresh()->membership_end_requested_at->toDateTimeString());
        $this->assertSame($early, $other->fresh()->membership_end_requested_at->toDateTimeString());
        $this->assertStringContainsString('Requests to end the membership put back: 1.', $out);
    }

    private function asks(User $user, bool $asks = true): string
    {
        $at = $asks ? now()->toDateTimeString() : null;
        $user->forceFill(['membership_end_requested_at' => $at, 'invite_by_post' => $asks, 'invite_by_post_at' => $at])->save();
        $this->travel(1)->minutes();

        return (string) $at;
    }

    public function test_undoing_a_wrong_restore_does_not_bring_back_a_request_that_was_closed(): void
    {
        $this->asks($this->member);
        $wrong = $this->backup();
        $this->asks($this->member, false);
        $right = $this->backup();

        $out = $this->restore($wrong);
        $this->assertNotNull($this->member->fresh()->membership_end_requested_at);
        $this->assertStringContainsString('not so before the restore: 1 members marked as leaving, 1 members with invitations by post.', $out);

        $out = $this->restore($right);
        $this->assertNull($this->member->fresh()->membership_end_requested_at);
        $this->assertFalse((bool) $this->member->fresh()->invite_by_post);
        $this->assertStringContainsString('put back: 0. Invitations by post switched on again: 0.', $out);
        $this->assertStringContainsString('are not in this backup, although it is newer: 1.', $out);
        $this->assertStringNotContainsString('not so before the restore', $out);
    }

    public function test_a_request_that_was_closed_and_sent_again_has_its_new_time(): void
    {
        $this->asks($this->member);
        $file = $this->backup();
        $this->asks($this->member, false);
        $again = $this->asks($this->member);

        $out = $this->restore($file);
        $this->assertSame($again, $this->member->fresh()->membership_end_requested_at->toDateTimeString());
        $this->assertSame($again, $this->member->fresh()->invite_by_post_at->toDateTimeString());
        $this->assertStringNotContainsString('not so before the restore', $out);
    }

    public function test_a_request_of_a_member_who_is_missing_in_the_first_backup_comes_back_with_the_newer_one(): void
    {
        $old = $this->backup();
        $new = $this->person('Selma', self::ON);
        $newer = $this->backup();
        $asked = $this->asks($new);

        $this->restore($old);
        $this->restore($newer);
        $this->assertSame($asked, $new->fresh()->membership_end_requested_at->toDateTimeString());
    }

    public function test_the_output_says_when_requests_to_leave_may_be_missing(): void
    {
        $file = $this->backup();
        $this->assertStringNotContainsString('may be missing. Compare the members', $this->restore($file));

        DB::table('users')->update(self::OFF);
        $file = $this->backup();
        Artisan::call('db:wipe', ['--force' => true]);
        // Nobody has anything to hide, and still nobody knows who asked to leave.
        $this->assertStringContainsString('Requests to end a membership and to get invitations by post may be missing.', $this->restore($file));
    }
}
