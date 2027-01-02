<?php

namespace Tests\Feature\Deploy;

use App\Console\Commands\BackupDatabase;
use Dotenv\Dotenv;
use Dotenv\Exception\InvalidFileException;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * R0-10: scripts/server.sh, the part of an upload that runs on the server. It runs for real
 * here, in a temporary folder, with a stand-in for PHP that writes down every call.
 */
class ServerScriptTest extends TestCase
{
    private string $root;

    private string $log;

    protected function setUp(): void
    {
        parent::setUp();
        if (! is_executable('/bin/bash') || trim((string) shell_exec('command -v find')) === '') {
            $this->markTestSkipped('bash and find are needed.');
        }

        $this->root = sys_get_temp_dir().'/ern-server-'.bin2hex(random_bytes(4));
        $this->log = $this->root.'/php-calls.log';
        File::makeDirectory($this->root.'/shared', 0755, true);
        File::put($this->root.'/shared/.env', "APP_NAME=ERN\nAPP_ENV=staging\nAPP_KEY=\nDB_PASSWORD=do-not-print\n");
        File::put($this->root.'/fake-php', <<<'SH'
            #!/usr/bin/env bash
            # The lock is the real one. It is not in the list of calls.
            if [ "$1" = "-r" ] && [[ "$2" == *flock* ]]; then [ -z "${STUB_LOCK_CODE:-}" ] || exit "$STUB_LOCK_CODE"; exec "$STUB_REAL_PHP" "$@"; fi
            echo "$(basename "$PWD") $*" >> "$STUB_LOG"
            if [ "$1" = "-r" ] && [[ "$2" == *intl* ]]; then [ -z "${STUB_NO_INTL:-}" ] || exit 1; [ -z "${STUB_NO_FILEINFO:-}" ] || exit 3; [ -z "${STUB_NO_ZIP:-}" ] || exit 4; [ -z "${STUB_NO_GD:-}" ] || exit 5; [ -z "${STUB_NO_EXIF:-}" ] || exit 6; [ -z "${STUB_NO_SIMPLEXML:-}" ] || exit 7; [ -z "${STUB_NO_CURL:-}" ] || exit 8; [ -z "${STUB_NO_SODIUM:-}" ] || exit 9; [ -z "${STUB_NO_ZLIB:-}" ] || exit 10; [ -z "${STUB_NO_PDO_MYSQL:-}" ] || exit 11; exit 0; fi
            if [ "$1" = "-r" ]; then [ -z "${STUB_PHP_OLD:-}" ]; exit $?; fi
            # What the framework does with a line it cannot read: it prints the value, whatever the command is.
            if [ -n "${STUB_BROKEN_ENV:-}" ]; then echo "The environment file is invalid!" >&2; echo "Failed to parse dotenv file. Encountered unexpected whitespace at [invented pass word]." >&2; exit 1; fi
            if [ "$2" = "up" ] && [ -n "${STUB_VIEWS:-}" ]; then echo "views-at-up $(ls "$STUB_VIEWS" 2>/dev/null | wc -l | tr -d ' ')" >> "$STUB_LOG"; fi
            if [[ ",${STUB_FAIL:-}," == *",$2,"* ]]; then echo "failed" >&2; exit 1; fi
            # What a restore that starts now would find: 1 when the lock is held.
            if [ "$1" = "artisan" ]; then "$STUB_REAL_PHP" -r 'echo flock(fopen($argv[1], "a"), LOCK_EX | LOCK_NB) ? "free" : "held", "\n";' "$ERN_ROOT/shared/storage/app/restore.lock" >> "$STUB_LOG.lock"; fi
            if [ "$2" = "migrate" ] && [ -n "${STUB_SLOW:-}" ]; then touch "$STUB_LOG.began"; sleep 2; touch "$STUB_LOG.ended"; fi
            if [ "$2" = "ern:backup-database" ]; then echo "${STUB_BACKUP-Saved db-2027-01-01-000000.sql.gz (1 KB). Deleted 0 old backup(s).}"; fi
            if [ "$2" = "key:generate" ]; then content="$(cat .env)"; printf '%s\n' "${content/APP_KEY=/APP_KEY=base64:stub}" > .env; fi
            exit 0
            SH);
        chmod($this->root.'/fake-php', 0755);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    private function release(string $name): void
    {
        File::makeDirectory($this->root.'/releases/'.$name.'/storage/logs', 0755, true);
        File::put($this->root.'/releases/'.$name.'/artisan', '');
    }

    /** @return array{0: int, 1: string} exit code and all output */
    private function server(string $args, array $env = []): array
    {
        $vars = $env + ['ERN_ROOT' => $this->root, 'PHP_BIN' => $this->root.'/fake-php', 'STUB_LOG' => $this->log, 'STUB_REAL_PHP' => PHP_BINARY];
        $prefix = implode(' ', array_map(fn ($k, $v) => $k.'='.escapeshellarg($v), array_keys($vars), $vars));
        exec($prefix.' bash '.escapeshellarg(base_path('scripts/server.sh')).' '.$args.' 2>&1', $out, $code);

        return [$code, implode("\n", $out)];
    }

    /** @return list<string> */
    private function calls(): array
    {
        return is_file($this->log) ? array_values(array_filter(explode("\n", File::get($this->log)))) : [];
    }

    private function current(): ?string
    {
        return is_link($this->root.'/current') ? basename(readlink($this->root.'/current')) : null;
    }

    public function test_a_first_upload_prepares_everything_and_switches_current(): void
    {
        $this->release('20270101-100000-aaaaaaa');

        [$code, $out] = $this->server('activate 20270101-100000-aaaaaaa');

        $this->assertSame(0, $code, $out);
        $this->assertSame('20270101-100000-aaaaaaa', $this->current());
        foreach (['app/private', 'app/backups', 'framework/cache', 'framework/sessions', 'framework/views', 'logs', 'app/erasures'] as $dir) {
            $this->assertDirectoryExists($this->root.'/shared/storage/'.$dir);
        }
        $this->assertSame('0700', substr(sprintf('%o', fileperms($this->root.'/shared/storage/app/erasures')), -4));
        $this->assertSame("Require all denied\n", File::get($this->root.'/shared/.htaccess'));
        $this->assertSame('../../shared/.env', readlink($this->root.'/releases/20270101-100000-aaaaaaa/.env'));
        $this->assertSame('../../shared/storage', readlink($this->root.'/releases/20270101-100000-aaaaaaa/storage'));
        $this->assertStringContainsString('APP_KEY=base64:stub', File::get($this->root.'/shared/.env'));
        $this->assertFileExists($this->root.'/shared/.content-seeded');
        $this->assertStringNotContainsString('do-not-print', $out);

        // The first two calls check the PHP version and the intl extension.
        $artisan = array_map(fn ($line) => explode(' ', $line)[2] ?? '', array_slice($this->calls(), 2));
        $this->assertSame(['env', 'key:generate', 'config:cache', 'route:cache', 'down', 'ern:backup-database', 'migrate', 'db:seed', 'view:cache', 'up'], $artisan);
    }

    public function test_a_later_upload_keeps_the_key_and_does_not_load_the_content_again(): void
    {
        File::put($this->root.'/shared/.env', "APP_ENV=staging\nAPP_KEY=base64:existing\nERN_ERASURE_KEY=existing-erasure-key-0123456789abcdef\n");
        File::put($this->root.'/shared/.content-seeded', '');
        $this->release('20270102-100000-bbbbbbb');

        [$code] = $this->server('activate 20270102-100000-bbbbbbb');

        $this->assertSame(0, $code);
        $this->assertSame("APP_ENV=staging\nAPP_KEY=base64:existing\nERN_ERASURE_KEY=existing-erasure-key-0123456789abcdef\n", File::get($this->root.'/shared/.env'));
        $log = implode("\n", $this->calls());
        $this->assertStringNotContainsString('key:generate', $log);
        $this->assertStringNotContainsString('db:seed', $log);
    }

    public function test_it_stops_without_the_settings_file_or_its_key_line(): void
    {
        $this->release('20270101-100000-aaaaaaa');
        File::delete($this->root.'/shared/.env');
        [$code, $out] = $this->server('activate 20270101-100000-aaaaaaa');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Create ern-next/shared/.env first', $out);

        File::put($this->root.'/shared/.env', "APP_NAME=ERN\n");
        [$code, $out] = $this->server('activate 20270101-100000-aaaaaaa');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('The line APP_KEY= is missing', $out);
        $this->assertNull($this->current());
    }

    /** R1-76: the log of an upload is public. */
    public function test_a_line_that_cannot_be_read_never_shows_its_value(): void
    {
        $this->release('20270101-100000-aaaaaaa');
        $this->assertSame(0, $this->server('activate 20270101-100000-aaaaaaa')[0]);
        $this->release('20270102-100000-bbbbbbb');

        foreach (['staging', 'live'] as $target) {
            [$code, $out] = $this->server('activate 20270102-100000-bbbbbbb', ['STUB_BROKEN_ENV' => '1', 'ERN_TARGET' => $target]);
            $this->assertSame(1, $code, $out);
            $this->assertStringContainsString('The settings file shared/.env cannot be read, so nothing was changed.', $out);
            $this->assertStringNotContainsString('invented', $out);
            $this->assertSame('20270101-100000-aaaaaaa', $this->current());
        }

        $this->assertSame(0, $this->server('activate 20270102-100000-bbbbbbb')[0]);
        [$code, $out] = $this->server('rollback', ['STUB_BROKEN_ENV' => '1']);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('The settings file shared/.env cannot be read, so nothing was changed.', $out);
        $this->assertStringNotContainsString('invented', $out);
        $this->assertSame('20270102-100000-bbbbbbb', $this->current());
    }

    public function test_it_stops_when_the_settings_file_does_not_name_its_environment(): void
    {
        // Without APP_ENV the platform would count as live, and live-only commands would run (R1-25).
        $this->release('20270101-100000-aaaaaaa');
        foreach (["APP_NAME=ERN\nAPP_KEY=\n", "APP_NAME=ERN\nAPP_ENV=\nAPP_KEY=\n", "APP_NAME=ERN\n# APP_ENV=staging\nAPP_KEY=\n"] as $content) {
            File::put($this->root.'/shared/.env', $content);
            [$code, $out] = $this->server('activate 20270101-100000-aaaaaaa');
            $this->assertSame(1, $code, $content);
            $this->assertStringContainsString('The line APP_ENV= is missing or empty', $out);
            $this->assertNull($this->current());
        }
    }

    public function test_a_too_old_php_stops_before_anything_changes(): void
    {
        $this->release('20270101-100000-aaaaaaa');

        [$code, $out] = $this->server('activate 20270101-100000-aaaaaaa', ['STUB_PHP_OLD' => '1']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('is not PHP 8.3 or newer', $out);
        $this->assertNull($this->current());
        $this->assertCount(1, $this->calls());
    }

    public function test_going_back_with_a_wrong_php_names_the_setting_and_not_the_lock(): void
    {
        $this->secondUpload();
        $before = $this->current();

        foreach ([['PHP_BIN' => 'php-that-is-not-there'], ['STUB_PHP_OLD' => '1']] as $env) {
            [$code, $out] = $this->server('rollback', $env);
            $this->assertSame(1, $code);
            $this->assertStringContainsString('is not PHP 8.3 or newer. Set the PHP_BIN variable on GitHub', $out);
            $this->assertStringNotContainsString('lock', $out);
        }
        $this->assertSame('', $this->artisanLog());
        $this->assertSame($before, $this->current());
    }

    public function test_going_back_does_not_ask_for_the_extensions(): void
    {
        File::put($this->root.'/shared/.env', "APP_ENV=staging\nAPP_KEY=base64:existing\n");
        $this->release('20270101-100000-aaaaaaa');
        $this->server('activate 20270101-100000-aaaaaaa');
        $this->release('20270102-100000-bbbbbbb');
        $this->server('activate 20270102-100000-bbbbbbb');

        [$code, $out] = $this->server('rollback', ['STUB_NO_INTL' => '1']);

        $this->assertSame(0, $code, $out);
        $this->assertSame('20270101-100000-aaaaaaa', $this->current());
    }

    public function test_php_without_the_intl_extension_stops_before_anything_changes(): void
    {
        $this->release('20270101-100000-aaaaaaa');

        [$code, $out] = $this->server('activate 20270101-100000-aaaaaaa', ['STUB_NO_INTL' => '1']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('has no intl extension', $out);
        $this->assertNull($this->current());
    }

    public function test_php_without_the_fileinfo_extension_stops_before_anything_changes(): void
    {
        $this->release('20270101-100000-aaaaaaa');

        [$code, $out] = $this->server('activate 20270101-100000-aaaaaaa', ['STUB_NO_FILEINFO' => '1']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('has no fileinfo extension', $out);
        $this->assertNull($this->current());
    }

    public function test_php_without_the_zip_extension_stops_before_anything_changes(): void
    {
        $this->release('20270101-100000-aaaaaaa');

        [$code, $out] = $this->server('activate 20270101-100000-aaaaaaa', ['STUB_NO_ZIP' => '1']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('has no zip extension. Switch it on in the customer area (PHP settings) and upload again.', $out);
        $this->assertNull($this->current());
    }

    public function test_php_without_the_gd_extension_stops_before_anything_changes(): void
    {
        $this->release('20270101-100000-aaaaaaa');

        [$code, $out] = $this->server('activate 20270101-100000-aaaaaaa', ['STUB_NO_GD' => '1']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('has no gd extension. Switch it on in the customer area (PHP settings) and upload again.', $out);
        $this->assertNull($this->current());
        $this->assertCount(2, $this->calls());
    }

    public function test_php_without_the_exif_extension_stops_before_anything_changes(): void
    {
        $this->release('20270101-100000-aaaaaaa');

        [$code, $out] = $this->server('activate 20270101-100000-aaaaaaa', ['STUB_NO_EXIF' => '1']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('has no exif extension. Switch it on in the customer area (PHP settings) and upload again.', $out);
        $this->assertNull($this->current());
        $this->assertCount(2, $this->calls());
    }

    public function test_php_without_the_simplexml_extension_stops_before_anything_changes(): void
    {
        $this->release('20270101-100000-aaaaaaa');

        [$code, $out] = $this->server('activate 20270101-100000-aaaaaaa', ['STUB_NO_SIMPLEXML' => '1']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('has no simplexml extension. Switch it on in the customer area (PHP settings) and upload again.', $out);
        $this->assertNull($this->current());
        $this->assertCount(2, $this->calls());
    }

    public function test_php_without_the_curl_extension_stops_before_anything_changes(): void
    {
        $this->release('20270101-100000-aaaaaaa');

        [$code, $out] = $this->server('activate 20270101-100000-aaaaaaa', ['STUB_NO_CURL' => '1']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('has no curl extension. Switch it on in the customer area (PHP settings) and upload again.', $out);
        $this->assertNull($this->current());
        $this->assertCount(2, $this->calls());
    }

    #[TestWith(['STUB_NO_SODIUM', 'sodium'])]
    #[TestWith(['STUB_NO_ZLIB', 'zlib'])]
    #[TestWith(['STUB_NO_PDO_MYSQL', 'pdo_mysql'])]
    public function test_the_extensions_for_backups_and_the_database_are_named_too(string $switch, string $name): void
    {
        $this->release('20270101-100000-aaaaaaa');

        [$code, $out] = $this->server('activate 20270101-100000-aaaaaaa', [$switch => '1']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('has no '.$name.' extension.', $out);
        $this->assertNull($this->current());
    }

    /** R1-86: a wrong folder in the settings of staging must not change the live site. */
    public function test_a_staging_run_never_touches_the_folder_of_the_live_site(): void
    {
        File::ensureDirectoryExists($this->root.'/shared');
        File::put($this->root.'/shared/.env', "APP_ENV=production\nAPP_KEY=base64:existing\n");
        $this->release('20270101-100000-aaaaaaa');
        foreach (['activate 20270101-100000-aaaaaaa', 'rollback'] as $args) {
            [$code, $out] = $this->server($args, ['ERN_TARGET' => 'staging']);
            $this->assertSame(1, $code);
            $this->assertStringContainsString('belongs to the live site. Nothing was changed.', $out);
            $this->assertNull($this->current());
        }
        foreach ($this->calls() as $call) {
            $this->assertDoesNotMatchRegularExpression('/ (migrate|down|ern:)/', $call);
        }

        [$code] = $this->server('activate 20270101-100000-aaaaaaa', ['ERN_TARGET' => 'live']);
        $this->assertSame(0, $code);
    }

    public function test_the_extension_stops_come_in_order_when_several_are_missing(): void
    {
        $this->release('20270101-100000-aaaaaaa');

        [, $out] = $this->server('activate 20270101-100000-aaaaaaa', ['STUB_NO_ZIP' => '1', 'STUB_NO_FILEINFO' => '1']);
        $this->assertStringContainsString('has no fileinfo extension', $out);

        [, $out] = $this->server('activate 20270101-100000-aaaaaaa', ['STUB_NO_ZIP' => '1', 'STUB_NO_FILEINFO' => '1', 'STUB_NO_INTL' => '1']);
        $this->assertStringContainsString('has no intl extension', $out);

        [, $out] = $this->server('activate 20270101-100000-aaaaaaa', ['STUB_NO_EXIF' => '1', 'STUB_NO_GD' => '1']);
        $this->assertStringContainsString('has no gd extension', $out);

        [, $out] = $this->server('activate 20270101-100000-aaaaaaa', ['STUB_NO_CURL' => '1', 'STUB_NO_SIMPLEXML' => '1']);
        $this->assertStringContainsString('has no simplexml extension', $out);
    }

    public function test_a_failed_migration_leaves_the_old_release_and_brings_the_site_back_up(): void
    {
        File::put($this->root.'/shared/.env', "APP_ENV=staging\nAPP_KEY=base64:existing\n");
        $this->release('20270101-100000-aaaaaaa');
        $this->server('activate 20270101-100000-aaaaaaa');
        $this->release('20270102-100000-bbbbbbb');
        File::delete($this->log);

        [$code, $out] = $this->server('activate 20270102-100000-bbbbbbb', ['STUB_FAIL' => 'migrate']);

        $this->assertNotSame(0, $code);
        $this->assertSame('20270101-100000-aaaaaaa', $this->current());
        $this->assertSame(1, substr_count($out, 'the upload failed'));
        $this->assertSame('20270102-100000-bbbbbbb artisan up', last($this->calls()));
        $this->assertDirectoryDoesNotExist($this->root.'/releases/20270102-100000-bbbbbbb');
    }

    public function test_a_stop_after_the_maintenance_page_brings_the_site_back_up_and_removes_the_new_release(): void
    {
        File::put($this->root.'/shared/.env', "APP_ENV=staging\nAPP_KEY=base64:existing\n");
        File::makeDirectory($this->root.'/current/public', 0755, true);
        File::put($this->root.'/current/public/index.html', 'something of Tobi');
        $this->release('20270101-100000-aaaaaaa');

        [$code, $out] = $this->server('activate 20270101-100000-aaaaaaa');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('real folder with files in it', $out);
        $this->assertSame('20270101-100000-aaaaaaa artisan up', last($this->calls()));
        $this->assertSame(1, substr_count($out, 'the upload failed'));
        $this->assertDirectoryDoesNotExist($this->root.'/releases/20270101-100000-aaaaaaa');
        $this->assertFileExists($this->root.'/current/public/index.html');
    }

    public function test_a_failure_after_the_switch_says_the_new_version_is_live(): void
    {
        File::put($this->root.'/shared/.env', "APP_ENV=staging\nAPP_KEY=base64:existing\n");
        $this->release('20270101-100000-aaaaaaa');

        [$code, $out] = $this->server('activate 20270101-100000-aaaaaaa', ['STUB_FAIL' => 'up']);

        $this->assertNotSame(0, $code);
        $this->assertSame('20270101-100000-aaaaaaa', $this->current());
        $this->assertStringContainsString('The new version is live, but the last step failed', $out);
        $this->assertStringNotContainsString('back on the previous version', $out);
        $this->assertDirectoryExists($this->root.'/releases/20270101-100000-aaaaaaa');
    }

    public function test_a_current_folder_that_cannot_be_emptied_is_never_reported_as_switched(): void
    {
        File::put($this->root.'/shared/.env', "APP_ENV=staging\nAPP_KEY=base64:existing\n");
        File::makeDirectory($this->root.'/current', 0755, true);
        symlink('/nowhere', $this->root.'/current/broken-link');
        $this->release('20270101-100000-aaaaaaa');

        [$code, $out] = $this->server('activate 20270101-100000-aaaaaaa');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('could not be emptied', $out);
        $this->assertStringNotContainsString('is live on', $out);
        $this->assertTrue(is_link($this->root.'/current/broken-link'));
    }

    public function test_going_back_skips_an_upload_that_never_went_live(): void
    {
        File::put($this->root.'/shared/.env', "APP_ENV=staging\nAPP_KEY=base64:existing\n");
        $this->release('20270101-100000-aaaaaaa');
        $this->server('activate 20270101-100000-aaaaaaa');
        $this->release('20270102-100000-bbbbbbb');
        $this->server('activate 20270102-100000-bbbbbbb', ['STUB_FAIL' => 'migrate']);
        $this->release('20270103-100000-ccccccc');
        $this->server('activate 20270103-100000-ccccccc');
        $this->assertDirectoryDoesNotExist($this->root.'/releases/20270102-100000-bbbbbbb');

        $this->server('rollback');

        $this->assertSame('20270101-100000-aaaaaaa', $this->current());
    }

    public function test_live_stops_when_the_launch_check_fails(): void
    {
        $this->release('20270101-100000-aaaaaaa');

        [$code, $out] = $this->server('activate 20270101-100000-aaaaaaa', ['ERN_TARGET' => 'live', 'STUB_FAIL' => 'ern:check-launch']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('The launch check failed', $out);
        $this->assertNull($this->current());
        $this->assertStringNotContainsString(' down', implode("\n", $this->calls()));
    }

    public function test_live_runs_the_launch_check_with_the_shared_folder(): void
    {
        $this->release('20270101-100000-aaaaaaa');

        [$code, $out] = $this->server('activate 20270101-100000-aaaaaaa', ['ERN_TARGET' => 'live']);

        $this->assertSame(0, $code, $out);
        $calls = implode("\n", $this->calls());
        $this->assertStringContainsString('ern:check-launch --shared='.$this->root.'/shared', $calls);
        $this->assertLessThan(strpos($calls, 'config:cache'), strpos($calls, 'ern:check-launch'));
    }

    public function test_staging_does_not_run_the_launch_check(): void
    {
        $this->release('20270101-100000-aaaaaaa');
        $this->server('activate 20270101-100000-aaaaaaa');

        $this->assertStringNotContainsString('ern:check-launch', implode("\n", $this->calls()));
    }

    public function test_empty_folders_left_by_the_customer_area_are_replaced_but_files_are_never_deleted(): void
    {
        File::makeDirectory($this->root.'/current/public', 0755, true);
        $this->release('20270101-100000-aaaaaaa');

        [$code] = $this->server('activate 20270101-100000-aaaaaaa');
        $this->assertSame(0, $code);
        $this->assertSame('20270101-100000-aaaaaaa', $this->current());

        File::delete($this->root.'/current');
        File::makeDirectory($this->root.'/current/public', 0755, true);
        File::put($this->root.'/current/public/index.html', 'something of Tobi');
        $this->release('20270102-100000-bbbbbbb');

        [$code, $out] = $this->server('activate 20270102-100000-bbbbbbb');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('real folder with files in it', $out);
        $this->assertFileExists($this->root.'/current/public/index.html');
    }

    public function test_only_the_five_newest_releases_are_kept(): void
    {
        File::put($this->root.'/shared/.env', "APP_ENV=staging\nAPP_KEY=base64:existing\n");
        foreach (range(1, 7) as $day) {
            $this->release(sprintf('202701%02d-100000-aaaaaaa', $day));
            if ($day < 7) {
                File::put($this->root.sprintf('/releases/202701%02d-100000-aaaaaaa/.activated', $day), '');
            }
        }
        $this->release('20261231-100000-stopped');   // stopped at the launch check, never live

        $this->server('activate 20270107-100000-aaaaaaa');

        $this->assertSame(['20270103-100000-aaaaaaa', '20270104-100000-aaaaaaa', '20270105-100000-aaaaaaa', '20270106-100000-aaaaaaa', '20270107-100000-aaaaaaa'],
            array_map('basename', File::directories($this->root.'/releases')));
    }

    public function test_going_back_switches_to_the_previous_release(): void
    {
        File::put($this->root.'/shared/.env', "APP_ENV=staging\nAPP_KEY=base64:existing\n");
        $this->release('20270101-100000-aaaaaaa');
        $this->server('activate 20270101-100000-aaaaaaa');
        $this->release('20270102-100000-bbbbbbb');
        $this->server('activate 20270102-100000-bbbbbbb');

        [$code, $out] = $this->server('rollback');
        $this->assertSame(0, $code, $out);
        $this->assertSame('20270101-100000-aaaaaaa', $this->current());
        $this->assertStringContainsString('Database changes of the newer release are not undone', $out);
        $calls = array_values(array_filter($this->calls(), fn ($c) => str_contains($c, 'artisan')));
        // Behind the maintenance page: down, (switch), templates for the previous release, up.
        $last = array_slice(array_map(fn ($c) => substr($c, strpos($c, 'artisan')), $calls), -3);
        $this->assertSame(['artisan down --retry=60', 'artisan view:cache', 'artisan up'], $last);

        [$code, $out] = $this->server('rollback');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('No earlier release to go back to', $out);
        $this->assertSame('20270101-100000-aaaaaaa', $this->current());
    }

    /** R1-95: only bash, tar, readlink and PHP are known to be there at the hosting. Awk failed silently for the reader of the log. */
    public function test_going_back_needs_no_awk(): void
    {
        File::put($this->root.'/shared/.env', "APP_ENV=staging\nAPP_KEY=base64:existing\n");
        foreach (['20270101-100000-aaaaaaa', '20270102-100000-bbbbbbb', '20270103-100000-ccccccc'] as $release) {
            $this->release($release);
            $this->server('activate '.$release);
        }
        $programs = $this->root.'/programs';
        File::ensureDirectoryExists($programs);
        File::put($programs.'/awk', "#!/bin/sh\necho 'awk: command not found' >&2\nexit 127\n");
        chmod($programs.'/awk', 0755);

        [$code, $out] = $this->server('rollback', ['PATH' => $programs.':'.getenv('PATH')]);

        $this->assertSame(0, $code, $out);
        $this->assertSame('20270102-100000-bbbbbbb', $this->current());
    }

    public function test_going_back_twice_around_a_new_upload_never_returns_to_the_broken_version(): void
    {
        File::put($this->root.'/shared/.env', "APP_ENV=staging\nAPP_KEY=base64:existing\n");
        foreach (['20270101-100000-aaaaaaa', '20270102-100000-bbbbbbb'] as $release) {
            $this->release($release);
            $this->server('activate '.$release);
        }
        $this->server('rollback');                       // B was broken: back on A
        $this->release('20270103-100000-ccccccc');
        $this->server('activate 20270103-100000-ccccccc'); // C is broken too

        [$code, $out] = $this->server('rollback');

        $this->assertSame(0, $code, $out);
        $this->assertSame('20270101-100000-aaaaaaa', $this->current(), 'Back on A, the last good one, not on B.');
    }

    #[TestWith(['config:cache', 'The settings could not be prepared for the previous version. Nothing was switched. Tell Claude.', 'b'])]
    #[TestWith(['route:cache', 'The addresses could not be prepared for the previous version. Nothing was switched. Tell Claude.', 'b'])]
    #[TestWith(['down', 'Going back failed. The site is still on the version you wanted to leave. Tell Claude.', 'b'])]
    #[TestWith(['view:cache', 'The previous version is in place, but the last step failed. Look at the site and tell Claude.', 'a'])]
    #[TestWith(['up', 'The previous version is in place, but the last step failed. Look at the site and tell Claude.', 'a'])]
    public function test_a_failed_way_back_says_so_in_one_fixed_sentence(string $step, string $sentence, string $now): void
    {
        File::put($this->root.'/shared/.env', "APP_ENV=staging\nAPP_KEY=base64:existing\n");
        $names = ['a' => '20270101-100000-aaaaaaa', 'b' => '20270102-100000-bbbbbbb'];
        foreach ($names as $name) {
            $this->release($name);
            $this->server('activate '.$name);
        }

        [$code, $out] = $this->server('rollback', ['STUB_FAIL' => $step]);

        $this->assertNotSame(0, $code);
        $this->assertSame('STOPPED: '.$sentence, trim($out));
        $this->assertSame($names[$now], $this->current());
        $this->assertFileDoesNotExist($this->root.'/shared/storage/framework/down');
    }

    #[TestWith(['config:cache', 'The settings'])]
    #[TestWith(['route:cache', 'The addresses'])]
    public function test_a_failing_cache_step_changes_nothing_on_the_site(string $step, string $sentence): void
    {
        File::put($this->root.'/shared/.env', "APP_ENV=staging\nAPP_KEY=base64:existing\n");
        $this->release('20270101-100000-aaaaaaa');
        $this->server('activate 20270101-100000-aaaaaaa');
        $this->release('20270102-100000-bbbbbbb');
        File::delete($this->log);

        [$code, $out] = $this->server('activate 20270102-100000-bbbbbbb', ['STUB_FAIL' => $step]);

        $this->assertNotSame(0, $code);
        // Without the word a red run counts as a lost connection (docs/DEPLOY.md), and the log is public (R1-83).
        $this->assertStringContainsString('STOPPED: '.$sentence.' could not be prepared for the new version. The site was not changed. Tell Claude.', $out);
        $this->assertStringNotContainsString('failed', $out);
        $this->assertSame('20270101-100000-aaaaaaa', $this->current());
        $calls = implode("\n", $this->calls());
        $this->assertStringNotContainsString('artisan down', $calls);
        $this->assertStringNotContainsString('artisan migrate', $calls);
        $this->assertStringNotContainsString('view:cache', $calls, 'Compiled templates are shared with the live release.');
    }

    public function test_a_failed_upload_removes_the_compiled_templates_of_the_new_release(): void
    {
        File::put($this->root.'/shared/.env', "APP_ENV=staging\nAPP_KEY=base64:existing\n");
        $this->release('20270101-100000-aaaaaaa');
        $this->server('activate 20270101-100000-aaaaaaa');
        $this->release('20270102-100000-bbbbbbb');
        File::put($this->root.'/shared/storage/framework/views/compiled.php', 'new release template');

        $this->server('activate 20270102-100000-bbbbbbb', ['STUB_FAIL' => 'up']);
        $this->assertFileExists($this->root.'/shared/storage/framework/views/compiled.php', 'After the switch the new release is live and keeps them.');

        $this->release('20270103-100000-ccccccc');
        [$code] = $this->server('activate 20270103-100000-ccccccc', ['STUB_FAIL' => 'migrate', 'STUB_VIEWS' => $this->root.'/shared/storage/framework/views']);
        $this->assertNotSame(0, $code);
        $this->assertFileDoesNotExist($this->root.'/shared/storage/framework/views/compiled.php');
        // Already gone when the site came back up, so the previous release never served them.
        $this->assertContains('views-at-up 0', $this->calls());
    }

    public function test_the_maintenance_page_is_removed_even_when_the_new_release_cannot_start(): void
    {
        File::put($this->root.'/shared/.env', "APP_ENV=staging\nAPP_KEY=base64:existing\n");
        $this->release('20270101-100000-aaaaaaa');
        $this->server('activate 20270101-100000-aaaaaaa');
        $this->release('20270102-100000-bbbbbbb');
        File::makeDirectory($this->root.'/shared/storage/framework', 0755, true, true);
        File::put($this->root.'/shared/storage/framework/down', '{}');

        [$code, $out] = $this->server('activate 20270102-100000-bbbbbbb', ['STUB_FAIL' => 'migrate,up']);

        $this->assertNotSame(0, $code);
        $this->assertFileDoesNotExist($this->root.'/shared/storage/framework/down');
        $this->assertStringContainsString('a part of the change may have stayed', $out);
    }

    public function test_going_back_always_brings_the_site_up_again(): void
    {
        File::put($this->root.'/shared/.env', "APP_ENV=staging\nAPP_KEY=base64:existing\n");
        foreach (['20270101-100000-aaaaaaa', '20270102-100000-bbbbbbb'] as $release) {
            $this->release($release);
            $this->server('activate '.$release);
        }
        File::makeDirectory($this->root.'/shared/storage/framework', 0755, true, true);
        File::put($this->root.'/shared/storage/framework/down', '{}');

        [$code] = $this->server('rollback', ['STUB_FAIL' => 'view:cache,up']);

        $this->assertNotSame(0, $code);
        $this->assertFileDoesNotExist($this->root.'/shared/storage/framework/down', 'Never left on "back in a minute".');
    }

    public function test_an_unknown_release_is_refused(): void
    {
        [$code, $out] = $this->server('activate 20991231-000000-zzzzzzz');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('was not uploaded', $out);
    }

    // R1-62: every upload saves the database first, and nothing opens the site over a half-filled database.

    /** A first upload that went live, and a second one that is ready. */
    private function secondUpload(): void
    {
        File::put($this->root.'/shared/.env', "APP_ENV=staging\nAPP_KEY=base64:existing\n");
        $this->release('20270101-100000-aaaaaaa');
        $this->server('activate 20270101-100000-aaaaaaa');
        $this->release('20270102-100000-bbbbbbb');
        File::delete($this->log);
    }

    private function mark(string $firstLine = 'db-2027-01-31-101500.sql.gz'): string
    {
        File::put($this->root.'/shared/storage/framework/down', '{}');
        File::put($this->root.'/shared/storage/app/restore-unfinished.txt', $firstLine."\nA restore has not finished.\n");

        return $this->root.'/shared/storage/app/restore-unfinished.txt';
    }

    private function artisanLog(): string
    {
        return implode("\n", array_filter($this->calls(), fn ($line) => str_contains($line, 'artisan')));
    }

    public function test_every_upload_saves_the_database_behind_the_maintenance_page_before_it_changes_it(): void
    {
        $this->secondUpload();

        [$code, $out] = $this->server('activate 20270102-100000-bbbbbbb');

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString("artisan down --retry=60\n20270102-100000-bbbbbbb artisan ern:backup-database --no-prune --skip-empty\n20270102-100000-bbbbbbb artisan migrate --force", $this->artisanLog());
        $this->assertStringContainsString('Saved the database first: db-2027-01-01-000000.sql.gz.', $out);
    }

    public function test_a_failed_backup_stops_the_upload_before_the_database_changes(): void
    {
        $this->secondUpload();

        [$code, $out] = $this->server('activate 20270102-100000-bbbbbbb', ['STUB_FAIL' => 'ern:backup-database']);

        $this->assertSame(1, $code);
        $this->assertStringNotContainsString('migrate', $this->artisanLog());
        $this->assertSame('20270101-100000-aaaaaaa', $this->current());
        $this->assertSame('20270102-100000-bbbbbbb artisan up', last($this->calls()));
        $this->assertStringContainsString('the database could not be saved first. Nothing in the database was changed. The site is back on the previous version.', $out);
        $this->assertStringNotContainsString('failed'."\n", $out."\n", 'What the command wrote is never printed.');
    }

    public function test_an_answer_without_a_file_name_counts_as_a_failed_backup_and_is_not_printed(): void
    {
        $this->secondUpload();

        [$code, $out] = $this->server('activate 20270102-100000-bbbbbbb', ['STUB_BACKUP' => 'SQLSTATE host db-secret-host user secret-user']);

        $this->assertSame(1, $code);
        $this->assertStringNotContainsString('migrate', $this->artisanLog());
        $this->assertStringNotContainsString('secret', $out);
    }

    public function test_only_the_first_upload_goes_on_without_tables(): void
    {
        $empty = ['STUB_BACKUP' => BackupDatabase::NOTHING_TO_SAVE];
        $this->release('20270101-100000-aaaaaaa');
        [$code, $out] = $this->server('activate 20270101-100000-aaaaaaa', $empty);
        $this->assertSame(0, $code, $out);
        $this->assertStringNotContainsString('Saved the database', $out);

        File::delete($this->log);
        $this->release('20270102-100000-bbbbbbb');
        [$code, $out] = $this->server('activate 20270102-100000-bbbbbbb', $empty);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('the database has no tables, although an earlier upload filled it', $out);
        $this->assertStringNotContainsString('migrate', $this->artisanLog());
        $this->assertSame('20270101-100000-aaaaaaa', $this->current());
    }

    public function test_a_change_that_stopped_half_way_names_the_backup_to_restore(): void
    {
        $this->secondUpload();

        [$code, $out] = $this->server('activate 20270102-100000-bbbbbbb', ['STUB_FAIL' => 'migrate']);

        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('Do not upload again yet.', $out);
        $this->assertStringContainsString('Start "Restore a backup" now and type db-2027-01-01-000000.sql.gz, not "latest".', $out);
    }

    public function test_a_first_upload_that_stopped_half_way_says_that_there_is_no_backup(): void
    {
        $this->release('20270101-100000-aaaaaaa');

        [$code, $out] = $this->server('activate 20270101-100000-aaaaaaa', ['STUB_FAIL' => 'migrate', 'STUB_BACKUP' => BackupDatabase::NOTHING_TO_SAVE]);

        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('There is no backup from before the change', $out);
    }

    public function test_a_stop_after_the_change_names_the_backup_and_keeps_the_known_sentence(): void
    {
        $this->secondUpload();

        [$code, $out] = $this->server('activate 20270102-100000-bbbbbbb', ['STUB_FAIL' => 'view:cache']);

        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('Database updates that the new version had already made stay.', $out);
        $this->assertStringContainsString('The database from before this upload is saved as db-2027-01-01-000000.sql.gz.', $out);
    }

    public function test_an_upload_over_an_unfinished_restore_is_put_in_place_and_the_site_stays_closed(): void
    {
        $this->secondUpload();
        $mark = $this->mark();
        File::delete($this->root.'/shared/.content-seeded');

        [$code, $out] = $this->server('activate 20270102-100000-bbbbbbb');

        $this->assertSame(1, $code, 'Red: Tobi has to restore next.');
        $this->assertSame('20270102-100000-bbbbbbb', $this->current());
        $this->assertFileExists($this->root.'/releases/20270102-100000-bbbbbbb/.activated');
        foreach (['ern:backup-database', 'migrate', 'db:seed', 'artisan up'] as $never) {
            $this->assertStringNotContainsString($never, $this->artisanLog());
        }
        $this->assertFileExists($mark);
        $this->assertFileExists($this->root.'/shared/storage/framework/down');
        $this->assertStringContainsString('The new version is in place, but the site stays on the maintenance page', $out);
        $this->assertStringContainsString('type db-2027-01-31-101500.sql.gz, not "latest"', $out);
    }

    public function test_a_failed_upload_over_an_unfinished_restore_keeps_the_site_closed(): void
    {
        $this->secondUpload();
        $mark = $this->mark();

        [$code, $out] = $this->server('activate 20270102-100000-bbbbbbb', ['STUB_FAIL' => 'view:cache,up']);

        $this->assertNotSame(0, $code);
        $this->assertSame('20270101-100000-aaaaaaa', $this->current());
        $this->assertDirectoryDoesNotExist($this->root.'/releases/20270102-100000-bbbbbbb');
        $this->assertStringNotContainsString('artisan up', $this->artisanLog());
        $this->assertFileExists($mark);
        $this->assertFileExists($this->root.'/shared/storage/framework/down');
        $this->assertStringContainsString('The site stays on the maintenance page, because a restore has not finished.', $out);
    }

    public function test_going_back_is_refused_over_an_unfinished_restore(): void
    {
        $this->secondUpload();
        $this->server('activate 20270102-100000-bbbbbbb');
        $this->mark();
        File::delete($this->log);

        [$code, $out] = $this->server('rollback');

        $this->assertSame(1, $code);
        // The one call is the look at the PHP version. Nothing of the platform ran.
        $this->assertCount(1, $this->calls());
        $this->assertStringContainsString('-r exit(PHP_VERSION_ID', $this->calls()[0]);
        $this->assertSame('20270102-100000-bbbbbbb', $this->current());
        $this->assertFileExists($this->root.'/shared/storage/framework/down');
        $this->assertStringContainsString('A restore has not finished. Going back would open the site over a half-filled database. Nothing was switched. Start "Restore a backup" and type db-2027-01-31-101500.sql.gz', $out);
    }

    public function test_an_upload_and_going_back_hold_the_lock_of_a_restore_for_their_whole_run(): void
    {
        $this->secondUpload();
        foreach (['activate 20270102-100000-bbbbbbb', 'rollback'] as $args) {
            File::delete($this->log.'.lock');
            [$code, $out] = $this->server($args);
            $this->assertSame(0, $code, $out);
            $states = array_values(array_filter(explode("\n", File::get($this->log.'.lock'))));
            $this->assertGreaterThan(3, count($states));
            $this->assertSame(['held'], array_values(array_unique($states)), $args);

            // Free again as soon as the script has ended.
            $this->assertTrue(flock(fopen($this->root.'/shared/storage/app/restore.lock', 'c'), LOCK_EX | LOCK_NB));
        }
    }

    public function test_nothing_starts_while_a_restore_or_another_upload_still_runs(): void
    {
        $this->secondUpload();
        $before = $this->current();
        $lock = fopen($this->root.'/shared/storage/app/restore.lock', 'c');
        flock($lock, LOCK_EX);
        foreach (['activate 20270102-100000-bbbbbbb', 'rollback'] as $args) {
            [$code, $out] = $this->server($args);
            $this->assertSame(1, $code);
            $this->assertStringContainsString('Another upload or restore is still running on the server.', $out);
        }
        $this->assertStringNotContainsString('artisan', implode("\n", $this->calls()));
        $this->assertSame($before, $this->current());
        fclose($lock);

        [$code, $out] = $this->server('activate 20270102-100000-bbbbbbb');
        $this->assertSame(0, $code, $out);
    }

    /** The start of a shell line that runs the script outside of server(). */
    private function serverLine(string $args): string
    {
        return 'ERN_ROOT='.escapeshellarg($this->root).' PHP_BIN='.escapeshellarg($this->root.'/fake-php').' STUB_LOG='.escapeshellarg($this->log)
            .' STUB_REAL_PHP='.escapeshellarg(PHP_BINARY).' bash '.escapeshellarg(base_path('scripts/server.sh')).' '.$args;
    }

    public function test_a_server_that_does_not_keep_the_lock_is_refused(): void
    {
        $this->secondUpload();
        $before = $this->current();
        foreach (['activate 20270102-100000-bbbbbbb', 'rollback'] as $args) {
            [$code, $out] = $this->server($args, ['STUB_LOCK_CODE' => '4']);
            $this->assertSame(1, $code);
            $this->assertStringContainsString('This server does not keep the lock that protects the database (code 4).', $out);
        }
        $this->assertSame('', $this->artisanLog());
        $this->assertSame($before, $this->current());
    }

    public function test_the_lock_outlives_a_killed_script_until_its_last_step_has_ended(): void
    {
        $this->secondUpload();
        $free = fn () => flock(fopen($this->root.'/shared/storage/app/restore.lock', 'c'), LOCK_EX | LOCK_NB);
        $wait = function (callable $done): bool {
            for ($i = 0; $i < 100 && ! $done(); $i++) {
                usleep(100_000);
            }

            return $done();
        };
        $pid = (int) exec('STUB_SLOW=1 '.$this->serverLine('activate 20270102-100000-bbbbbbb').' > /dev/null 2>&1 & echo $!');
        $this->assertTrue($wait(fn () => is_file($this->log.'.began')));

        exec('kill -9 '.$pid, $out, $code);
        $this->assertSame(0, $code);
        // The script is gone, the database change goes on.
        $this->assertFileDoesNotExist($this->log.'.ended');
        $this->assertFalse($free());

        $this->assertTrue($wait(fn () => is_file($this->log.'.ended')));
        $this->assertTrue($wait($free));
        $this->assertSame('20270101-100000-aaaaaaa', $this->current());
    }

    public function test_an_upload_whose_output_nobody_reads_is_finished(): void
    {
        $this->secondUpload();
        $line = $this->serverLine('activate 20270102-100000-bbbbbbb').' 2> /dev/null | true; exit ${PIPESTATUS[0]}';
        exec('bash -c '.escapeshellarg($line), $out, $code);

        $this->assertSame(0, $code);
        $this->assertSame('20270102-100000-bbbbbbb', $this->current());
        $this->assertStringContainsString('artisan up', $this->artisanLog());
    }

    public function test_a_folder_that_is_being_uploaded_is_not_cleaned_away(): void
    {
        $this->secondUpload();
        $this->release('20270103-100000-ccccccc');

        [$code, $out] = $this->server('activate 20270102-100000-bbbbbbb');

        $this->assertSame(0, $code, $out);
        $this->assertDirectoryExists($this->root.'/releases/20270103-100000-ccccccc');
    }

    public function test_the_platform_and_the_script_use_the_same_lock_and_mark(): void
    {
        // The tests replace both paths, so the file is read afresh here.
        $config = require base_path('config/ern.php');
        $script = File::get(base_path('scripts/server.sh'));
        foreach (['restore_lock' => 'app/restore.lock', 'restore_mark' => 'app/restore-unfinished.txt'] as $key => $path) {
            $this->assertSame(storage_path($path), $config[$key]);
            $this->assertStringContainsString('$ROOT/shared/storage/'.$path, $script);
        }
    }

    public function test_the_first_content_that_fails_is_not_printed_and_the_site_is_back(): void
    {
        $this->release('20270101-100000-aaaaaaa');
        [$code, $out] = $this->server('activate 20270101-100000-aaaaaaa', ['STUB_FAIL' => 'db:seed']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Loading the site content failed.', $out);
        $this->assertDoesNotMatchRegularExpression('/^failed$/m', $out);
        $this->assertFileDoesNotExist($this->root.'/shared/.content-seeded');
        $this->assertStringContainsString('artisan up', $this->artisanLog());
    }

    public function test_going_back_says_when_its_last_step_fails(): void
    {
        $this->secondUpload();
        $this->server('activate 20270102-100000-bbbbbbb');

        [$code, $out] = $this->server('rollback', ['STUB_FAIL' => 'up']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('The previous version is in place, but the last step failed.', $out);
        $this->assertStringNotContainsString('start this button again', $out);
    }

    public function test_the_error_of_a_database_change_is_not_printed(): void
    {
        $this->secondUpload();
        [, $out] = $this->server('activate 20270102-100000-bbbbbbb', ['STUB_FAIL' => 'migrate']);
        $this->assertStringContainsString('The error is in the newest log file on the server', $out);
        $this->assertDoesNotMatchRegularExpression('/^failed$/m', $out);
    }

    public function test_only_a_backup_name_is_printed_from_the_mark(): void
    {
        $this->secondUpload();
        foreach (['unknown', 'strange $(text)', 'db-2027-01-31-101500.sql.gz; rm'] as $line) {
            $this->mark($line);
            [$code, $out] = $this->server('rollback');
            $this->assertSame(1, $code);
            $this->assertStringContainsString('the safety copy that the first red restore named', $out);
            $this->assertStringNotContainsString($line, $out);
        }
    }

    private function erasureKeyLines(): array
    {
        return preg_grep('/^ERN_ERASURE_KEY=/', explode("\n", File::get($this->root.'/shared/.env')));
    }

    public function test_the_first_upload_creates_the_erasure_key_and_never_prints_it(): void
    {
        $this->release('20270101-100000-aaaaaaa');

        [$code, $out] = $this->server('activate 20270101-100000-aaaaaaa');

        $this->assertSame(0, $code, $out);
        $lines = $this->erasureKeyLines();
        $this->assertCount(1, $lines);
        $this->assertMatchesRegularExpression('/^ERN_ERASURE_KEY=[0-9a-f]{64}$/', reset($lines));
        $this->assertStringNotContainsString(substr(reset($lines), 16), $out);
        $this->assertStringContainsString('Created the erasure key', $out);
        $this->assertStringContainsString('do-not-print', File::get($this->root.'/shared/.env'));
    }

    public function test_an_empty_erasure_key_line_is_filled_and_other_lines_stay(): void
    {
        File::put($this->root.'/shared/.env', "APP_ENV=staging\nERN_ERASURE_KEY=\nAPP_KEY=base64:existing\nDB_PASSWORD=do-not-print\n");
        $this->release('20270101-100000-aaaaaaa');

        [$code, $out] = $this->server('activate 20270101-100000-aaaaaaa');

        $this->assertSame(0, $code, $out);
        $env = File::get($this->root.'/shared/.env');
        $this->assertMatchesRegularExpression('/^APP_ENV=staging\nERN_ERASURE_KEY=[0-9a-f]{64}\nAPP_KEY=base64:existing\nDB_PASSWORD=do-not-print\n$/', $env);
        $this->assertFileDoesNotExist($this->root.'/shared/.env.new');
    }

    public function test_a_missing_erasure_key_line_is_added(): void
    {
        File::put($this->root.'/shared/.env', "APP_ENV=staging\nAPP_KEY=base64:existing");
        $this->release('20270101-100000-aaaaaaa');

        [$code, $out] = $this->server('activate 20270101-100000-aaaaaaa');

        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/^APP_ENV=staging\nAPP_KEY=base64:existing\nERN_ERASURE_KEY=[0-9a-f]{64}\n$/', File::get($this->root.'/shared/.env'));
    }

    public function test_an_existing_erasure_key_is_kept(): void
    {
        $content = "APP_ENV=staging\nAPP_KEY=base64:existing\nERN_ERASURE_KEY=\"quoted-key-0123456789abcdef0123456789\"\n";
        File::put($this->root.'/shared/.env', $content);
        File::makeDirectory($this->root.'/shared/storage/app/erasures', 0700, true);
        File::put($this->root.'/shared/storage/app/erasures/ended-memberships.txt', "a list\n");
        $this->release('20270101-100000-aaaaaaa');

        [$code, $out] = $this->server('activate 20270101-100000-aaaaaaa');

        $this->assertSame(0, $code, $out);
        $this->assertSame($content, File::get($this->root.'/shared/.env'));
        $this->assertStringNotContainsString('Created the erasure key', $out);
    }

    public function test_an_empty_erasure_key_with_a_list_stops_before_anything_changes(): void
    {
        $content = "APP_ENV=staging\nAPP_KEY=base64:existing\nERN_ERASURE_KEY=\n";
        File::put($this->root.'/shared/.env', $content);
        File::makeDirectory($this->root.'/shared/storage/app/erasures', 0700, true);
        File::put($this->root.'/shared/storage/app/erasures/ended-memberships.txt', "ern-ended-memberships v1 abc\n");
        $this->release('20270101-100000-aaaaaaa');

        [$code, $out] = $this->server('activate 20270101-100000-aaaaaaa');

        $this->assertSame(1, $code);
        $this->assertStringContainsString("Put back ERN_ERASURE_KEY from the key holders' copy first. Nothing was changed.", $out);
        $log = implode("\n", $this->calls());
        $this->assertStringNotContainsString('down', $log);
        $this->assertStringNotContainsString('config:cache', $log);
        $this->assertNull($this->current());
        $this->assertSame($content, File::get($this->root.'/shared/.env'));
    }

    public function test_an_empty_list_file_does_not_stop_the_key_creation(): void
    {
        File::makeDirectory($this->root.'/shared/storage/app/erasures', 0700, true);
        File::put($this->root.'/shared/storage/app/erasures/ended-memberships.txt', '');
        $this->release('20270101-100000-aaaaaaa');

        [$code, $out] = $this->server('activate 20270101-100000-aaaaaaa');

        $this->assertSame(0, $code, $out);
        $this->assertCount(1, $this->erasureKeyLines());
        $this->assertMatchesRegularExpression('/^ERN_ERASURE_KEY=[0-9a-f]{64}$/', current($this->erasureKeyLines()));
    }

    public function test_creating_the_erasure_key_keeps_the_settings_file_permissions(): void
    {
        File::put($this->root.'/shared/.env', "APP_ENV=staging\nAPP_KEY=base64:existing\nERN_ERASURE_KEY=\n");
        chmod($this->root.'/shared/.env', 0600);
        $this->release('20270101-100000-aaaaaaa');

        [$code, $out] = $this->server('activate 20270101-100000-aaaaaaa');

        $this->assertSame(0, $code, $out);
        clearstatcache();
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->root.'/shared/.env')), -4));
    }

    public function test_an_erasure_key_shorter_than_32_characters_stops_before_anything_changes(): void
    {
        $content = "APP_ENV=staging\nAPP_KEY=base64:existing\nERN_ERASURE_KEY=short-secret-value\n";
        File::put($this->root.'/shared/.env', $content);
        $this->release('20270101-100000-aaaaaaa');

        [$code, $out] = $this->server('activate 20270101-100000-aaaaaaa');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('shorter than 32 characters', $out);
        $this->assertStringNotContainsString('short-secret-value', $out);
        $this->assertStringNotContainsString('down', implode("\n", $this->calls()));
        $this->assertNull($this->current());
        $this->assertSame($content, File::get($this->root.'/shared/.env'));
    }

    /** If an update of the framework changes this sentence, the script no longer recognizes a broken file and its value could be printed. */
    public function test_the_framework_still_says_the_sentence_the_script_looks_for(): void
    {
        $this->assertStringContainsString('environment file is invalid', (string) file_get_contents(base_path('vendor/laravel/framework/src/Illuminate/Foundation/Bootstrap/LoadEnvironmentVariables.php')));
        foreach (['KEY=two words', 'KEY="no end', 'KEY="a\\qb"'] as $line) {
            try {
                Dotenv::parse($line);
                $this->fail('Expected to be refused: '.$line);
            } catch (InvalidFileException) {
            }
        }
        $this->assertSame(['KEY' => 'a\\q$b"c'], Dotenv::parse("KEY='a\\q\$b\"c'"));
    }

    /** Puts these releases live one after the other. @param  list<string>  $names */
    private function live(array $names): void
    {
        File::put($this->root.'/shared/.env', "APP_ENV=staging\nAPP_KEY=base64:existing\n");
        foreach ($names as $name) {
            $this->release($name);
            [$code, $out] = $this->server('activate '.$name);
            $this->assertSame(0, $code, $out);
        }
    }

    /** R1-92: "Re-run failed jobs" on GitHub can send a package that was built before the one on the site. */
    public function test_an_older_package_is_refused_and_going_back_still_finds_the_last_good_version(): void
    {
        [$a, $b, $c, $d] = ['20270101-100000-aaaaaaa', '20270102-100000-bbbbbbb', '20270103-100000-ccccccc', '20270104-100000-ddddddd'];
        $this->live([$a, $c]);
        $this->release($b);
        File::delete($this->log);
        $env = File::get($this->root.'/shared/.env');

        [$code, $out] = $this->server('activate '.$b);

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('This package is not newer than the version on the site. Nothing was changed. Do not use "Re-run jobs": start a new upload with "Run workflow".', $out);
        $this->assertSame($c, $this->current());
        $this->assertSame('', $this->artisanLog(), 'No maintenance page, no backup, no change of the database.');
        $this->assertSame($env, File::get($this->root.'/shared/.env'));
        $this->assertFileDoesNotExist($this->root.'/releases/'.$b.'/.activated');

        $this->live([$d]);
        $this->assertDirectoryDoesNotExist($this->root.'/releases/'.$b, 'The next upload removes what was refused.');
        $this->server('rollback');
        $this->assertSame($c, $this->current());
        $this->server('rollback');
        $this->assertSame($a, $this->current());
    }

    public function test_the_package_that_is_on_the_site_is_refused_and_stays(): void
    {
        $this->live(['20270102-100000-bbbbbbb']);
        [$code, $out] = $this->server('activate 20270102-100000-bbbbbbb');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('This package is not newer than the version on the site.', $out);
        $this->assertFileExists($this->root.'/releases/20270102-100000-bbbbbbb/.activated');
        $this->assertSame('20270102-100000-bbbbbbb', $this->current());
    }

    public function test_after_going_back_every_newer_package_can_go_live(): void
    {
        [$a, $between, $c, $d] = ['20270101-100000-aaaaaaa', '20270102-100000-bbbbbbb', '20270103-100000-ccccccc', '20270104-100000-ddddddd'];
        $this->live([$a, $c]);
        $this->server('rollback');
        $this->assertSame($a, $this->current());

        $this->live([$between, $d]);

        $this->server('rollback');
        $this->assertSame($between, $this->current(), 'Not on C, which was left because it was broken.');
    }

    public function test_an_older_package_for_the_wrong_site_is_told_about_the_site_first(): void
    {
        $this->live(['20270102-100000-bbbbbbb']);
        File::put($this->root.'/shared/.env', "APP_ENV=production\nAPP_KEY=base64:existing\n");
        $this->release('20270101-100000-aaaaaaa');
        [$code, $out] = $this->server('activate 20270101-100000-aaaaaaa', ['ERN_TARGET' => 'staging']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('belongs to the live site', $out);
    }

    #[TestWith(['releases/an-old-copy'])]
    #[TestWith(['releases/20270101-100000-aaaaaaa'])] // gone from the server
    public function test_a_strange_current_link_does_not_block_an_upload(string $target): void
    {
        File::put($this->root.'/shared/.env', "APP_ENV=staging\nAPP_KEY=base64:existing\n");
        symlink($target, $this->root.'/current');
        $this->live(['20270102-100000-bbbbbbb']);
        $this->assertSame('20270102-100000-bbbbbbb', $this->current());
    }
}
