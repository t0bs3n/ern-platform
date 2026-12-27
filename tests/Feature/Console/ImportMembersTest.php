<?php

namespace Tests\Feature\Console;

use App\Enums\Role;
use App\Members\MemberImportFile;
use App\Members\MembershipKind;
use App\Models\MemberAdminLog;
use App\Models\SystemValue;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\HadATrialRun;
use Tests\TestCase;

/**
 * R1-19: ern:import-members. Built and tested with the invented file tests/fixtures/members-import.csv only.
 * The output holds counts, row numbers and fixed words: the tests check it against every cell of the file.
 */
class ImportMembersTest extends TestCase
{
    use HadATrialRun, RefreshDatabase;

    private const HEADER = 'first_name,last_name,email,institution,country,city,career_stage,interests,orcid,discord_name,member_since';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Mail::fake();
        $this->env('production');
    }

    private function env(string $env): void
    {
        $this->app['env'] = $env;
        config(['app.env' => $env]);
    }

    private function fixture(): string
    {
        return File::get(base_path('tests/fixtures/members-import.csv'));
    }

    private function place(string $content): void
    {
        Storage::disk('local')->put(MemberImportFile::PATH, $content);
    }

    /** One valid row, with changes. @param array<string, string> $change */
    private function line(array $change = []): string
    {
        $row = ['first_name' => 'Nora', 'last_name' => 'Probe', 'email' => 'nora.probe@example.test', 'institution' => 'Institute (example)',
            'country' => 'Spain', 'city' => '', 'career_stage' => 'Student', 'interests' => '', 'orcid' => '', 'discord_name' => '', 'member_since' => ''];

        return implode(',', array_map(fn ($v) => str_contains($v, ',') || str_contains($v, '"') || str_contains($v, "\n") ? '"'.str_replace('"', '""', $v).'"' : $v, array_values(array_merge($row, $change))));
    }

    /** @return array{int, string} */
    private function importRun(array $options = []): array
    {
        if ($options === []) {
            $this->hadATrialRun(MemberImportFile::PATH);
        }
        $code = Artisan::call('ern:import-members', $options);

        return [$code, Artisan::output()];
    }

    private function fileIsThere(): bool
    {
        return Storage::disk('local')->exists(MemberImportFile::PATH);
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
        $this->assertSame(0, User::count());
        $this->assertTrue($this->fileIsThere());
        $this->assertNull(SystemValue::time(SystemValue::MEMBERS_IMPORTED_AT));
    }

    public function test_env_production_on_the_command_line_does_not_get_past_the_settings_file(): void
    {
        $this->place($this->fixture());
        $this->env('staging');

        $this->artisan('ern:import-members', ['--env' => 'production'])
            ->expectsOutputToContain('This command runs on the live site only.')
            ->assertExitCode(1);
        $this->assertSame(0, User::count());
    }

    public function test_the_invented_file_imports_approved_members_without_passwords(): void
    {
        $this->place($this->fixture());

        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Imported 12 members. Skipped 0 already on the platform. The file was deleted from the server. Next: send the invitations.', $out);
        $this->assertSame(12, User::count());

        $ada = User::where('email', 'ada.testfeld@example.test')->sole();
        $this->assertSame('Ada', $ada->first_name);
        $this->assertSame('Testfeld', $ada->last_name);
        $this->assertSame('University of Exampleton (example)', $ada->institution);
        $this->assertSame('Germany', $ada->country);
        $this->assertSame('Exampleburg', $ada->city);
        $this->assertSame('PhD student', $ada->career_stage);
        $this->assertSame('esports economics, game studies', $ada->interests);
        $this->assertSame('0000-0002-1825-0097', $ada->orcid);
        $this->assertSame('ada_example', $ada->discord_name);
        $this->assertMatchesRegularExpression('/\Aada-testfeld-[a-z0-9]{6}\z/', $ada->slug);
        $this->assertSame('2019-03-14 00:00:00', $ada->approved_at->utc()->format('Y-m-d H:i:s'));

        $chloe = User::where('email', 'chloe.mueller@example.test')->sole();
        $this->assertSame('Chloé', $chloe->first_name);
        $this->assertSame('Müller-Åkesson', $chloe->last_name);

        $bruno = User::where('email', 'bruno.beispiel@example.test')->sole();
        $this->assertNull($bruno->city);
        $this->assertEqualsWithDelta(now()->timestamp, $bruno->approved_at->timestamp, 5, 'empty member_since: the time of the import');

        foreach (User::all() as $member) {
            $this->assertNull($member->password);
            $this->assertNull($member->email_verified_at);
            $this->assertNotNull($member->approved_at);
            $this->assertNotNull($member->imported_at);
            $this->assertNull($member->invited_at);
            $this->assertFalse($member->listed_in_directory);
            $this->assertFalse($member->open_to_collaboration);
            $this->assertFalse($member->show_discord_in_directory);
            $this->assertSame([Role::Member], $member->roles->pluck('role')->all());
        }
        $this->assertSame(0, User::inDirectory()->count());
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_slugs_are_unique_for_two_people_with_one_name(): void
    {
        $this->place(self::HEADER."\n".$this->line()."\n".$this->line(['email' => 'nora.two@example.test'])."\n");

        $this->importRun();

        $slugs = User::pluck('slug')->all();
        $this->assertCount(2, array_unique($slugs));
        foreach ($slugs as $slug) {
            $this->assertMatchesRegularExpression('/\Anora-probe-[a-z0-9]{6}\z/', $slug);
        }
    }

    public function test_a_trial_run_writes_nothing_and_keeps_the_file(): void
    {
        $this->place($this->fixture());

        [$code, $out] = $this->importRun(['--dry-run' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Trial run: nothing was written.', $out);
        $this->assertStringContainsString('Ready to import: 12', $out);
        $this->assertStringContainsString('Problems: 0', $out);
        $this->assertSame(0, User::count());
        // Only the note that this file was tried: two checksums, nothing from the file (R1-92, R1-93).
        $note = SystemValue::query()->sole();
        $this->assertSame('trial_run.'.MemberImportFile::PATH, $note->key);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64} [0-9a-f]{64}\z/', $note->value);
        $this->assertSame(0, MemberAdminLog::count());
        $this->assertTrue($this->fileIsThere());
    }

    public function test_the_file_is_deleted_after_a_successful_import(): void
    {
        $this->place($this->fixture());

        $this->importRun();

        $this->assertFalse($this->fileIsThere());
        $this->assertNotNull(SystemValue::time(SystemValue::MEMBERS_IMPORTED_AT));
    }

    public function test_a_list_without_a_new_member_does_not_use_up_the_one_import(): void
    {
        User::factory()->create(['email' => 'nora.probe@example.test']);
        foreach ([self::HEADER."\n", self::HEADER."\n,,,,,,,,,,\n", self::HEADER."\n".$this->line()."\n"] as $content) {
            $this->place($content);
            foreach ([['--dry-run' => true], []] as $options) {
                [$code, $out] = $this->importRun($options);
                $this->assertSame(1, $code, $out);
                $this->assertStringContainsString('The file has no new member.', $out);
            }
            $this->assertTrue($this->fileIsThere());
            $this->assertNull(SystemValue::time(SystemValue::MEMBERS_IMPORTED_AT));
        }

        // The right list still goes in.
        $this->place($this->fixture());
        [$code, $out] = $this->importRun();
        $this->assertSame(0, $code, $out);
    }

    public function test_a_new_file_placed_during_the_import_stays_and_is_named(): void
    {
        $this->place(self::HEADER."\n".$this->line()."\n");
        $new = self::HEADER."\n".$this->line(['email' => 'other.probe@example.test'])."\n";
        User::created(fn () => $this->place($new));

        [$code, $out] = $this->importRun();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Imported 1 members. A new file was placed while this ran. It was not read and is still on the server. The import runs once: delete the file', $out);
        $this->assertSame($new, Storage::disk('local')->get(MemberImportFile::PATH));
        $this->assertSame(1, User::count());
    }

    public function test_a_second_import_is_refused_and_deletes_the_file(): void
    {
        $this->place($this->fixture());
        $this->importRun();
        $this->place($this->fixture());

        foreach ([[], ['--dry-run' => true]] as $options) {
            $this->place($this->fixture());
            [$code, $out] = $this->importRun($options);
            $this->assertSame(1, $code);
            $this->assertStringContainsString('The members were imported on '.now()->toDateString().' already. The import runs once. The file was deleted.', $out);
            $this->assertFalse($this->fileIsThere());
        }
        $this->assertSame(12, User::count());
    }

    public function test_an_address_already_on_the_platform_is_skipped_by_row_number(): void
    {
        User::factory()->create(['email' => 'nora.probe@example.test']);
        User::factory()->create(['email' => 'second@example.test', 'approved_at' => null]);
        $this->place(self::HEADER."\n".$this->line(['email' => ' Nora.Probe@Example.test '])."\n".$this->line(['email' => 'new.one@example.test'])."\n".$this->line(['email' => 'SECOND@example.test'])."\n");

        [$trial, $out] = $this->importRun(['--dry-run' => true]);
        $this->assertSame(0, $trial);
        $this->assertStringContainsString('Already on the platform (skipped): rows 2, 4', $out);
        $this->assertStringContainsString('Ready to import: 1', $out);

        [$code, $out] = $this->importRun();
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Imported 1 members. Skipped 2 already on the platform.', $out);
        $this->assertSame(3, User::count());
        $this->assertSame(1, User::whereNotNull('imported_at')->count());
    }

    public function test_the_same_address_twice_in_the_file_is_reported_for_both_rows_and_nothing_is_imported(): void
    {
        $this->place(self::HEADER."\n".$this->line()."\n".$this->line(['email' => 'other@example.test'])."\n".$this->line(['first_name' => 'Nina', 'email' => ' NORA.PROBE@example.test'])."\n");

        [$code, $out] = $this->importRun();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Row 2: same e-mail address as row 4', $out);
        $this->assertStringContainsString('Row 4: same e-mail address as row 2', $out);
        $this->assertStringNotContainsString('Row 3', $out);
        $this->assertStringContainsString('Nothing was imported.', $out);
        $this->assertSame(0, User::count());
        $this->assertTrue($this->fileIsThere());
    }

    public function test_broken_rows_are_reported_by_row_number_with_the_reason(): void
    {
        $cases = [
            'cannot be read' => $this->line().',extra,cell',
            'first name missing' => $this->line(['first_name' => '']),
            'first name too long' => $this->line(['first_name' => str_repeat('a', 101)]),
            'last name missing' => $this->line(['last_name' => '']),
            'last name too long' => $this->line(['last_name' => str_repeat('a', 101)]),
            'e-mail address missing' => $this->line(['email' => '']),
            'e-mail address not valid' => $this->line(['email' => 'not-an-address']),
            'institution too long' => $this->line(['institution' => str_repeat('a', 256)]),
            'country too long' => $this->line(['country' => str_repeat('a', 101)]),
            'city too long' => $this->line(['city' => str_repeat('a', 101)]),
            'career stage not one of the six' => $this->line(['career_stage' => 'Wizard']),
            'interests too long' => $this->line(['interests' => str_repeat('a', 1001)]),
            'ORCID not in the form 0000-0000-0000-0000' => $this->line(['orcid' => '12345']),
            'Discord name too long' => $this->line(['discord_name' => str_repeat('a', 101)]),
            'member since not a date like 2019-03-14, from 2000 until today' => $this->line(['member_since' => '14.03.2019']),
            'control character in a field' => $this->line(['institution' => "Bad\x01Cell"]),
        ];
        $lines = [];
        $n = 0;
        foreach ($cases as $reason => $line) {
            $n++;
            // Every row has its own address, so only the one reason shows.
            $lines[] = preg_replace('/nora\.probe@example\.test/', 'row'.$n.'@example.test', $line, 1);
        }
        $this->place(self::HEADER."\n".implode("\n", $lines)."\n");

        [$code, $out] = $this->importRun();

        $this->assertSame(1, $code);
        $row = 1;
        foreach (array_keys($cases) as $reason) {
            $row++;
            $this->assertStringContainsString('Row '.$row.': '.$reason."\n", $out, $reason);
        }
        $this->assertSame(0, User::count());
    }

    public function test_more_dates_that_are_not_allowed(): void
    {
        $future = now()->addDay()->toDateString();
        $this->place(self::HEADER."\n".$this->line(['member_since' => $future])."\n".$this->line(['email' => 'b@example.test', 'member_since' => '1999-12-31'])."\n".$this->line(['email' => 'c@example.test', 'member_since' => '2021-02-30'])."\n");

        [, $out] = $this->importRun(['--dry-run' => true]);

        $this->assertStringContainsString('Row 2: member since not a date like 2019-03-14, from 2000 until today', $out);
        $this->assertStringContainsString('Row 3: member since not a date like 2019-03-14, from 2000 until today', $out);
        $this->assertStringContainsString('Row 4: member since not a date like 2019-03-14, from 2000 until today', $out);
    }

    public function test_an_address_that_can_never_receive_mail_is_not_valid(): void
    {
        $this->place(self::HEADER."\n".$this->line(['email' => 'someone@members.invalid'])."\n");

        [, $out] = $this->importRun(['--dry-run' => true]);

        $this->assertStringContainsString('Row 2: e-mail address not valid', $out);
    }

    public function test_a_file_with_problems_imports_nothing_and_is_kept(): void
    {
        $this->place(self::HEADER."\n".$this->line()."\n".$this->line(['email' => 'broken'])."\n");

        [$code, $out] = $this->importRun();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Fix the rows above in the spreadsheet, place the file again and start with a trial run. Nothing was imported.', $out);
        $this->assertSame(0, User::count());
        $this->assertNull(SystemValue::time(SystemValue::MEMBERS_IMPORTED_AT));
        $this->assertTrue($this->fileIsThere());

        [$trial] = $this->importRun(['--dry-run' => true]);
        $this->assertSame(1, $trial, 'a trial run with problems turns the workflow red');
    }

    public function test_empty_rows_are_skipped_and_counted(): void
    {
        $this->place(self::HEADER."\n".$this->line()."\n,,,,,,,,,,\n\n".$this->line(['email' => 'b@example.test'])."\n");

        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $this->assertSame(2, User::count());

        $this->place(self::HEADER."\n".$this->line()."\n,,,,,,,,,,\n\n");
        SystemValue::query()->delete();
        [, $out] = $this->importRun(['--dry-run' => true]);
        $this->assertStringContainsString('Empty rows skipped: 2', $out);
    }

    public function test_a_semicolon_file_and_a_file_with_bom_and_crlf_import_alike(): void
    {
        $this->place("\xEF\xBB\xBFFirst name;Last name;E-mail;Research interests;Member since\r\nAda;Testfeld;ada@example.test;\"esports, law\";2020-05-01\r\nBruno;Beispiel;bruno@example.test;;\r\n");

        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $ada = User::where('email', 'ada@example.test')->sole();
        $this->assertSame('esports, law', $ada->interests);
        $this->assertSame('2020-05-01', $ada->approved_at->utc()->toDateString());
        $this->assertSame(2, User::count());
    }

    public function test_line_breaks_in_the_interests_become_one_space_and_in_other_cells_are_refused(): void
    {
        $this->place(self::HEADER."\n".$this->line(['interests' => "one,\ntwo\tthree"])."\n");
        [$code] = $this->importRun();
        $this->assertSame(0, $code);
        $this->assertSame('one, two three', User::sole()->interests);

        SystemValue::query()->delete();
        User::query()->delete();
        $this->place(self::HEADER."\n".$this->line(['institution' => "Line one\nline two"])."\n");
        [, $out] = $this->importRun(['--dry-run' => true]);
        $this->assertStringContainsString('Row 2: control character in a field', $out);
    }

    public function test_a_file_that_is_not_utf8_is_refused(): void
    {
        $this->place(mb_convert_encoding(self::HEADER."\nAda,Testfeld,ada@example.test,Universität (example),,,,,,,\n", 'ISO-8859-1', 'UTF-8'));

        [$code, $out] = $this->importRun();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('The file is not saved as UTF-8. In the spreadsheet choose "CSV UTF-8" when saving. Nothing was imported.', $out);
        $this->assertSame(0, User::count());
        $this->assertTrue($this->fileIsThere());
    }

    public function test_an_unknown_column_is_refused_by_number_without_its_text(): void
    {
        $this->place("first_name,last_name,email,secret_notes_column\nAda,Testfeld,ada@example.test,x\n");

        [$code, $out] = $this->importRun();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Column 4 is not one of the columns this import knows. Remove it from the file. Nothing was imported.', $out);
        $this->assertStringNotContainsString('secret_notes', $out);
        $this->assertSame(0, User::count());
    }

    public function test_a_file_without_the_column_row_is_refused_without_repeating_it(): void
    {
        $this->place("Ada,Testfeld,ada.first@example.test,Somewhere (example)\nBruno,Beispiel,bruno@example.test,\n");

        [$code, $out] = $this->importRun();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('The first row must name the columns first_name, last_name and email (docs/DEPLOY.md). Nothing was imported.', $out);
        $this->assertStringNotContainsString('Ada', $out);
        $this->assertStringNotContainsString('ada.first', $out);

        // A column named twice, or a missing required column, is the same refusal.
        foreach (["first_name,first_name,last_name,email\nA,B,C,d@example.test\n", "first_name,email\nA,d@example.test\n"] as $content) {
            $this->place($content);
            [, $out] = $this->importRun();
            $this->assertStringContainsString('The first row must name the columns', $out);
        }
    }

    public function test_a_missing_file_a_symlink_and_a_too_large_file_are_refused(): void
    {
        [$code, $out] = $this->importRun();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('There is no file at shared/storage/app/private/imports/members.csv. Place it there with the file manager.', $out);

        $this->place(self::HEADER."\n".str_repeat('x', MemberImportFile::MAX_BYTES + 1));
        [$code, $out] = $this->importRun();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('The file is larger than 2 MB. Nothing was imported.', $out);

        $target = tempnam(sys_get_temp_dir(), 'ern-members-');
        file_put_contents($target, $this->fixture());
        $path = Storage::disk('local')->path(MemberImportFile::PATH);
        @unlink($path);
        symlink($target, $path);
        [$code, $out] = $this->importRun();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('The file or its folder is a link, not a real file.', $out);
        $this->assertSame(0, User::count());
        @unlink($path);
        @unlink($target);
    }

    public function test_more_than_5000_rows_are_refused(): void
    {
        $this->place(self::HEADER."\n".str_repeat($this->line()."\n", MemberImportFile::MAX_ROWS + 1));

        [$code, $out] = $this->importRun(['--dry-run' => true]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('The file has more than 5000 rows. Nothing was imported.', $out);
    }

    public function test_a_database_error_rolls_back_everything_and_shows_only_the_row_and_class(): void
    {
        $this->place(self::HEADER."\n".$this->line(['email' => 'one@example.test'])."\n".$this->line(['email' => 'two@example.test'])."\n".$this->line(['email' => 'secret.third@example.test'])."\n");
        User::creating(function (User $user) {
            if ($user->email === 'secret.third@example.test') {
                throw new \RuntimeException('Database says no to '.$user->email.' '.$user->first_name);
            }
        });

        try {
            [$code, $out] = $this->importRun();
        } finally {
            User::flushEventListeners();
        }

        $this->assertSame(1, $code);
        $this->assertStringContainsString('The database refused row 4 (RuntimeException). Nothing was imported.', $out);
        $this->assertStringNotContainsString('secret.third', $out);
        $this->assertStringNotContainsString('Nora', $out);
        $this->assertSame(0, User::count());
        $this->assertNull(SystemValue::time(SystemValue::MEMBERS_IMPORTED_AT));
        // The note of the trial run is rolled back too, so the same file can be imported as soon as the database is well again.
        $this->assertSame(1, SystemValue::count());
        $this->assertSame(0, MemberAdminLog::count());
        $this->assertTrue($this->fileIsThere());
    }

    public function test_addresses_that_the_database_treats_as_equal_roll_the_whole_import_back(): void
    {
        if (getenv('ERN_EXPECT_DB') !== 'mysql') {
            $this->markTestSkipped('Needs the utf8mb4_unicode_ci collation of MySQL or MariaDB.');
        }
        // PHP sees two addresses, the database sees one.
        $this->place(self::HEADER."\n".$this->line(['email' => 'a@strasse.example.test'])."\n".$this->line(['email' => 'a@straße.example.test'])."\n");

        [$code, $out] = $this->importRun();

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('Row 3: same e-mail address as row 2. Nothing was imported.', $out);
        $this->assertSame(0, User::count());
        $this->assertTrue($this->fileIsThere());
    }

    public function test_the_output_and_the_log_hold_no_personal_data(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged) {
            $logged[] = $log->message.' '.json_encode($log->context);
        });

        $cells = [];
        $rows = array_map('str_getcsv', array_slice(explode("\n", trim($this->fixture())), 1));
        foreach ($rows as $row) {
            foreach ($row as $cell) {
                if (strlen($cell) > 4) {
                    $cells[] = $cell;
                }
            }
        }

        // A trial run, a refused run (one broken row), and the import.
        $outputs = [];
        $this->place($this->fixture());
        $outputs[] = $this->importRun(['--dry-run' => true])[1];
        $this->place(str_replace('ada.testfeld@example.test', 'broken', $this->fixture()));
        $outputs[] = $this->importRun()[1];
        $this->place($this->fixture());
        $outputs[] = $this->importRun()[1];

        $text = implode("\n", $outputs).implode("\n", $logged);
        $this->assertNotSame('', trim($outputs[2]));
        foreach ($cells as $cell) {
            $this->assertStringNotContainsString($cell, $text, 'A cell of the file appeared in the output or the log.');
        }
        foreach (['Ada', 'Testfeld', 'example.test', '(example)', 'first_name', 'member_since'] as $word) {
            $this->assertStringNotContainsString($word, $text);
        }
    }

    public function test_the_import_writes_one_log_line_with_the_count(): void
    {
        $this->place($this->fixture());

        $this->importRun();

        $log = MemberAdminLog::where('action', 'members_imported')->sole();
        $this->assertNull($log->actor_id);
        $this->assertNull($log->member_id);
        $this->assertNull($log->role);
        $this->assertSame('rows:12', $log->detail);
        $this->assertSame(1, MemberAdminLog::count());
    }

    public function test_the_guard_runs_before_the_once_only_branch(): void
    {
        SystemValue::put(SystemValue::MEMBERS_IMPORTED_AT, '2026-12-20');
        $this->place($this->fixture());
        $this->env('staging');

        [$code, $out] = $this->importRun();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('This command runs on the live site only.', $out);
        $this->assertTrue($this->fileIsThere());
    }

    public function test_an_address_the_database_treats_as_the_same_is_reported_as_already_on_the_platform_in_the_trial_run_too(): void
    {
        if (getenv('ERN_EXPECT_DB') !== 'mysql') {
            $this->markTestSkipped('Needs the collation of MySQL or MariaDB.');
        }
        User::factory()->create(['email' => 'a@strasse.example.test']);
        $this->place(self::HEADER."\n".$this->line(['email' => 'a@straße.example.test'])."\n".$this->line(['email' => 'new.probe@example.test'])."\n");

        [, $trial] = $this->importRun(['--dry-run' => true]);
        $this->assertStringContainsString('Already on the platform (skipped): rows 2', $trial);
        [, $out] = $this->importRun();
        $this->assertStringContainsString('Imported 1 members. Skipped 1 already on the platform.', $out);
    }

    public function test_an_address_the_mailer_cannot_use_is_not_valid(): void
    {
        $this->place(self::HEADER."\n".$this->line(['email' => 'bad..address@example.test'])."\n");

        [, $out] = $this->importRun(['--dry-run' => true]);

        $this->assertStringContainsString('Row 2: e-mail address not valid', $out);
    }

    public function test_a_database_error_while_reading_shows_the_class_only_in_the_output_and_the_log(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged) {
            $logged[] = $log->message.' '.json_encode($log->context);
        });
        $this->place($this->fixture());
        $failing = true;
        DB::listen(function ($query) use (&$failing) {
            if ($failing && (str_contains($query->sql, 'from "users"') || str_contains($query->sql, 'from `users`'))) {
                throw new QueryException('testing', $query->sql, $query->bindings, new \RuntimeException('failed for '.implode(',', $query->bindings)));
            }
        });

        [$code, $out] = $this->importRun(['--dry-run' => true]);
        $failing = false;

        $this->assertSame(1, $code);
        $this->assertStringContainsString('The database or the file could not be used (QueryException). Nothing was imported.', $out);
        $this->assertStringNotContainsString('example.test', $out.implode("\n", $logged));
        $this->assertTrue($this->fileIsThere());
        $this->assertSame(0, User::count());
    }

    public function test_a_folder_that_is_a_link_is_refused(): void
    {
        $dir = Storage::disk('local')->path('imports');
        $real = sys_get_temp_dir().'/ern-imports-'.bin2hex(random_bytes(4));
        mkdir($real);
        file_put_contents($real.'/members.csv', $this->fixture());
        File::deleteDirectory($dir);
        symlink($real, $dir);

        try {
            [$code, $out] = $this->importRun(['--dry-run' => true]);
        } finally {
            @unlink($dir);
            File::deleteDirectory($real);
        }

        $this->assertSame(1, $code);
        $this->assertStringContainsString('is a link, not a real file', $out);
    }

    public function test_the_import_without_the_new_columns_leaves_the_kind_not_set(): void
    {
        $this->place($this->fixture());

        $this->importRun();

        $this->assertSame(12, User::whereNull('membership_kind')->where('honorary', false)->count());
        $this->assertSame(0, MemberAdminLog::where('action', 'kind_set')->count());
    }

    public function test_the_import_with_kind_and_honorary_sets_them_and_logs_kind_set(): void
    {
        $header = self::HEADER.',kind,honorary';
        $this->place($header."\n".$this->line(['email' => 'a@example.test']).",Ordinary,yes\n"
            .$this->line(['email' => 'b@example.test']).",extraordinary,\n"
            .$this->line(['email' => 'c@example.test']).",,no\n"
            .$this->line(['email' => 'd@example.test']).",,\n");

        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $a = User::where('email', 'a@example.test')->sole();
        $this->assertSame(MembershipKind::Ordinary, $a->membership_kind);
        $this->assertTrue($a->honorary);
        $b = User::where('email', 'b@example.test')->sole();
        $this->assertSame(MembershipKind::Extraordinary, $b->membership_kind);
        $this->assertFalse($b->honorary);
        $this->assertNull(User::where('email', 'c@example.test')->sole()->membership_kind);
        $this->assertNull(User::where('email', 'd@example.test')->sole()->membership_kind);

        $kindLines = MemberAdminLog::where('action', 'kind_set')->orderBy('member_id')->get();
        $this->assertSame([$a->id, $b->id], $kindLines->pluck('member_id')->all());
        $this->assertSame(['ordinary', 'extraordinary'], $kindLines->pluck('detail')->all());
        $this->assertNull($kindLines->first()->actor_id);
        $this->assertSame([$a->id], MemberAdminLog::where('action', 'honorary_set')->pluck('member_id')->all());
        $this->assertSame(1, MemberAdminLog::where('action', 'members_imported')->count());
    }

    public function test_a_wrong_kind_or_honorary_is_reported_by_row_and_nothing_is_imported(): void
    {
        $this->place(self::HEADER.",kind,honorary\n".$this->line(['email' => 'a@example.test']).",member,\n"
            .$this->line(['email' => 'b@example.test']).",ordinary,maybe\n"
            .$this->line(['email' => 'c@example.test']).",ordinary,yes\n");

        [$code, $out] = $this->importRun();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Row 2: kind must be ordinary or extraordinary', $out);
        $this->assertStringContainsString('Row 3: honorary must be yes, no or empty', $out);
        $this->assertStringNotContainsString('Row 4', $out);
        $this->assertStringNotContainsString('maybe', $out);
        $this->assertSame(0, User::count());
        $this->assertTrue($this->fileIsThere());
    }

    public function test_a_skipped_existing_member_keeps_their_kind(): void
    {
        $existing = User::factory()->extraordinary()->create(['email' => 'nora.probe@example.test']);
        $this->place(self::HEADER.",kind,honorary\n".$this->line().",ordinary,yes\n".$this->line(['email' => 'new.probe@example.test']).",,\n");

        [$code, $out] = $this->importRun();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Skipped 1 already on the platform.', $out);
        $existing->refresh();
        $this->assertSame(MembershipKind::Extraordinary, $existing->membership_kind);
        $this->assertFalse($existing->honorary);
        $this->assertSame(0, MemberAdminLog::where('action', 'kind_set')->count());
    }

    /** R1-86: cut off inside a quoted cell, the rest of the file reads as one shorter file without a single problem. */
    public function test_a_file_that_was_cut_off_inside_quotation_marks_is_refused(): void
    {
        $this->place(self::HEADER."\n".$this->line()."\n".'"Ada,Example,ada@example.test');

        [$code, $out] = $this->importRun();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('odd number of quotation marks', $out);
        $this->assertSame(0, User::count());
    }

    public function test_emptied_columns_are_named(): void
    {
        $this->place(self::HEADER.",\n".$this->line().",\n");

        [$code, $out] = $this->importRun();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Column 12 has no name in the first row.', $out);
    }

    /** R1-92: the import runs once, so it takes only the file that the trial run has shown. */
    public function test_a_different_file_does_not_consume_the_one_member_import(): void
    {
        $one = $this->line(['email' => 'first@example.org']);
        $two = $this->line(['email' => 'second@example.org']);
        $both = self::HEADER."\n".$one."\n".$two."\n";
        $this->place($both);
        $this->assertSame(0, $this->importRun(['--dry-run' => true])[0]);
        $this->place(self::HEADER."\n".$one."\n");

        [$code, $out] = $this->importRun(['--dry-run' => false]);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('There is no green trial run for exactly this file.', $out);
        $this->assertStringNotContainsString('first@example.org', $out);
        $this->assertNull(SystemValue::time(SystemValue::MEMBERS_IMPORTED_AT));
        $this->assertSame(0, User::count());
        $this->assertTrue($this->fileIsThere());

        // The file of the trial run goes in, also in another process, which knows nothing but the database.
        $this->place($both);
        $this->refreshApplicationMemory();
        [$code, $out] = $this->importRun(['--dry-run' => false]);
        $this->assertSame(0, $code, $out);
        $this->assertSame(2, User::count());
        $this->assertNull(SystemValue::query()->find('trial_run.'.MemberImportFile::PATH));
    }

    public function test_an_import_without_a_trial_run_or_after_a_red_one_is_refused(): void
    {
        $good = self::HEADER."\n".$this->line()."\n";
        $this->place($good);
        $this->assertStringContainsString('There is no green trial run', $this->importRun(['--dry-run' => false])[1]);

        // Green, then a red one for a broken file: the first note is gone.
        $this->assertSame(0, $this->importRun(['--dry-run' => true])[0]);
        $this->place(self::HEADER."\n".$this->line(['email' => ''])."\n");
        $this->assertSame(1, $this->importRun(['--dry-run' => true])[0]);
        $this->place($good);
        $this->assertStringContainsString('There is no green trial run', $this->importRun(['--dry-run' => false])[1]);
        $this->assertSame(0, User::count());
    }

    private function refreshApplicationMemory(): void
    {
        $this->app->forgetInstance('ern.csv-read.'.MemberImportFile::PATH);
    }

    /** R1-93, from an independent report: Nora takes a new address between the two runs. */
    public function test_a_skipped_member_cannot_become_a_new_account_after_trial(): void
    {
        $existing = User::factory()->create(['email' => 'nora.probe@example.test']);
        $this->place(self::HEADER."\n".$this->line()."\n".
            $this->line(['first_name' => 'Alex', 'email' => 'alex@example.org'])."\n");
        [$trial, $out] = $this->importRun(['--dry-run' => true]);
        $this->assertSame(0, $trial, $out);
        $this->assertStringContainsString('Ready to import: 1', $out);
        $existing->forceFill(['email' => 'nora.new@example.org'])->save();
        [$code, $out] = $this->importRun(['--dry-run' => false]);
        $this->assertSame(1, $code, $out);
        $this->assertSame(1, User::count());
        $this->assertNull(SystemValue::time(SystemValue::MEMBERS_IMPORTED_AT));
        $this->assertTrue($this->fileIsThere());
    }

    /** R1-93, from the same report: the application is approved between the two looks of the import. */
    public function test_a_late_approval_cannot_use_up_a_zero_member_import(): void
    {
        $this->place(self::HEADER."\n".$this->line()."\n");
        $this->assertSame(0, $this->importRun(['--dry-run' => true])[0]);
        $inserted = false;
        DB::listen(function ($query) use (&$inserted) {
            $sql = strtolower($query->sql);
            if (! $inserted && str_contains($sql, 'exists') && str_contains($sql, 'users')
                && in_array('nora.probe@example.test', $query->bindings, true)) {
                $inserted = true;
                User::factory()->create(['email' => 'nora.probe@example.test']);
            }
        });
        [$code, $out] = $this->importRun(['--dry-run' => false]);
        $this->assertTrue($inserted, 'The fixture never reached the gap between reads.');
        $this->assertSame(1, $code, $out);
        $this->assertNull(SystemValue::time(SystemValue::MEMBERS_IMPORTED_AT));
        $this->assertSame(0, User::whereNotNull('imported_at')->count());
        $this->assertTrue($this->fileIsThere());
    }

    /** R1-93: the same for one of two rows. The import runs once, so it never leaves out a row that the trial run has shown as new. */
    public function test_a_row_that_is_on_the_platform_by_now_stops_the_import(): void
    {
        $this->place(self::HEADER."\n".$this->line()."\n".$this->line(['first_name' => 'Alex', 'email' => 'alex@example.org'])."\n");
        $this->assertSame(0, $this->importRun(['--dry-run' => true])[0]);
        User::factory()->create(['email' => 'alex@example.org']);

        [$code, $out] = $this->importRun(['--dry-run' => false]);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('Since the trial run, something changed on the platform for the rows of this file. This run changed nothing', $out);
        $this->assertSame(1, User::count());

        $this->assertSame(0, $this->importRun(['--dry-run' => true])[0]);
        $this->assertSame(0, $this->importRun(['--dry-run' => false])[0]);
        $this->assertSame(2, User::count());
    }

    /** R1-93: the same when an admin ends the membership in between. The person has left and must not come back. */
    public function test_a_membership_ended_after_the_trial_run_is_not_imported_again(): void
    {
        $left = User::factory()->create(['email' => 'left@example.org']);
        $this->place(self::HEADER."\n".$this->line()."\n".$this->line(['first_name' => 'Lee', 'email' => 'left@example.org'])."\n");
        $this->assertStringContainsString('Already on the platform (skipped): rows 3', $this->importRun(['--dry-run' => true])[1]);
        $left->forceFill(['email' => 'ended-'.$left->id.'@members.invalid', 'membership_ended_at' => now()])->save();

        [$code, $out] = $this->importRun(['--dry-run' => false]);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('compare its numbers and the skipped rows with the first one.', $out);
        $this->assertSame(1, User::count());
        $this->assertNull(SystemValue::query()->where('key', SystemValue::MEMBERS_IMPORTED_AT)->value('value'));
        $this->assertTrue($this->fileIsThere());
    }

    /** R1-93: two rows change places, one new and one skipped. The numbers stay the same, the people do not. */
    public function test_two_rows_that_change_places_stop_the_import(): void
    {
        $there = User::factory()->create(['email' => 'left@example.org']);
        $this->place(self::HEADER."\n".$this->line(['email' => 'new@example.org'])."\n".$this->line(['first_name' => 'Lee', 'email' => 'left@example.org'])."\n");
        $this->assertSame(0, $this->importRun(['--dry-run' => true])[0]);
        $there->forceFill(['email' => 'moved@example.org'])->save();
        User::factory()->create(['email' => 'new@example.org']);

        [$code, $out] = $this->importRun(['--dry-run' => false]);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('Since the trial run, something changed on the platform', $out);
        $this->assertSame(2, User::count());
        $this->assertNull(SystemValue::query()->where('key', SystemValue::MEMBERS_IMPORTED_AT)->value('value'));
        $this->assertTrue($this->fileIsThere());
    }
}
