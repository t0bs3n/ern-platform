<?php

namespace Tests\Feature\Console;

use App\Members\MembershipKind;
use App\Members\MembershipKindsFile;
use App\Members\StrictCsv;
use App\Models\MemberAdminLog;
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
 * R8-02: ern:import-membership-kinds. Built and tested with the invented file tests/fixtures/membership-kinds.csv only.
 * The output holds counts, row numbers and fixed words: the tests check it against every name and address.
 */
class ImportMembershipKindsTest extends TestCase
{
    use HadATrialRun, RefreshDatabase;

    private const PEOPLE = [
        'ada.testfeld@example.org' => ['Ada', 'Testfeld'],
        'bruno.beispiel@example.org' => ['Bruno', 'Beispiel'],
        'chloe.mueller@example.org' => ['Chloe', 'Mueller'],
        'dora.probe@example.org' => ['Dora', 'Probe'],
    ];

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
        return File::get(base_path('tests/fixtures/membership-kinds.csv'));
    }

    private function place(string $content): void
    {
        Storage::disk('local')->put(MembershipKindsFile::PATH, $content);
    }

    private function fileIsThere(): bool
    {
        return Storage::disk('local')->exists(MembershipKindsFile::PATH);
    }

    /** The four invented members of the fixture, all approved, none with a kind. @return array<string, User> */
    private function people(): array
    {
        $out = [];
        foreach (self::PEOPLE as $email => [$first, $last]) {
            $out[$first] = User::factory()->create(['email' => $email, 'first_name' => $first, 'last_name' => $last]);
        }

        return $out;
    }

    /** @return array{int, string} */
    private function kinds(array $options = []): array
    {
        if ($options === []) {
            $this->hadATrialRun(MembershipKindsFile::PATH);
        }
        $code = Artisan::call('ern:import-membership-kinds', $options);

        return [$code, Artisan::output()];
    }

    private function snapshot(): array
    {
        return User::orderBy('id')->get()->map(fn (User $u) => [$u->id, $u->membership_kind?->value, $u->honorary])->all();
    }

    public function test_it_refuses_outside_the_live_site_also_as_a_trial_run(): void
    {
        $this->people();
        $this->place($this->fixture());
        $before = $this->snapshot();
        foreach (['local', 'testing', 'staging'] as $env) {
            $this->env($env);
            foreach ([[], ['--dry-run' => true]] as $options) {
                [$code, $out] = $this->kinds($options);
                $this->assertSame(1, $code, $env);
                $this->assertStringContainsString('This command runs on the live site only. Real member data never goes to staging.', $out);
                // The guard runs before the file is read.
                $this->assertStringNotContainsString('Rows read', $out);
                $this->assertStringNotContainsString('Problems', $out);
            }
        }
        $this->assertSame($before, $this->snapshot());
        $this->assertTrue($this->fileIsThere());
        $this->assertSame(0, MemberAdminLog::count());
    }

    public function test_env_production_on_the_command_line_does_not_get_past_the_settings_file(): void
    {
        $this->people();
        $this->place($this->fixture());
        $this->env('staging');
        // What --env=production does on the command line: only the application's environment name changes.
        $this->app['env'] = 'production';
        $this->assertSame('staging', config('app.env'));

        $this->artisan('ern:import-membership-kinds', ['--env' => 'production'])
            ->expectsOutputToContain('This command runs on the live site only.')
            ->assertExitCode(1);
        $this->assertSame(0, User::whereNotNull('membership_kind')->count());
    }

    public function test_the_invented_file_sets_kinds_and_honorary_marks(): void
    {
        $p = $this->people();
        $this->place($this->fixture());

        [$code, $out] = $this->kinds();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Changed: 4. Unchanged: 0.', $out);
        $this->assertStringContainsString('Set the kinds of membership: 4 changed, 0 unchanged. The file was deleted from the server.', $out);
        $this->assertSame(MembershipKind::Ordinary, $p['Ada']->fresh()->membership_kind);
        $this->assertFalse($p['Ada']->fresh()->honorary);
        $this->assertSame(MembershipKind::Extraordinary, $p['Bruno']->fresh()->membership_kind);
        $this->assertFalse($p['Bruno']->fresh()->honorary);
        $this->assertSame(MembershipKind::Ordinary, $p['Chloe']->fresh()->membership_kind);
        $this->assertTrue($p['Chloe']->fresh()->honorary);
        $this->assertSame(MembershipKind::Extraordinary, $p['Dora']->fresh()->membership_kind);
        $this->assertTrue($p['Dora']->fresh()->honorary);
    }

    public function test_members_not_in_the_file_stay_as_they_are(): void
    {
        $this->people();
        $other = User::factory()->extraordinary()->honorary()->create(['email' => 'not.in.file@example.org']);
        $none = User::factory()->create(['email' => 'none@example.org']);
        $this->place($this->fixture());

        $this->kinds();

        $this->assertSame(MembershipKind::Extraordinary, $other->fresh()->membership_kind);
        $this->assertTrue($other->fresh()->honorary);
        $this->assertNull($none->fresh()->membership_kind);
        $this->assertFalse($none->fresh()->honorary);
    }

    public function test_a_trial_run_changes_nothing_writes_no_log_line_and_keeps_the_file(): void
    {
        $this->people();
        $this->place($this->fixture());
        $before = $this->snapshot();

        [$code, $out] = $this->kinds(['--dry-run' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Trial run: nothing was written.', $out);
        $this->assertStringContainsString('Rows read: 4', $out);
        $this->assertStringContainsString('Ready: 4 (2 ordinary, 2 extraordinary)', $out);
        $this->assertStringContainsString('Would change: 4', $out);
        $this->assertStringContainsString('Problems: 0', $out);
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(0, MemberAdminLog::count());
        $this->assertTrue($this->fileIsThere());
    }

    public function test_one_bad_row_stops_all_rows_and_keeps_the_file(): void
    {
        $this->people();
        $this->place("email,kind,honorary\nada.testfeld@example.org,ordinary,\nbruno.beispiel@example.org,board,\n");
        $before = $this->snapshot();

        [$code, $out] = $this->kinds();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Row 3: kind must be ordinary or extraordinary', $out);
        $this->assertStringContainsString('Fix the rows above in the spreadsheet, place the file again and start with a trial run. Nothing was changed.', $out);
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(0, MemberAdminLog::count());
        $this->assertTrue($this->fileIsThere());

        [$trial] = $this->kinds(['--dry-run' => true]);
        $this->assertSame(1, $trial);
    }

    public function test_an_unknown_address_is_reported_by_row_only(): void
    {
        $this->people();
        $this->place("email,kind\nada.testfeld@example.org,ordinary\nghost.person@example.org,ordinary\n");

        [$code, $out] = $this->kinds();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Row 3: no member with this e-mail address', $out);
        $this->assertStringNotContainsString('ghost', $out);
        $this->assertNull(User::where('email', 'ada.testfeld@example.org')->sole()->membership_kind);
    }

    public function test_an_ended_membership_and_an_unapproved_applicant_count_as_unknown(): void
    {
        User::factory()->create(['email' => 'ended@example.org', 'membership_ended_at' => now()]);
        User::factory()->unapproved()->create(['email' => 'applicant@example.org']);
        $this->place("email,kind\nended@example.org,ordinary\napplicant@example.org,ordinary\n");

        [$code, $out] = $this->kinds(['--dry-run' => true]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Row 2: no member with this e-mail address', $out);
        $this->assertStringContainsString('Row 3: no member with this e-mail address', $out);
        $this->assertSame(0, User::whereNotNull('membership_kind')->count());
    }

    public function test_kind_and_honorary_values_are_checked_with_their_reasons(): void
    {
        $this->people();
        $this->place("email,kind,honorary\n"
            ."ada.testfeld@example.org,,\n"
            ."bruno.beispiel@example.org,member,\n"
            ."chloe.mueller@example.org,ordinary,maybe\n"
            .",ordinary,\n"
            ."not-an-address,ordinary,\n"
            ."dora.probe@example.org,ORDINARY,YES\n"
            ."x@example.org,ordinary\x01,\n");

        [, $out] = $this->kinds(['--dry-run' => true]);

        $this->assertStringContainsString('Row 2: kind must be ordinary or extraordinary', $out);
        $this->assertStringContainsString('Row 3: kind must be ordinary or extraordinary', $out);
        $this->assertStringContainsString('Row 4: honorary must be yes, no or empty', $out);
        $this->assertStringContainsString('Row 5: e-mail address missing', $out);
        $this->assertStringContainsString('Row 6: e-mail address not valid', $out);
        $this->assertStringNotContainsString('Row 7', $out);
        $this->assertStringContainsString('Row 8: control character in a field', $out);
        $this->assertStringContainsString('Problems: 6', $out);
        $this->assertStringNotContainsString('maybe', $out);
    }

    public function test_an_empty_honorary_cell_removes_the_mark_and_a_missing_column_keeps_it(): void
    {
        $honorary = User::factory()->honorary()->ordinary()->create(['email' => 'h@example.org']);
        $this->place("email,kind,honorary\nh@example.org,ordinary,\n");
        [$code, $out] = $this->kinds();
        $this->assertSame(0, $code, $out);
        $this->assertFalse($honorary->fresh()->honorary);
        $this->assertSame(1, MemberAdminLog::where('action', 'honorary_removed')->count());
        $this->assertSame(0, MemberAdminLog::where('action', 'kind_set')->count());

        $honorary->fresh()->forceFill(['honorary' => true])->save();
        $this->place("email,kind\nh@example.org,extraordinary\n");
        [$code, $out] = $this->kinds();
        $this->assertSame(0, $code, $out);
        $this->assertTrue($honorary->fresh()->honorary);
        $this->assertSame(MembershipKind::Extraordinary, $honorary->fresh()->membership_kind);
    }

    public function test_the_same_address_twice_is_reported_for_both_rows(): void
    {
        $this->people();
        $this->place("email,kind\nada.testfeld@example.org,ordinary\nbruno.beispiel@example.org,ordinary\n ADA.testfeld@example.org ,extraordinary\n");

        [$code, $out] = $this->kinds();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Row 2: same e-mail address as row 4', $out);
        $this->assertStringContainsString('Row 4: same e-mail address as row 2', $out);
        $this->assertStringNotContainsString('Row 3', $out);
        $this->assertSame(0, User::whereNotNull('membership_kind')->count());
    }

    public function test_two_addresses_the_database_treats_as_one_are_refused(): void
    {
        if (getenv('ERN_EXPECT_DB') !== 'mysql') {
            $this->markTestSkipped('Needs the utf8mb4_unicode_ci collation of MySQL or MariaDB.');
        }
        User::factory()->create(['email' => 'a@strasse.example.org']);
        $this->place("email,kind\na@strasse.example.org,ordinary\na@straße.example.org,extraordinary\n");

        [$code, $out] = $this->kinds();

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('Row 2: same member as row 3', $out);
        $this->assertStringContainsString('Row 3: same member as row 2', $out);
        $this->assertNull(User::first()->membership_kind);
    }

    public function test_the_output_and_the_log_hold_no_name_and_no_address(): void
    {
        $this->people();
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged) {
            $logged[] = $log->message.' '.json_encode($log->context);
        });

        $outputs = [];
        $this->place($this->fixture());
        $outputs[] = $this->kinds(['--dry-run' => true])[1];
        $this->place(str_replace('ada.testfeld@example.org', 'broken', $this->fixture()));
        $outputs[] = $this->kinds()[1];
        $this->place($this->fixture());
        $outputs[] = $this->kinds()[1];

        $text = implode("\n", $outputs).implode("\n", $logged);
        $this->assertNotSame('', trim($outputs[2]));
        $words = ['example.org', 'broken', 'email'];
        foreach (self::PEOPLE as $email => [$first, $last]) {
            array_push($words, $email, $first, $last);
        }
        foreach ($words as $word) {
            $this->assertStringNotContainsString($word, $text);
        }
    }

    public function test_the_file_is_deleted_after_success(): void
    {
        $this->people();
        $this->place($this->fixture());

        $this->kinds();

        $this->assertFalse($this->fileIsThere());
    }

    public function test_log_lines_one_kind_set_per_changed_member_with_empty_actor_and_one_kinds_imported_with_the_row_count(): void
    {
        $p = $this->people();
        $this->place($this->fixture());

        $this->kinds();

        $kinds = MemberAdminLog::where('action', 'kind_set')->orderBy('member_id')->get();
        $this->assertCount(4, $kinds);
        $this->assertSame(['ordinary', 'extraordinary', 'ordinary', 'extraordinary'], $kinds->pluck('detail')->all());
        $this->assertSame(array_values(array_map(fn ($u) => $u->id, $p)), $kinds->pluck('member_id')->all());
        $this->assertSame([null], $kinds->pluck('actor_id')->unique()->values()->all());
        $this->assertEqualsCanonicalizing([$p['Chloe']->id, $p['Dora']->id], MemberAdminLog::where('action', 'honorary_set')->pluck('member_id')->all());
        $this->assertSame([null, null], MemberAdminLog::where('action', 'honorary_set')->pluck('actor_id')->all());
        $total = MemberAdminLog::where('action', 'kinds_imported')->sole();
        $this->assertNull($total->actor_id);
        $this->assertNull($total->member_id);
        $this->assertSame('rows:4', $total->detail);
    }

    public function test_an_unchanged_member_gets_no_log_line(): void
    {
        $same = User::factory()->ordinary()->create(['email' => 'same@example.org']);
        $this->place("email,kind,honorary\nsame@example.org,ordinary,no\n");

        [$code, $out] = $this->kinds(['--dry-run' => true]);
        $this->assertStringContainsString('Would change: 0', $out);
        [$code, $out] = $this->kinds();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Changed: 0. Unchanged: 1.', $out);
        $this->assertSame(0, MemberAdminLog::where('action', 'kind_set')->count());
        $this->assertSame(1, MemberAdminLog::where('action', 'kinds_imported')->count());
        $this->assertSame(MembershipKind::Ordinary, $same->fresh()->membership_kind);
    }

    public function test_a_database_error_rolls_back_everything_and_shows_only_the_row_and_class(): void
    {
        $this->people();
        $this->place($this->fixture());
        User::updating(function (User $user) {
            if ($user->email === 'chloe.mueller@example.org') {
                throw new \RuntimeException('Database says no to '.$user->email.' '.$user->first_name);
            }
        });

        try {
            [$code, $out] = $this->kinds();
        } finally {
            User::flushEventListeners();
        }

        $this->assertSame(1, $code);
        $this->assertStringContainsString('The database refused row 4 (RuntimeException). Nothing was changed.', $out);
        $this->assertStringNotContainsString('chloe', $out);
        $this->assertSame(0, User::whereNotNull('membership_kind')->count());
        $this->assertSame(0, MemberAdminLog::count());
        $this->assertTrue($this->fileIsThere());
    }

    public function test_an_error_after_the_last_row_is_not_reported_as_a_row(): void
    {
        $this->people();
        $this->place($this->fixture());
        MemberAdminLog::creating(function (MemberAdminLog $log) {
            if ($log->action === MemberAdminLog::KINDS_IMPORTED) {
                throw new \RuntimeException('Closing line refused');
            }
        });

        try {
            [$code, $out] = $this->kinds();
        } finally {
            MemberAdminLog::flushEventListeners();
        }

        $this->assertSame(1, $code);
        $this->assertStringContainsString('The database refused the change (RuntimeException). Nothing was changed.', $out);
        $this->assertStringNotContainsString('refused row', $out);
        $this->assertSame(0, User::whereNotNull('membership_kind')->count());
        $this->assertSame(0, MemberAdminLog::count());
        $this->assertTrue($this->fileIsThere());
    }

    public function test_a_real_run_with_no_rows_stops_and_keeps_the_file(): void
    {
        $this->people();
        $this->place("email,kind,honorary\n");

        [$code, $out] = $this->kinds();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('The file has no rows. Nothing was changed.', $out);
        $this->assertStringNotContainsString('The file was deleted', $out);
        $this->assertSame(0, MemberAdminLog::count());
        $this->assertTrue($this->fileIsThere());

        [$trial, $out] = $this->kinds(['--dry-run' => true]);
        $this->assertSame(0, $trial, $out);
        $this->assertTrue($this->fileIsThere());
    }

    public function test_a_file_that_cannot_be_deleted_is_reported_after_the_kinds_were_saved(): void
    {
        $p = $this->people();
        $this->place($this->fixture());
        $disk = \Mockery::mock(Storage::disk('local'))->makePartial();
        $disk->shouldReceive('delete')->andReturn(false);
        Storage::set('local', $disk);

        [$code, $out] = $this->kinds();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('The file could not be deleted: delete it now with the file manager.', $out);
        $this->assertStringContainsString('Changed: 4. Unchanged: 0.', $out);
        $this->assertSame(MembershipKind::Ordinary, $p['Ada']->fresh()->membership_kind);
        $this->assertSame(4, User::whereNotNull('membership_kind')->count());
        $this->assertSame(1, MemberAdminLog::where('action', 'kinds_imported')->count());
        $this->assertTrue($this->fileIsThere());
    }

    public function test_a_database_error_while_reading_shows_the_class_only(): void
    {
        $this->people();
        $this->place($this->fixture());
        $failing = true;
        DB::listen(function ($query) use (&$failing) {
            if ($failing && (str_contains($query->sql, 'from "users"') || str_contains($query->sql, 'from `users`'))) {
                throw new QueryException('testing', $query->sql, $query->bindings, new \RuntimeException('failed for '.implode(',', $query->bindings)));
            }
        });

        [$code, $out] = $this->kinds(['--dry-run' => true]);
        $failing = false;

        $this->assertSame(1, $code);
        $this->assertStringContainsString('The database or the file could not be used (QueryException). Nothing was changed.', $out);
        $this->assertStringNotContainsString('example.org', $out);
        $this->assertTrue($this->fileIsThere());
    }

    public function test_a_member_ended_between_check_and_write_rolls_back(): void
    {
        $p = $this->people();
        $this->place($this->fixture());
        // Right after the import has looked up her address. Once it has locked the members, nobody can end a membership any more.
        $ended = false;
        DB::listen(function ($query) use (&$ended, $p): void {
            if (! $ended && str_contains($query->sql, 'users') && in_array($p['Chloe']->email, $query->bindings, true)) {
                $ended = true;
                DB::table('users')->where('id', $p['Chloe']->id)->update(['membership_ended_at' => now()]);
            }
        });
        [$code, $out] = $this->kinds();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Row 4: no member with this e-mail address. Nothing was changed.', $out);
        $this->assertNull($p['Ada']->fresh()->membership_kind);
        $this->assertSame(0, MemberAdminLog::count());
        $this->assertTrue($this->fileIsThere());
    }

    public function test_missing_file_link_folder_link_too_large_not_utf8_and_more_than_5000_rows_are_refused(): void
    {
        $this->people();
        [$code, $out] = $this->kinds();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('There is no file at shared/storage/app/private/imports/membership-kinds.csv. Place it there with the file manager.', $out);

        $this->place("email,kind\n".str_repeat('x', 2 * 1024 * 1024 + 1));
        [, $out] = $this->kinds();
        $this->assertStringContainsString('The file is larger than 2 MB. Nothing was changed.', $out);

        $this->place(mb_convert_encoding("email,kind\nuniversit\u{e4}t@example.org,ordinary\n", 'ISO-8859-1', 'UTF-8'));
        [, $out] = $this->kinds();
        $this->assertStringContainsString('The file is not saved as UTF-8. In the spreadsheet choose "CSV UTF-8" when saving. Nothing was changed.', $out);

        $this->place("email,kind\n".str_repeat("ada.testfeld@example.org,ordinary\n", StrictCsv::MAX_ROWS + 1));
        [, $out] = $this->kinds(['--dry-run' => true]);
        $this->assertStringContainsString('The file has more than 5000 rows. Nothing was changed.', $out);

        $target = tempnam(sys_get_temp_dir(), 'ern-kinds-');
        file_put_contents($target, $this->fixture());
        $path = Storage::disk('local')->path(MembershipKindsFile::PATH);
        @unlink($path);
        symlink($target, $path);
        [$code, $out] = $this->kinds();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('The file or its folder is a link, not a real file. Nothing was changed.', $out);
        @unlink($path);
        @unlink($target);

        $dir = Storage::disk('local')->path('imports');
        $real = sys_get_temp_dir().'/ern-kinds-dir-'.bin2hex(random_bytes(4));
        mkdir($real);
        file_put_contents($real.'/membership-kinds.csv', $this->fixture());
        File::deleteDirectory($dir);
        symlink($real, $dir);
        try {
            [$code, $out] = $this->kinds(['--dry-run' => true]);
        } finally {
            @unlink($dir);
            File::deleteDirectory($real);
        }
        $this->assertSame(1, $code);
        $this->assertStringContainsString('is a link, not a real file', $out);
        $this->assertSame(0, User::whereNotNull('membership_kind')->count());
    }

    public function test_an_unknown_column_is_refused_by_number_without_its_text(): void
    {
        $this->people();
        $this->place("email,kind,secret_notes_column\nada.testfeld@example.org,ordinary,x\n");

        [$code, $out] = $this->kinds();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Column 3 is not one of the columns this file may have. Remove it from the file. Nothing was changed.', $out);
        $this->assertStringNotContainsString('secret_notes', $out);
        $this->assertSame(0, User::whereNotNull('membership_kind')->count());
    }

    public function test_a_file_without_the_column_row_is_refused_without_repeating_it(): void
    {
        $this->people();
        $this->place("ada.testfeld@example.org,ordinary\nbruno.beispiel@example.org,ordinary\n");

        [$code, $out] = $this->kinds();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('The first row must name the columns email and kind (docs/DEPLOY.md). Nothing was changed.', $out);
        $this->assertStringNotContainsString('ada.testfeld', $out);
        $this->assertStringNotContainsString('Ada', $out);

        foreach (["email,email,kind\na,b,c\n", "email\nada.testfeld@example.org\n"] as $content) {
            $this->place($content);
            [, $out] = $this->kinds();
            $this->assertStringContainsString('The first row must name the columns', $out);
        }
    }

    public function test_semicolon_bom_and_crlf_read_alike(): void
    {
        $p = $this->people();
        $this->place("\xEF\xBB\xBFE-mail;Kind;Honorary\r\nada.testfeld@example.org;Ordinary;yes\r\nbruno.beispiel@example.org;extraordinary;\r\n");

        [$code, $out] = $this->kinds();

        $this->assertSame(0, $code, $out);
        $this->assertSame(MembershipKind::Ordinary, $p['Ada']->fresh()->membership_kind);
        $this->assertTrue($p['Ada']->fresh()->honorary);
        $this->assertSame(MembershipKind::Extraordinary, $p['Bruno']->fresh()->membership_kind);
    }

    public function test_a_second_run_with_a_new_file_works(): void
    {
        $p = $this->people();
        $this->place($this->fixture());
        $this->kinds();
        $this->place("email,kind\nada.testfeld@example.org,extraordinary\n");

        [$code, $out] = $this->kinds();

        $this->assertSame(0, $code, $out);
        $this->assertSame(MembershipKind::Extraordinary, $p['Ada']->fresh()->membership_kind);
        $this->assertSame(2, MemberAdminLog::where('action', 'kinds_imported')->count());
    }

    public function test_a_short_row_does_not_clear_honorary_membership(): void
    {
        $member = User::factory()->honorary()->ordinary()->create(['email' => 'h@example.org']);
        $this->place("email,kind,honorary\nh@example.org,ordinary\n");
        [$trial] = $this->kinds(['--dry-run' => true]);
        [$write] = $this->kinds();
        $this->assertTrue($member->fresh()->honorary);
        $this->assertNotSame(0, $trial);
        $this->assertNotSame(0, $write);
        $this->assertTrue($this->fileIsThere());
        $this->assertSame(0, MemberAdminLog::where('action', 'honorary_removed')->count());
    }

    /** R1-92 */
    public function test_an_import_needs_the_trial_run_of_the_same_file(): void
    {
        $p = $this->people();
        $this->place($this->fixture());
        $this->assertSame(0, $this->kinds(['--dry-run' => true])[0]);
        $this->place("email,kind,honorary\n{$p['Ada']->email},extraordinary,\n");
        $before = $this->snapshot();
        [$code, $out] = $this->kinds(['--dry-run' => false]);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('There is no green trial run for exactly this file. This run changed nothing, and the file stays on the server.', $out);
        $this->assertSame($before, $this->snapshot());
        $this->assertTrue($this->fileIsThere());

        $this->place($this->fixture());
        $this->assertSame(0, $this->kinds(['--dry-run' => false])[0]);
        $this->assertNotSame($before, $this->snapshot());
    }

    /** R1-93, from an independent report: the board's row names a person, not whoever has the address later. */
    public function test_a_change_of_address_owner_invalidates_the_board_trial(): void
    {
        $people = $this->people();
        $a = $people['Ada'];
        $b = $people['Bruno'];
        $a->forceFill(['membership_kind' => MembershipKind::Ordinary])->save();
        $b->forceFill(['membership_kind' => MembershipKind::Extraordinary])->save();
        $address = $a->email;
        $this->place("email,kind\n".$address.",ordinary\n");
        [$trial, $out] = $this->kinds(['--dry-run' => true]);
        $this->assertSame(0, $trial, $out);
        $this->assertStringContainsString('Would change: 0', $out);

        // Database state after both confirmed address changes.
        $a->forceFill(['email' => 'ada.new@example.org'])->save();
        $b->forceFill(['email' => $address])->save();
        $before = $this->snapshot();
        [$code, $out] = $this->kinds(['--dry-run' => false]);
        $this->assertSame(1, $code, $out);
        $this->assertSame($before, $this->snapshot());
        $this->assertTrue($this->fileIsThere());
    }

    /** R1-93: the trial run said "Would change: 0". What an admin decided since then is not undone unseen. */
    public function test_a_kind_that_was_changed_by_hand_after_the_trial_run_needs_a_new_one(): void
    {
        $ada = $this->people()['Ada'];
        $ada->forceFill(['membership_kind' => MembershipKind::Ordinary])->save();
        $this->place("email,kind\n".$ada->email.",ordinary\n");
        $this->assertSame(0, $this->kinds(['--dry-run' => true])[0]);
        $ada->forceFill(['membership_kind' => MembershipKind::Extraordinary])->save();

        [$code, $out] = $this->kinds(['--dry-run' => false]);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('Since the trial run, something changed for members in this file: an address belongs to somebody else now, or a kind or honorary mark was set by hand. This run changed nothing', $out);
        $this->assertSame(MembershipKind::Extraordinary, $ada->fresh()->membership_kind);

        $this->assertStringContainsString('Would change: 1', $this->kinds(['--dry-run' => true])[1]);
        $this->assertSame(0, $this->kinds(['--dry-run' => false])[0]);
        $this->assertSame(MembershipKind::Ordinary, $ada->fresh()->membership_kind);
    }

    /** What the file does not decide can change: a new address for somebody else, a new last name, a new member. */
    public function test_changes_that_do_not_touch_the_file_need_no_new_trial_run(): void
    {
        $p = $this->people();
        $this->place("email,kind\n".$p['Ada']->email.",ordinary\n");
        $this->assertSame(0, $this->kinds(['--dry-run' => true])[0]);
        $p['Bruno']->forceFill(['email' => 'bruno.new@example.org'])->save();
        $p['Ada']->forceFill(['city' => 'Sampletown'])->save();
        User::factory()->create();
        $this->assertSame(0, $this->kinds(['--dry-run' => false])[0]);
        $this->assertSame(MembershipKind::Ordinary, $p['Ada']->fresh()->membership_kind);
    }

    /** The address changes hands after the import has read the file, right before it locks the members. */
    public function test_an_address_that_moves_while_the_import_runs_refuses_the_file(): void
    {
        $p = $this->people();
        [$a, $b] = [$p['Ada'], $p['Bruno']];
        $address = $a->email;
        $this->place("email,kind\n".$address.",ordinary\n");
        $this->hadATrialRun(MembershipKindsFile::PATH);
        $before = $this->snapshot();
        $moved = false;
        DB::listen(function ($query) use (&$moved, $a, $b, $address): void {
            if (! $moved && preg_match('/^select .?id.? from .?users/', $query->sql) && in_array($address, $query->bindings, true)) {
                $moved = true;
                DB::table('users')->where('id', $a->id)->update(['email' => 'ada.new@example.org']);
                DB::table('users')->where('id', $b->id)->update(['email' => $address]);
            }
        });

        [$code, $out] = $this->kinds(['--dry-run' => false]);
        $this->assertTrue($moved);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('Row 2: no member with this e-mail address. Nothing was changed.', $out);
        $this->assertSame($before, $this->snapshot());
        $this->assertTrue($this->fileIsThere());
    }

    /** R1-93: the usual case at the first import. Nobody has a kind yet, so only the member tells the two runs apart. */
    public function test_an_address_that_moves_between_two_members_without_a_kind_stops_the_import(): void
    {
        $p = $this->people();
        [$a, $b] = [$p['Ada'], $p['Bruno']];
        foreach ([$a, $b] as $member) {
            $member->forceFill(['membership_kind' => null, 'honorary' => false])->save();
        }
        $address = $a->email;
        $this->place("email,kind\n".$address.",ordinary\n");
        $this->assertSame(0, $this->kinds(['--dry-run' => true])[0]);
        $a->forceFill(['email' => 'ada.new@example.org'])->save();
        $b->forceFill(['email' => $address])->save();
        $before = $this->snapshot();

        [$code, $out] = $this->kinds(['--dry-run' => false]);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('first check in the members list that every address in the file still belongs to the person the board decided about', $out);
        $this->assertSame($before, $this->snapshot());
        $this->assertTrue($this->fileIsThere());
    }

    /** An honorary mark set by hand counts only when the file decides about it. */
    public function test_an_honorary_mark_set_after_the_trial_run_counts_only_with_the_column(): void
    {
        $ada = $this->people()['Ada'];
        $ada->forceFill(['membership_kind' => null, 'honorary' => false])->save();
        $this->place("email,kind,honorary\n".$ada->email.",ordinary,no\n");
        $this->assertSame(0, $this->kinds(['--dry-run' => true])[0]);
        $ada->forceFill(['honorary' => true])->save();
        [$code, $out] = $this->kinds(['--dry-run' => false]);
        $this->assertSame(1, $code, $out);
        $this->assertSame([null, true], [$ada->fresh()->membership_kind, $ada->fresh()->honorary]);

        $ada->forceFill(['honorary' => false])->save();
        $this->place("email,kind\n".$ada->email.",ordinary\n");
        $this->assertSame(0, $this->kinds(['--dry-run' => true])[0]);
        $ada->forceFill(['honorary' => true])->save();
        [$code, $out] = $this->kinds(['--dry-run' => false]);
        $this->assertSame(0, $code, $out);
        $this->assertSame([MembershipKind::Ordinary, true], [$ada->fresh()->membership_kind, $ada->fresh()->honorary]);
    }
}
