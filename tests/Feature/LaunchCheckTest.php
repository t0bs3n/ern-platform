<?php

namespace Tests\Feature;

use App\Backup\UnfinishedRestore;
use App\Enums\Role;
use App\Members\AnonymizeMember;
use App\Models\Conference;
use App\Models\Page;
use App\Models\SystemValue;
use App\Models\User;
use Database\Seeders\ContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * R1-05 and R1-26: ern:check-launch, the check the live upload runs before anything on the site changes.
 * It runs here against a temporary "shared" folder, never the real .env or storage.
 */
class LaunchCheckTest extends TestCase
{
    use RefreshDatabase;

    private string $shared;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ContentSeeder::class);

        $this->shared = sys_get_temp_dir().'/ern-launch-'.bin2hex(random_bytes(4));
        File::makeDirectory($this->shared.'/backups', 0755, true);
        File::put($this->shared.'/.env', "APP_KEY=fake\n");
        chmod($this->shared.'/.env', 0600);
        File::put($this->shared.'/.htaccess', "Require all denied\n");
        File::put($this->shared.'/.content-seeded', '');
    }

    protected function tearDown(): void
    {
        if (is_dir($this->shared.'/backups')) {
            chmod($this->shared.'/backups', 0755);
        }
        File::deleteDirectory($this->shared);
        parent::tearDown();
    }

    /** Everything in order for a live upload. */
    private function ready(): void
    {
        $this->app['env'] = 'production';
        config([
            'app.debug' => false,
            'app.key' => 'base64:FAKE-KEY-must-not-appear',
            'app.url' => 'https://esportsresearch.net',
            'session.secure' => true,
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => 'mail.example.test',
            'mail.mailers.smtp.username' => 'example',
            'mail.mailers.smtp.password' => 'FAKE-PASSWORD-must-not-appear',
            'mail.from.address' => 'platform@esportsresearch.net',
            'ern.concern.address' => 'ombudsperson@example.test',
            'ern.schedule_token' => str_repeat('t', 64),
            'logging.default' => 'single',
            'logging.channels.single.level' => 'warning',
            'ern.seed_password' => null,
            'filesystems.disks.backups.root' => $this->shared.'/backups',
        ]);
        Page::where('slug', 'privacy')->update(['body' => "## Controller\n\nEsports Research Network e.V. and its real policy."]);
    }

    /** @return array{0: int, 1: string} exit code and the whole output */
    private function check(): array
    {
        $code = Artisan::call('ern:check-launch', ['--shared' => $this->shared]);

        return [$code, Artisan::output()];
    }

    private function assertRefusedWith(string $sentence): string
    {
        [$code, $out] = $this->check();

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('Not ready to go live. Fix each point below, then start the upload again.', $out);
        $this->assertStringContainsString('- '.$sentence, $out);

        return $out;
    }

    public function test_a_ready_live_setup_passes(): void
    {
        $this->ready();

        [$code, $out] = $this->check();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Ready to go live: the privacy policy and the live settings are in place.', $out);
        $this->assertStringNotContainsString('Notes for the first upload', $out);
    }

    public function test_the_live_check_refuses_with_the_placeholder(): void
    {
        $this->ready();
        Page::where('slug', 'privacy')->update(['body' => Page::PRIVACY_PLACEHOLDER.'. Soon.']);

        $this->assertRefusedWith('The privacy policy is still the placeholder.');
    }

    public function test_the_live_check_refuses_without_a_privacy_page(): void
    {
        $this->ready();
        Page::where('slug', 'privacy')->delete();

        $this->assertRefusedWith('The privacy policy page is missing.');
    }

    public function test_the_live_check_passes_once_the_real_text_is_in(): void
    {
        $this->ready();
        Page::where('slug', 'privacy')->update(['body' => "## Controller\n\nEsports Research Network e.V. …"]);

        [$code, $out] = $this->check();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Ready to go live', $out);
    }

    public function test_the_live_check_refuses_a_slightly_edited_placeholder(): void
    {
        $this->ready();
        Page::where('slug', 'privacy')->update(['body' => 'Our privacy policy is coming. Until then: [old policy](https://esportsresearch.net/imprint/).']);

        $this->assertRefusedWith('The privacy policy is still the placeholder.');
    }

    public function test_it_refuses_when_app_env_is_not_production(): void
    {
        $this->ready();
        $this->app['env'] = 'staging';

        $this->assertRefusedWith('APP_ENV in shared/.env is not production.');
    }

    public function test_it_refuses_when_debug_is_on(): void
    {
        $this->ready();
        config(['app.debug' => true]);

        $this->assertRefusedWith('APP_DEBUG in shared/.env is on. Set it to false.');
    }

    public function test_it_refuses_without_an_application_key(): void
    {
        $this->ready();
        config(['app.key' => '']);

        $this->assertRefusedWith('APP_KEY in shared/.env is empty.');
    }

    public function test_it_refuses_an_address_without_https(): void
    {
        $this->ready();
        config(['app.url' => 'http://esportsresearch.net']);

        $this->assertRefusedWith('APP_URL in shared/.env does not start with https://.');
    }

    public function test_it_refuses_the_staging_address(): void
    {
        $this->ready();
        config(['app.url' => 'https://NEXT.esportsresearch.net']);

        $this->assertRefusedWith('APP_URL in shared/.env is still the staging address.');
    }

    public function test_it_refuses_without_the_secure_session_cookie(): void
    {
        $this->ready();
        config(['session.secure' => null]);

        $this->assertRefusedWith('SESSION_SECURE_COOKIE in shared/.env is not true.');
    }

    public function test_it_refuses_the_log_mailer(): void
    {
        $this->ready();
        config(['mail.default' => 'log']);

        $this->assertRefusedWith('MAIL_MAILER in shared/.env is not smtp.');
    }

    public function test_it_refuses_an_empty_or_wrong_concern_address(): void
    {
        foreach ([null, '', 'not an address'] as $address) {
            $this->ready();
            config(['ern.concern.address' => $address]);

            $out = $this->assertRefusedWith('ERN_CONCERN_ADDRESS in shared/.env is empty or not an e-mail address. The concern form cannot send reports.');
            $this->assertStringNotContainsString('not an address', $out);
        }
    }

    public function test_it_refuses_the_array_mailer(): void
    {
        $this->ready();
        config(['mail.default' => 'array']);

        $this->assertRefusedWith('MAIL_MAILER in shared/.env is not smtp.');
    }

    public function test_it_refuses_without_a_sender_address(): void
    {
        $this->ready();
        config(['mail.from.address' => '']);

        $this->assertRefusedWith('MAIL_FROM_ADDRESS in shared/.env is empty or not an e-mail address.');
    }

    public function test_it_refuses_a_short_schedule_token(): void
    {
        $this->ready();
        config(['ern.schedule_token' => str_repeat('t', 63)]);

        $this->assertRefusedWith('ERN_SCHEDULE_TOKEN in shared/.env is shorter than 64 characters.');
    }

    public function test_an_empty_schedule_token_is_fine(): void
    {
        $this->ready();
        config(['ern.schedule_token' => '']);

        [$code, $out] = $this->check();

        $this->assertSame(0, $code, $out);
    }

    public function test_it_refuses_the_debug_log_level(): void
    {
        $this->ready();
        config([
            'logging.default' => 'stack',
            'logging.channels.stack.channels' => ['single', 'daily'],
            'logging.channels.daily.level' => 'DEBUG',
        ]);

        $this->assertRefusedWith('LOG_LEVEL in shared/.env is debug. Set it to warning.');
    }

    public function test_it_refuses_when_a_seed_password_is_set(): void
    {
        $this->ready();
        config(['ern.seed_password' => 'fake-seed-must-not-appear']);

        $out = $this->assertRefusedWith('SEED_PASSWORD is set in shared/.env.');
        $this->assertStringNotContainsString('fake-seed-must-not-appear', $out);
    }

    /** @return array<string, array{string}> */
    public static function exampleAddresses(): array
    {
        return [
            'example.test' => ['ada@example.test'],
            'example.com' => ['ada@example.com'],
            'example.org' => ['ada@example.org'],
            'example.net' => ['ada@example.net'],
            'upper case' => ['Ada@Example.COM'],
            'subdomain' => ['x@mail.example.org'],
        ];
    }

    #[DataProvider('exampleAddresses')]
    public function test_it_refuses_users_on_example_domains(string $address): void
    {
        $this->ready();
        User::factory()->create(['email' => $address]);

        $out = $this->assertRefusedWith('Some accounts use an address at an example domain');
        $this->assertStringNotContainsString($address, $out);
    }

    public function test_it_refuses_the_example_data_of_staging(): void
    {
        $this->ready();
        SystemValue::put(SystemValue::EXAMPLE_EVENTS, '1,2');

        $this->assertRefusedWith('The example data of the staging site is in this database.');
    }

    public function test_it_refuses_what_is_left_of_the_example_data(): void
    {
        $this->ready();
        Conference::factory()->create(['slug' => 'example26']);

        $this->assertRefusedWith('The example data of the staging site is in this database.');
    }

    public function test_the_placeholder_address_of_an_ended_member_is_accepted(): void
    {
        $this->ready();
        $member = User::factory()->create();
        app(AnonymizeMember::class)($member, now());
        $this->assertStringEndsWith('@members.invalid', $member->fresh()->email);

        [$code, $out] = $this->check();

        $this->assertSame(0, $code, $out);
    }

    public function test_it_accepts_real_looking_addresses(): void
    {
        $this->ready();
        User::factory()->create(['email' => 'ada@uni.invalid']);

        [$code, $out] = $this->check();

        $this->assertSame(0, $code, $out);
    }

    public function test_it_refuses_a_missing_backup_folder(): void
    {
        $this->ready();
        File::deleteDirectory($this->shared.'/backups');

        $this->assertRefusedWith('The backup folder (shared/storage/app/backups) is missing or cannot be written to.');
    }

    public function test_it_refuses_a_backup_folder_it_cannot_write(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('Root can always write.');
        }
        $this->ready();
        chmod($this->shared.'/backups', 0555);

        $this->assertRefusedWith('The backup folder (shared/storage/app/backups) is missing or cannot be written to.');
    }

    public function test_it_refuses_a_missing_env_file(): void
    {
        $this->ready();
        File::delete($this->shared.'/.env');

        $this->assertRefusedWith('shared/.env was not found.');
    }

    /** @return array<string, array{int}> */
    public static function readableModes(): array
    {
        return ['group can read' => [0640], 'others can read' => [0604]];
    }

    #[DataProvider('readableModes')]
    public function test_it_refuses_an_env_file_others_can_read(int $mode): void
    {
        $this->ready();
        chmod($this->shared.'/.env', $mode);

        $this->assertRefusedWith('shared/.env can be read or changed by others than its owner. Set its permissions to 600 (owner only).');
    }

    public function test_it_refuses_an_htaccess_without_require_all_denied(): void
    {
        $this->ready();
        File::put($this->shared.'/.htaccess', "# Require all denied\nOptions -Indexes\n");

        $this->assertRefusedWith('shared/.htaccess does not contain the line Require all denied.');
    }

    public function test_it_refuses_a_missing_htaccess(): void
    {
        $this->ready();
        File::delete($this->shared.'/.htaccess');

        $this->assertRefusedWith('shared/.htaccess does not contain the line Require all denied.');
    }

    public function test_it_refuses_when_the_database_cannot_be_reached(): void
    {
        $this->ready();
        $this->assertDatabaseUnreachable();
        // Also over an unfinished restore (R1-62).
        app(UnfinishedRestore::class)->begin(null);
        $this->assertDatabaseUnreachable();
    }

    private function assertDatabaseUnreachable(): void
    {
        $original = config('database.default');
        config([
            'database.connections.broken' => [
                'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => '1', 'database' => 'db-name-must-not-appear',
                'username' => 'user-must-not-appear', 'password' => 'pw-must-not-appear',
            ],
            'database.default' => 'broken',
        ]);
        DB::purge('broken');

        try {
            $out = $this->assertRefusedWith('The database cannot be reached with the settings in shared/.env.');
        } finally {
            config(['database.default' => $original]);
            DB::purge('broken');
        }

        foreach (['SQLSTATE', 'db-name-must-not-appear', 'user-must-not-appear', 'pw-must-not-appear', '127.0.0.1'] as $leak) {
            $this->assertStringNotContainsString($leak, $out);
        }
    }

    public function test_over_an_unfinished_restore_only_the_database_content_is_not_checked(): void
    {
        $this->ready();
        Page::where('slug', 'privacy')->delete();
        app(UnfinishedRestore::class)->begin('db-2027-01-31-101500.sql.gz');

        [$code, $out] = $this->check();
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('A restore has not finished, so the database was not checked.', $out);

        config(['app.debug' => true]);
        $this->assertRefusedWith('APP_DEBUG in shared/.env is on.');
        config(['app.debug' => false]);

        app(UnfinishedRestore::class)->finish();
        $this->assertRefusedWith('The privacy policy page is missing.');
    }

    public function test_all_failures_are_listed_together(): void
    {
        $this->ready();
        config(['app.debug' => true, 'mail.default' => 'log']);
        File::delete($this->shared.'/.htaccess');

        [$code, $out] = $this->check();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('- APP_DEBUG in shared/.env is on.', $out);
        $this->assertStringContainsString('- MAIL_MAILER in shared/.env is not smtp.', $out);
        $this->assertStringContainsString('- shared/.htaccess does not contain the line Require all denied.', $out);
    }

    public function test_secrets_never_appear_in_the_output(): void
    {
        $this->ready();
        User::factory()->create(['email' => 'leaky-person@example.com']);
        $this->app['env'] = 'staging';
        config([
            'app.debug' => true,
            'app.url' => 'http://leak-host-must-not-appear.example/path-must-not-appear',
            'session.secure' => false,
            'mail.default' => 'log',
            'mail.from.address' => 'sender-must-not-appear',
            'ern.schedule_token' => 'short-token-must-not-appear',
            'logging.channels.single.level' => 'debug',
            'ern.seed_password' => 'fake-seed-must-not-appear',
        ]);
        chmod($this->shared.'/.env', 0644);
        File::delete($this->shared.'/.htaccess');

        [$code, $out] = $this->check();

        $this->assertSame(1, $code);
        foreach (['FAKE-KEY-must-not-appear', 'fake-seed-must-not-appear', 'short-token-must-not-appear', 'sender-must-not-appear',
            'leak-host-must-not-appear', 'path-must-not-appear', 'leaky-person'] as $secret) {
            $this->assertStringNotContainsString($secret, $out);
        }
    }

    public function test_first_upload_warns_about_no_admin_and_no_scheduled_run_but_passes(): void
    {
        $this->ready();
        File::delete($this->shared.'/.content-seeded');

        [$code, $out] = $this->check();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Notes for the first upload (they do not stop it):', $out);
        $this->assertStringContainsString('- There is no admin yet.', $out);
        $this->assertStringContainsString('- The scheduled jobs have not run yet.', $out);
    }

    public function test_later_uploads_do_not_show_the_first_upload_notes(): void
    {
        $this->ready();

        [$code, $out] = $this->check();

        $this->assertSame(0, $code, $out);
        $this->assertStringNotContainsString('There is no admin yet.', $out);
        $this->assertStringNotContainsString('The scheduled jobs have not run yet.', $out);
    }

    public function test_first_upload_on_an_empty_database_reads_the_privacy_file(): void
    {
        $this->ready();
        File::delete($this->shared.'/.content-seeded');
        Schema::drop('pages');

        [$code, $out] = $this->check();

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('- The privacy policy is still the placeholder.', $out);
        $this->assertStringNotContainsString('SQLSTATE', $out);
    }

    public function test_a_truly_empty_database_on_the_first_upload_passes_with_both_notes(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            // As in the column test below: on MySQL, dropping tables that others point to is
            // refused and ends the test transaction. The check's table guards are the same on
            // every database, so SQLite proves them.
            $this->markTestSkipped('Dropping linked tables ends the test transaction on MySQL.');
        }
        $this->ready();
        File::delete($this->shared.'/.content-seeded');
        foreach (['user_roles', 'users', 'system_values', 'pages'] as $table) {
            Schema::drop($table);
        }
        File::makeDirectory($this->shared.'/db/seeders/content', 0755, true);
        File::put($this->shared.'/db/seeders/content/privacy.md', "## Controller\n\nThe board's real text.");
        $this->app->useDatabasePath($this->shared.'/db');

        [$code, $out] = $this->check();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('- There is no admin yet.', $out);
        $this->assertStringContainsString('- The scheduled jobs have not run yet.', $out);
    }

    public function test_an_unreadable_privacy_file_is_a_missing_page_and_shows_no_path(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('Root can always read.');
        }
        $this->ready();
        File::delete($this->shared.'/.content-seeded');
        Schema::drop('pages');
        File::makeDirectory($this->shared.'/db/seeders/content', 0755, true);
        File::put($this->shared.'/db/seeders/content/privacy.md', 'text');
        chmod($this->shared.'/db/seeders/content/privacy.md', 0000);
        $this->app->useDatabasePath($this->shared.'/db');

        $out = $this->assertRefusedWith('The privacy policy page is missing.');

        $this->assertStringNotContainsString($this->shared, $out);
    }

    public function test_the_null_log_channel_is_not_treated_as_debug(): void
    {
        $this->ready();
        config(['logging.default' => 'stack', 'logging.channels.stack.channels' => ['single', 'null']]);

        [$code, $out] = $this->check();

        $this->assertSame(0, $code, $out);
    }

    public function test_an_admin_who_is_not_approved_still_counts_as_no_admin(): void
    {
        // Made before ready(): that sets a fake application key, and a test admin's two-factor secret is encrypted with the real one.
        User::factory()->withRoles(Role::Admin)->unapproved()->create(['email' => 'pending@uni.invalid']);
        $this->ready();
        File::delete($this->shared.'/.content-seeded');

        [$code, $out] = $this->check();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('- There is no admin yet.', $out);
    }

    public function test_first_upload_with_an_admin_does_not_warn_about_the_admin(): void
    {
        User::factory()->withRoles(Role::Admin)->create(['email' => 'admin@uni.invalid']);
        $this->ready();
        File::delete($this->shared.'/.content-seeded');
        SystemValue::query()->create(['key' => SystemValue::LAST_SCHEDULED_RUN, 'value' => now()->toIso8601String()]);

        [$code, $out] = $this->check();

        $this->assertSame(0, $code, $out);
        $this->assertStringNotContainsString('There is no admin yet.', $out);
        $this->assertStringNotContainsString('The scheduled jobs have not run yet.', $out);
    }

    public function test_it_refuses_while_an_admin_has_no_confirmed_two_factor(): void
    {
        User::factory()->withRoles(Role::Admin)->withoutTwoFactor()->create(['email' => 'admin@uni.invalid']);
        $this->ready();

        $out = $this->assertRefusedWith('An admin has not set up two-factor sign-in. Each admin signs in once and sets it up, or the admin role is removed first.');

        $this->assertStringNotContainsString('admin@uni.invalid', $out);
    }

    public function test_an_unconfirmed_setup_counts_as_missing(): void
    {
        User::factory()->withRoles(Role::Admin)->create(['two_factor_confirmed_at' => null, 'email' => 'u@uni.invalid']);
        $this->ready();

        $this->assertRefusedWith('An admin has not set up two-factor sign-in.');
    }

    public function test_an_admin_with_two_factor_passes(): void
    {
        User::factory()->withRoles(Role::Admin)->create(['email' => 'user1@uni.invalid']);
        $this->ready();

        [$code, $out] = $this->check();

        $this->assertSame(0, $code, $out);
        $this->assertStringNotContainsString('two-factor', $out);
    }

    public function test_a_team_role_without_two_factor_does_not_fail(): void
    {
        User::factory()->withRoles(Role::Editor)->create(['email' => 'user2@uni.invalid']);
        User::factory()->create(['email' => 'user3@uni.invalid']);
        User::factory()->withRoles(Role::Admin)->create(['email' => 'user4@uni.invalid']);
        $this->ready();

        [$code, $out] = $this->check();

        $this->assertSame(0, $code, $out);
    }

    public function test_an_admin_who_is_not_approved_does_not_fail_the_two_factor_point(): void
    {
        User::factory()->withRoles(Role::Admin)->withoutTwoFactor()->unapproved()->create(['email' => 'user5@uni.invalid']);
        $this->ready();

        [$code, $out] = $this->check();

        $this->assertSame(0, $code, $out);
    }

    public function test_the_first_upload_does_not_fail_for_two_factor_and_prints_the_note(): void
    {
        User::factory()->withRoles(Role::Admin)->withoutTwoFactor()->create(['email' => 'user6@uni.invalid']);
        $this->ready();
        File::delete($this->shared.'/.content-seeded');

        [$code, $out] = $this->check();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('- Every admin sets up two-factor sign-in at the first sign-in. The next upload to live is refused until each admin has done so.', $out);
    }

    public function test_the_upload_that_brings_the_columns_is_not_refused(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Dropping a column ends the test transaction on MySQL.');
        }
        User::factory()->withRoles(Role::Admin)->withoutTwoFactor()->create(['email' => 'user7@uni.invalid']);
        $this->ready();
        Schema::table('users', fn ($table) => $table->dropColumn(['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at']));

        [$code, $out] = $this->check();

        $this->assertSame(0, $code, $out);
    }

    public function test_a_temporary_address_must_lie_below_the_final_one(): void
    {
        $this->ready();
        config(['ern.temporary_host' => 'live.esportsresearch.net']);
        $this->assertSame(0, $this->check()[0]);

        foreach (['https://live.esportsresearch.net', 'evil.example', 'esportsresearch.net'] as $value) {
            config(['ern.temporary_host' => $value]);
            [$code, $output] = $this->check();
            $this->assertNotSame(0, $code, $value);
            $this->assertStringContainsString('ERN_TEMPORARY_HOST in shared/.env is not an address below', $output);
        }
    }

    /** R1-86: any note to the board, not only the word "confirm". A link is none. */
    public function test_a_note_in_square_brackets_in_the_privacy_policy_refuses(): void
    {
        $this->ready();
        Page::where('slug', 'privacy')->update(['body' => 'We keep it for two years [the board confirms].']);
        $this->assertRefusedWith('The privacy policy still has notes in square brackets');

        Page::where('slug', 'privacy')->update(['body' => 'Write to [the board](mailto:board@example.test).']);
        [$code, $out] = $this->check();
        $this->assertSame(0, $code, $out);
    }

    public function test_an_empty_mail_setting_refuses(): void
    {
        foreach (['host' => 'MAIL_HOST', 'username' => 'MAIL_USERNAME', 'password' => 'MAIL_PASSWORD'] as $key => $line) {
            $this->ready();
            config(['mail.mailers.smtp.'.$key => '']);
            $this->assertRefusedWith($line.' in shared/.env is empty. No e-mail can be sent.');
        }
    }
}
