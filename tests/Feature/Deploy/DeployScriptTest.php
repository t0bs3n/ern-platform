<?php

namespace Tests\Feature\Deploy;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * R0-10: scripts/deploy.sh in dry-run mode. It prints what it would do and touches no server.
 * ssh-keyscan and ssh-keygen are stand-ins, so the fingerprint check runs too.
 */
class DeployScriptTest extends TestCase
{
    private const FINGERPRINT = 'SHA256:goodfingerprint';

    private string $bin;

    protected function setUp(): void
    {
        parent::setUp();
        if (! is_executable('/bin/bash')) {
            $this->markTestSkipped('bash is needed.');
        }
        $this->bin = sys_get_temp_dir().'/ern-deploy-bin-'.bin2hex(random_bytes(4));
        File::makeDirectory($this->bin);
        // The server offers two keys: its real one and, as an attacker in the middle could, a foreign one.
        File::put($this->bin.'/ssh-keyscan', "#!/usr/bin/env bash\n[ -n \"\${STUB_SCAN_EMPTY:-}\" ] && exit 1\necho \"# comment\"\necho \"\${@: -1} ssh-ed25519 AAAAgood\"\necho \"\${@: -1} ssh-rsa AAAAforeign\"\n");
        // Gives the fingerprint of the key it reads: the stored one for the real key only.
        File::put($this->bin.'/ssh-keygen', "#!/usr/bin/env bash\nread -r line\ncase \"\$line\" in *AAAAgood*) echo \"256 \${STUB_FP} host (ED25519)\";; *) echo \"3072 SHA256:foreign host (RSA)\";; esac\n");
        // A login with nothing ("PreferredAuthentications=none") only records the offered key, unless the
        // server is set to stay silent. Every other call would be a real connection.
        File::put($this->bin.'/ssh', <<<'BASH'
            #!/usr/bin/env bash
            case " $* " in
              *PreferredAuthentications=none*)
                echo "probe: $*" >> "$STUB_LOG"
                [ -n "${STUB_PROBE_SILENT:-}" ] && exit 255
                key="ssh-rsa AAAAforeign"; case " $* " in *HostKeyAlgorithms=ssh-ed25519*) key="ssh-ed25519 AAAAgood";; esac
                for arg in "$@"; do case "$arg" in UserKnownHostsFile=*) echo "host $key" > "${arg#UserKnownHostsFile=}";; esac; done
                exit 255;;
            esac
            echo 'REAL SSH WAS CALLED'; exit 99
            BASH);
        foreach (['ssh-keyscan', 'ssh-keygen', 'ssh'] as $tool) {
            chmod($this->bin.'/'.$tool, 0755);
        }
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->bin);
        parent::tearDown();
    }

    /** @return array{0: int, 1: string} */
    private function deploy(string $args, array $env = [], string $stdin = ''): array
    {
        $vars = $env + [
            'PATH' => $this->bin.':'.getenv('PATH'),
            'SSH_HOST' => 'secret-host.example', 'SSH_USER' => 'secret-user',
            'SSH_PRIVATE_KEY' => 'SECRET-KEY-DO-NOT-PRINT', 'SSH_HOST_FINGERPRINT' => self::FINGERPRINT,
            'DEPLOY_PATH' => '/www/secret path/ern-next', 'STUB_FP' => self::FINGERPRINT,
            'GITHUB_SHA' => 'abcdef1234567890', 'RUNNER_TEMP' => sys_get_temp_dir(), 'STUB_LOG' => $this->bin.'/log',
        ];
        $vars = array_filter($vars, fn ($v) => $v !== null);
        $process = proc_open(['bash', base_path('scripts/deploy.sh'), ...explode(' ', $args)],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, base_path(), $vars);
        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), $out];
    }

    public function test_a_dry_run_upload_lists_the_steps_in_order_and_touches_no_server(): void
    {
        [$code, $out] = $this->deploy('--dry-run upload staging');

        $this->assertSame(0, $code, $out);
        $this->assertStringNotContainsString('REAL SSH WAS CALLED', $out);
        $steps = ['composer install --no-dev', 'write VERSION', 'tar czf -', 'server.sh activate', 'answers as expected'];
        $positions = array_map(fn ($step) => strpos($out, $step), $steps);
        $this->assertNotContains(false, $positions, $out);
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, 'The steps run in this order: '.implode(', ', $steps));
        $this->assertMatchesRegularExpression('/releases\/\d{8}-\d{6}-abcdef1/', $out);
        $this->assertStringContainsString('ERN_TARGET=staging', $out);
    }

    public function test_a_dry_run_never_prints_a_secret(): void
    {
        foreach (['--dry-run upload staging', '--dry-run upload live', '--dry-run rollback live'] as $args) {
            [, $out] = $this->deploy($args);
            foreach (['SECRET-KEY-DO-NOT-PRINT', 'secret-host', 'secret-user', 'secret path', 'secret\\ path'] as $secret) {
                $this->assertStringNotContainsString($secret, $out, $args);
            }
        }
    }

    public function test_the_package_holds_only_what_the_site_needs(): void
    {
        [, $out] = $this->deploy('--dry-run upload staging');
        preg_match('/tar czf - (.*?) \|/', $out, $match);
        $package = explode(' ', $match[1]);

        $this->assertContains('vendor', $package);
        $this->assertContains('public', $package);
        $this->assertContains('.htaccess', $package);
        foreach (['.env', 'tests', 'docs', '.github', '.claude', 'node_modules', 'database.sqlite'] as $never) {
            $this->assertNotContains($never, $package);
        }
    }

    public function test_every_tracked_part_of_the_site_is_uploaded_or_deliberately_left_out(): void
    {
        [, $out] = $this->deploy('--dry-run upload staging');
        preg_match('/tar czf - (.*?) \|/', $out, $match);
        $package = explode(' ', $match[1]);
        $neverUploaded = ['tests', 'docs', '.github', '.claude', 'phpunit.xml', 'README.md', 'CLAUDE.md',
            '.env.example', '.env.staging.example', '.editorconfig', '.gitattributes', '.gitignore'];

        exec('git -C '.escapeshellarg(base_path()).' ls-files', $tracked);
        $this->assertNotEmpty($tracked, 'git ls-files must list the repository.');
        $top = array_values(array_unique(array_map(fn ($path) => explode('/', $path)[0], $tracked)));

        foreach ($top as $entry) {
            $this->assertTrue(in_array($entry, $package, true) || in_array($entry, $neverUploaded, true),
                "$entry is in the repository but neither uploaded nor on the list of what stays behind.");
        }
        $this->assertContains('lang', $package);
    }

    public function test_the_server_key_is_checked_strictly(): void
    {
        $script = File::get(base_path('scripts/deploy.sh'));

        $this->assertStringContainsString('StrictHostKeyChecking=yes', $script);
        $this->assertStringContainsString('BatchMode=yes', $script);
        $this->assertStringNotContainsString('StrictHostKeyChecking=no', $script);
        $this->assertDoesNotMatchRegularExpression('/^\s*set -[a-zA-Z]*x/m', $script);
    }

    public function test_only_the_server_key_with_the_stored_fingerprint_is_trusted(): void
    {
        [$code, $out] = $this->deploy('--dry-run upload staging');

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('trusted server keys: 1', $out);
        $this->assertFileDoesNotExist($this->bin.'/log', 'No probe when ssh-keyscan answers.');
    }

    public function test_a_wrong_fingerprint_stops_before_anything_is_uploaded(): void
    {
        [$code, $out] = $this->deploy('--dry-run upload staging', ['STUB_FP' => 'SHA256:someoneelse']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('fingerprint does not match', $out);
        $this->assertStringNotContainsString('tar czf', $out);
    }

    public function test_the_wrong_fingerprint_message_shows_what_the_server_offered(): void
    {
        [$code, $out] = $this->deploy('--dry-run upload staging', ['STUB_FP' => 'SHA256:someoneelse']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('SHA256:someoneelse', $out);
        $this->assertStringContainsString('SHA256:foreign', $out);
    }

    public function test_spaces_and_the_key_type_around_the_stored_fingerprint_are_ignored(): void
    {
        [$code, $out] = $this->deploy('--dry-run upload staging',
            ['SSH_HOST_FINGERPRINT' => '  ssh-ed25519 '.self::FINGERPRINT." \n"]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('trusted server keys: 1', $out);
    }

    public function test_a_stored_fingerprint_without_sha256_is_refused(): void
    {
        [$code, $out] = $this->deploy('--dry-run upload staging', ['SSH_HOST_FINGERPRINT' => 'goodfingerprint']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('must contain the part that starts with SHA256:', $out);
    }

    public function test_a_server_that_ignores_keyscan_is_checked_by_a_login_with_nothing(): void
    {
        [$code, $out] = $this->deploy('--dry-run upload staging', ['STUB_SCAN_EMPTY' => '1']);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('trusted server keys: 1', $out);
        $this->assertStringNotContainsString('REAL SSH WAS CALLED', $out);
        // The probe never uses the real user name.
        $log = File::get($this->bin.'/log');
        $this->assertSame(3, substr_count($log, 'probe: '), 'One probe per key type.');
        $this->assertStringContainsString('ern-fingerprint-probe@', $log);
        $this->assertStringContainsString('IdentityFile=/dev/null', $log);
        // The probe sends no key and not the real user name.
        $this->assertStringNotContainsString('secret-user', $log);
        $this->assertStringNotContainsString('/key', $log);
        $this->assertStringNotContainsString(' -i ', $log);
    }

    public function test_the_probe_also_refuses_a_wrong_fingerprint(): void
    {
        [$code, $out] = $this->deploy('--dry-run upload staging',
            ['STUB_SCAN_EMPTY' => '1', 'STUB_FP' => 'SHA256:someoneelse']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('fingerprint does not match', $out);
        $this->assertStringNotContainsString('tar czf', $out);
    }

    public function test_a_server_that_does_not_answer_at_all_is_named(): void
    {
        [$code, $out] = $this->deploy('--dry-run upload staging', ['STUB_SCAN_EMPTY' => '1', 'STUB_PROBE_SILENT' => '1']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('did not answer the fingerprint request', $out);
    }

    public function test_a_missing_setting_is_named_and_stops(): void
    {
        [$code, $out] = $this->deploy('--dry-run upload staging', ['SSH_PRIVATE_KEY' => '']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('The secret SSH_PRIVATE_KEY is missing', $out);
    }

    public function test_the_target_must_be_staging_or_live(): void
    {
        [$code, $out] = $this->deploy('--dry-run upload production');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('staging or live', $out);
    }

    public function test_the_first_admin_address_travels_on_stdin_only_and_is_never_printed(): void
    {
        [$code, $out] = $this->deploy('--dry-run create-admin staging', [], "first.admin@example.test\n");

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('ern:create-admin  (address on stdin)', $out);
        $this->assertStringNotContainsString('first.admin', $out);

        [$code, $out] = $this->deploy('--dry-run create-admin live', [], "first.admin@example.test\n");
        $this->assertSame(1, $code);
        $this->assertStringContainsString('on staging only', $out);

        [$code, $out] = $this->deploy('--dry-run create-admin staging');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('No e-mail address was given', $out);
    }

    public function test_reset_two_factor_dry_run_shows_a_placeholder_and_never_the_address(): void
    {
        foreach (['staging', 'live'] as $target) {
            [$code, $out] = $this->deploy('--dry-run reset-two-factor '.$target, [], "lost.admin@example.test\n");

            $this->assertSame(0, $code, $out);
            $this->assertStringContainsString('ern:reset-two-factor  (address on stdin)', $out);
            $this->assertStringNotContainsString('lost.admin', $out);
        }
    }

    public function test_reset_two_factor_stops_without_an_address(): void
    {
        [$code, $out] = $this->deploy('--dry-run reset-two-factor staging');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('No e-mail address was given', $out);
    }

    public function test_a_restore_names_only_real_backup_files_and_forces_only_on_live(): void
    {
        [$code, $out] = $this->deploy('--dry-run restore staging db-2027-01-31-030000.sql.gz');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('ern:restore-backup db-2027-01-31-030000.sql.gz --no-interaction', $out);
        $this->assertStringNotContainsString('--force', $out);

        [, $out] = $this->deploy('--dry-run restore live latest');
        $this->assertStringContainsString('ern:restore-backup latest --no-interaction --force', $out);

        foreach (['../../.env', 'db-x.sql.gz;rm', 'latest --force'] as $bad) {
            [$code, $out] = $this->deploy('--dry-run restore staging '.str_replace(' ', '_', $bad));
            $this->assertSame(1, $code, $bad);
            $this->assertStringContainsString('Name a backup like', $out);
        }
    }

    public function test_going_back_uses_the_script_of_the_current_release(): void
    {
        [$code, $out] = $this->deploy('--dry-run rollback live');

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('ERN_TARGET=live', $out);
        $this->assertStringContainsString('current/scripts/server.sh rollback', $out);
    }
}
