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
            if [ -n "${STUB_SSH_OK:-}" ]; then
              echo "ssh-ok: $*" >> "$STUB_LOG"
              case "$*" in *"mkdir -p"*) [ -n "${STUB_SSH_EXISTS:-}" ] && exit 17; cat > "$STUB_STDIN";; *) cat > /dev/null;; esac
              exit "${STUB_SSH_ANSWER:-0}"
            fi
            echo 'REAL SSH WAS CALLED'; exit 99
            BASH);
        // Answers like a main domain: STUB_CURL_NOFOLLOW without -L, STUB_CURL_FOLLOW with -L.
        File::put($this->bin.'/curl', <<<'BASH'
            #!/usr/bin/env bash
            echo "curl: $*" >> "$STUB_LOG"
            case "$*" in *https://site.example*) printf '%s' "${STUB_CURL_SITE:-401}"; exit 0;; esac
            case " $* " in *" -L "*) printf '%s' "${STUB_CURL_FOLLOW:-404}";; *) printf '%s' "${STUB_CURL_NOFOLLOW:-404}";; esac
            BASH);
        foreach (['ssh-keyscan', 'ssh-keygen', 'ssh', 'curl'] as $tool) {
            chmod($this->bin.'/'.$tool, 0755);
        }
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->bin);
        parent::tearDown();
    }

    /** @return array{0: int, 1: string} */
    private function deploy(string $args, array $env = [], string $stdin = '', ?string $cwd = null): array
    {
        $vars = $env + [
            'PATH' => $this->bin.':'.getenv('PATH'),
            'SSH_HOST' => 'secret-host.example', 'SSH_USER' => 'secret-user',
            'SSH_PRIVATE_KEY' => 'SECRET-KEY-DO-NOT-PRINT', 'SSH_HOST_FINGERPRINT' => self::FINGERPRINT,
            'DEPLOY_PATH' => '/www/secret path/ern-next', 'STUB_FP' => self::FINGERPRINT, 'SITE_URL' => 'https://site.example',
            'GITHUB_SHA' => 'abcdef1234567890', 'RUNNER_TEMP' => sys_get_temp_dir(), 'STUB_LOG' => $this->bin.'/log', 'STUB_STDIN' => $this->bin.'/stdin',
        ];
        $vars = array_filter($vars, fn ($v) => $v !== null);
        $process = proc_open(['bash', base_path('scripts/deploy.sh'), ...explode(' ', $args)],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $cwd ?? base_path(), $vars);
        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), $out];
    }

    /** A folder like the one the build makes: a release name and a small tarball. */
    private function packageDir(string $release = '20261207-120000-abcdef1', bool $tarball = true): string
    {
        $dir = $this->bin.'/package-'.bin2hex(random_bytes(3));
        File::makeDirectory($dir);
        File::put($dir.'/release', $release."\n");
        if ($tarball) {
            File::put($dir.'/release.tar.gz', 'not really a tarball');
        }

        return $dir;
    }

    private function emptyOutDir(): string
    {
        return $this->bin.'/out-'.bin2hex(random_bytes(3));
    }

    public function test_a_dry_run_build_lists_the_steps_in_order_and_touches_no_server(): void
    {
        $dir = $this->emptyOutDir();
        [$code, $out] = $this->deploy('--dry-run build '.$dir, ['SSH_PRIVATE_KEY' => null]);

        $this->assertSame(0, $code, $out);
        $this->assertStringNotContainsString('REAL SSH WAS CALLED', $out);
        $steps = ['composer install --no-dev', 'write VERSION', 'tar czf '.$dir.'/release.tar.gz', 'write '.$dir.'/release '];
        $positions = array_map(fn ($step) => strpos($out, $step), $steps);
        $this->assertNotContains(false, $positions, $out);
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, 'The steps run in this order: '.implode(', ', $steps));
        $this->assertMatchesRegularExpression('/write VERSION \d{8}-\d{6}-abcdef1/', $out);
        $this->assertFileDoesNotExist($dir, 'A dry run writes nothing.');
    }

    public function test_a_dry_run_upload_lists_the_steps_in_order_touches_no_server_and_runs_no_composer(): void
    {
        $dir = $this->packageDir();
        [$code, $out] = $this->deploy('--dry-run upload staging '.$dir);

        $this->assertSame(0, $code, $out);
        $this->assertStringNotContainsString('REAL SSH WAS CALLED', $out);
        $this->assertStringNotContainsString('composer', $out);
        $this->assertStringNotContainsString('tar czf', $out);
        $steps = ['send release.tar.gz', 'server.sh activate', 'answers as expected'];
        $positions = array_map(fn ($step) => strpos($out, $step), $steps);
        $this->assertNotContains(false, $positions, $out);
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, 'The steps run in this order: '.implode(', ', $steps));
        $this->assertStringContainsString('releases/20261207-120000-abcdef1', $out);
        $this->assertStringContainsString('ERN_TARGET=staging', $out);
    }

    public function test_the_build_refuses_when_the_server_key_is_present(): void
    {
        [$code, $out] = $this->deploy('--dry-run build '.$this->emptyOutDir());

        $this->assertSame(1, $code);
        $this->assertStringContainsString('STOPPED: The package is built without the server key', $out);
        $this->assertStringNotContainsString('SECRET-KEY-DO-NOT-PRINT', $out);
        $this->assertStringNotContainsString('composer', $out);
    }

    public function test_the_build_needs_no_server_settings(): void
    {
        $none = array_fill_keys(['SSH_HOST', 'SSH_USER', 'SSH_PRIVATE_KEY', 'SSH_HOST_FINGERPRINT', 'DEPLOY_PATH'], null);
        [$code, $out] = $this->deploy('--dry-run build '.$this->emptyOutDir(), $none);

        $this->assertSame(0, $code, $out);
        $this->assertFileDoesNotExist($this->bin.'/log', 'The build never looks at the server.');
    }

    public function test_the_build_wants_an_empty_folder(): void
    {
        $none = ['SSH_PRIVATE_KEY' => null];
        [$code, $out] = $this->deploy('--dry-run build '.$this->packageDir(), $none);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Name an empty folder for the package.', $out);

        [$code, $out] = $this->deploy('--dry-run build', $none);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Name an empty folder for the package.', $out);
    }

    public function test_an_upload_refuses_a_package_of_another_commit_or_a_strange_name_or_a_missing_tarball(): void
    {
        $bad = [
            $this->packageDir('20261207-120000-1234567'),
            $this->packageDir('20261207-120000-abcdef1;rm'),
            $this->packageDir('20261207-120000-abcdef1 x'),
            $this->packageDir('../../etc-abcdef1'),
            $this->packageDir(''),
        ];
        foreach ($bad as $dir) {
            [$code, $out] = $this->deploy('--dry-run upload staging '.$dir);
            $this->assertSame(1, $code, $out);
            $this->assertStringContainsString('STOPPED: The package does not belong to this commit', $out);
            $this->assertStringNotContainsString('ssh <server>', $out);
            $this->assertStringNotContainsString('send release.tar.gz', $out);
        }

        [$code, $out] = $this->deploy('--dry-run upload staging '.$this->packageDir('20261207-120000-abcdef1', false));
        $this->assertSame(1, $code);
        $this->assertStringContainsString('STOPPED: The package from the build step is missing', $out);
        $this->assertStringNotContainsString('ssh <server>', $out);

        [$code, $out] = $this->deploy('--dry-run upload staging');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Name the folder with the built package.', $out);
    }

    public function test_a_real_upload_sends_the_tarball_and_never_runs_composer(): void
    {
        $dir = $this->packageDir();
        [$code, $out] = $this->deploy('upload staging '.$dir, ['STUB_SSH_OK' => '1', 'MAIN_DOMAIN_PROBE_URL' => null]);

        $this->assertSame(0, $code, $out);
        $log = File::get($this->bin.'/log');
        $this->assertStringContainsString('mkdir -p', $log);
        $this->assertStringContainsString('releases/20261207-120000-abcdef1', $log);
        $this->assertStringContainsString('server.sh activate 20261207-120000-abcdef1', $log);
        // The server receives exactly the tarball of the build.
        $this->assertSame(File::get($dir.'/release.tar.gz'), File::get($this->bin.'/stdin'));
        $this->assertStringNotContainsString('composer', $out);
        $this->assertStringNotContainsString('composer', $log);
    }

    public function test_an_upload_never_unpacks_over_an_existing_release_folder(): void
    {
        $dir = $this->packageDir();
        [$code, $out] = $this->deploy('upload staging '.$dir, ['STUB_SSH_OK' => '1', 'STUB_SSH_EXISTS' => '1', 'MAIN_DOMAIN_PROBE_URL' => null]);

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('STOPPED: This package was sent already. Start a new upload.', $out);
        $log = File::get($this->bin.'/log');
        $this->assertStringContainsString('releases && { mkdir', $log);
        $this->assertStringNotContainsString('server.sh activate', $log, 'Nothing is switched.');
    }

    public function test_a_bad_package_stops_before_the_key_is_written_or_the_server_is_asked(): void
    {
        [$code, $out] = $this->deploy('upload staging '.$this->packageDir('20261207-120000-1234567'));

        $this->assertSame(1, $code);
        $this->assertStringContainsString('does not belong to this commit', $out);
        $this->assertFileDoesNotExist($this->bin.'/log');
        $this->assertStringNotContainsString('trusted server keys', $out);
    }

    public function test_a_real_build_makes_the_package_with_composer_and_no_server_key(): void
    {
        File::put($this->bin.'/composer', "#!/usr/bin/env bash\necho \"composer: \$*\" >> \"\$STUB_LOG\"\n");
        chmod($this->bin.'/composer', 0755);
        // A small stand-in work tree, so the real tree (vendor) is not packed in a test.
        $tree = $this->bin.'/tree';
        File::makeDirectory($tree);
        foreach (['app', 'bootstrap', 'config', 'database', 'lang', 'public', 'resources', 'routes', 'scripts', 'storage', 'vendor'] as $folder) {
            File::makeDirectory($tree.'/'.$folder);
            File::put($tree.'/'.$folder.'/x.txt', 'x');
        }
        foreach (['artisan', 'composer.json', 'composer.lock', '.htaccess'] as $file) {
            File::put($tree.'/'.$file, 'x');
        }
        File::put($tree.'/public/.user.ini', 'x'); // R4-38: hidden files in public/ ship with the package
        $out = $this->emptyOutDir();

        [$code, $text] = $this->deploy('build '.$out, ['SSH_PRIVATE_KEY' => null], '', $tree);

        $this->assertSame(0, $code, $text);
        $this->assertMatchesRegularExpression('/^Package \d{8}-\d{6}-abcdef1 built\.$/m', $text);
        $this->assertMatchesRegularExpression('/^\d{8}-\d{6}-abcdef1$/', trim(File::get($out.'/release')));
        $this->assertSame(trim(File::get($out.'/release')), trim(File::get($tree.'/VERSION')));
        $this->assertGreaterThan(0, filesize($out.'/release.tar.gz'));
        $this->assertContains('public/.user.ini', array_map('trim', explode("\n", (string) shell_exec('tar tzf '.escapeshellarg($out.'/release.tar.gz')))));
        $this->assertStringContainsString('composer: install --no-dev', File::get($this->bin.'/log'));
    }

    public function test_a_dry_run_never_prints_a_secret(): void
    {
        $dir = $this->packageDir();
        $none = ['SSH_PRIVATE_KEY' => null];
        foreach (['--dry-run upload staging '.$dir => [], '--dry-run upload live '.$dir => [], '--dry-run rollback live' => [],
            '--dry-run build '.$this->emptyOutDir() => $none] as $args => $env) {
            [, $out] = $this->deploy($args, $env);
            foreach (['SECRET-KEY-DO-NOT-PRINT', 'secret-host', 'secret-user', 'secret path', 'secret\\ path'] as $secret) {
                $this->assertStringNotContainsString($secret, $out, $args);
            }
        }
    }

    public function test_the_package_holds_only_what_the_site_needs(): void
    {
        [, $out] = $this->deploy('--dry-run build '.$this->emptyOutDir(), ['SSH_PRIVATE_KEY' => null]);
        preg_match('/tar czf \S+ (.*)$/m', $out, $match);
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
        [, $out] = $this->deploy('--dry-run build '.$this->emptyOutDir(), ['SSH_PRIVATE_KEY' => null]);
        preg_match('/tar czf \S+ (.*)$/m', $out, $match);
        $package = explode(' ', $match[1]);
        $neverUploaded = ['tests', 'docs', '.github', '.claude', 'phpunit.xml', 'README.md', 'CLAUDE.md',
            'tools', '.env.example', '.env.staging.example', '.editorconfig', '.gitattributes', '.gitignore'];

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
        [$code, $out] = $this->deploy('--dry-run upload staging '.$this->packageDir());

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('trusted server keys: 1', $out);
        $this->assertFileDoesNotExist($this->bin.'/log', 'No probe when ssh-keyscan answers.');
    }

    public function test_a_wrong_fingerprint_stops_before_anything_is_uploaded(): void
    {
        [$code, $out] = $this->deploy('--dry-run upload staging '.$this->packageDir(), ['STUB_FP' => 'SHA256:someoneelse']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('fingerprint does not match', $out);
        $this->assertStringNotContainsString('tar czf', $out);
    }

    public function test_the_wrong_fingerprint_message_shows_what_the_server_offered(): void
    {
        [$code, $out] = $this->deploy('--dry-run upload staging '.$this->packageDir(), ['STUB_FP' => 'SHA256:someoneelse']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('SHA256:someoneelse', $out);
        $this->assertStringContainsString('SHA256:foreign', $out);
    }

    public function test_spaces_and_the_key_type_around_the_stored_fingerprint_are_ignored(): void
    {
        [$code, $out] = $this->deploy('--dry-run upload staging '.$this->packageDir(),
            ['SSH_HOST_FINGERPRINT' => '  ssh-ed25519 '.self::FINGERPRINT." \n"]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('trusted server keys: 1', $out);
    }

    public function test_a_stored_fingerprint_without_sha256_is_refused(): void
    {
        [$code, $out] = $this->deploy('--dry-run upload staging '.$this->packageDir(), ['SSH_HOST_FINGERPRINT' => 'goodfingerprint']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('must contain the part that starts with SHA256:', $out);
    }

    public function test_a_server_that_ignores_keyscan_is_checked_by_a_login_with_nothing(): void
    {
        [$code, $out] = $this->deploy('--dry-run upload staging '.$this->packageDir(), ['STUB_SCAN_EMPTY' => '1']);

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
        [$code, $out] = $this->deploy('--dry-run upload staging '.$this->packageDir(),
            ['STUB_SCAN_EMPTY' => '1', 'STUB_FP' => 'SHA256:someoneelse']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('fingerprint does not match', $out);
        $this->assertStringNotContainsString('tar czf', $out);
    }

    public function test_a_server_that_does_not_answer_at_all_is_named(): void
    {
        [$code, $out] = $this->deploy('--dry-run upload staging '.$this->packageDir(), ['STUB_SCAN_EMPTY' => '1', 'STUB_PROBE_SILENT' => '1']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('did not answer the fingerprint request', $out);
    }

    public function test_a_missing_setting_is_named_and_stops(): void
    {
        [$code, $out] = $this->deploy('--dry-run upload staging '.$this->packageDir(), ['SSH_PRIVATE_KEY' => '']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('The secret SSH_PRIVATE_KEY is missing', $out);
    }

    public function test_the_target_must_be_staging_or_live(): void
    {
        [$code, $out] = $this->deploy('--dry-run upload production '.$this->packageDir());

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
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('ern:create-admin  (address on stdin)', $out);
        $this->assertStringNotContainsString('first.admin', $out);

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

    public function test_deploy_script_runs_the_member_import_on_live_only(): void
    {
        [$code, $out] = $this->deploy('--dry-run import-members staging trial');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Member imports run on the live site only.', $out);
        $this->assertStringNotContainsString('artisan', $out);

        [$code, $out] = $this->deploy('--dry-run import-members live trial');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('artisan ern:import-members --dry-run --no-interaction', $out);

        [$code, $out] = $this->deploy('--dry-run import-members live import');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('artisan ern:import-members --no-interaction', $out);
        $this->assertStringNotContainsString('--dry-run --no-interaction', $out);

        foreach (['25', '50', '100'] as $size) {
            [$code, $out] = $this->deploy('--dry-run import-members live invite-'.$size);
            $this->assertSame(0, $code, $out);
            $this->assertStringContainsString('artisan ern:invite-members --batch='.$size.' --no-interaction', $out);
        }

        foreach (['invite-500', 'invite-50;id', 'trial;id', 'IMPORT', ''] as $bad) {
            [$code, $out] = $this->deploy(trim('--dry-run import-members live '.$bad));
            $this->assertSame(1, $code, $bad);
            $this->assertStringContainsString('Name the step', $out);
        }
    }

    public function test_deploy_script_sets_kinds_on_live_only(): void
    {
        [$code, $out] = $this->deploy('--dry-run membership-kinds staging trial');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Kinds of membership are set on the live site only.', $out);
        $this->assertStringNotContainsString('artisan', $out);

        [$code, $out] = $this->deploy('--dry-run membership-kinds live trial');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('artisan ern:import-membership-kinds --dry-run --no-interaction', $out);

        [$code, $out] = $this->deploy('--dry-run membership-kinds live import');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('artisan ern:import-membership-kinds --no-interaction', $out);
        $this->assertStringNotContainsString('--dry-run --no-interaction', $out);

        foreach (['trial;id', 'IMPORT', 'invite-50', ''] as $bad) {
            [$code, $out] = $this->deploy(trim('--dry-run membership-kinds live '.$bad));
            $this->assertSame(1, $code, $bad);
            $this->assertStringContainsString('Name the step: trial or import.', $out);
        }
    }

    public function test_deploy_script_imports_abstracts_on_live_only(): void
    {
        [$code, $out] = $this->deploy('--dry-run import-abstracts staging trial ernc27');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Abstracts are imported on the live site only.', $out);
        $this->assertStringNotContainsString('artisan', $out);

        [$code, $out] = $this->deploy('--dry-run import-abstracts live trial ernc27');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('artisan ern:import-abstracts ernc27 --dry-run --no-interaction', $out);

        [$code, $out] = $this->deploy('--dry-run import-abstracts live import ernc27');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('artisan ern:import-abstracts ernc27 --no-interaction', $out);
        $this->assertStringNotContainsString('--dry-run --no-interaction', $out);
    }

    public function test_deploy_script_refuses_a_bad_abstract_import_step_or_short_name(): void
    {
        foreach (['trial;id', 'IMPORT', 'invite-50', ''] as $bad) {
            [$code, $out] = $this->deploy(trim('--dry-run import-abstracts live '.$bad.' ernc27'));
            $this->assertSame(1, $code, $bad);
            $this->assertStringContainsString('Name the step: trial or import.', $out);
        }
        foreach (['ERNC27', 'x', 'a;b', '', 'ernc27;id', str_repeat('a', 21)] as $bad) {
            [$code, $out] = $this->deploy('--dry-run import-abstracts live trial '.$bad);
            $this->assertSame(1, $code, $bad);
            $this->assertStringContainsString("Type the conference's short name in small letters, like ernc27.", $out);
            $this->assertStringNotContainsString('artisan', $out);
        }
        [$code, $out] = $this->deploy('--dry-run import-abstracts live trial');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('short name in small letters', $out);
    }

    public function test_deploy_script_imports_publications_on_staging_and_live(): void
    {
        foreach (['staging', 'live'] as $target) {
            [$code, $out] = $this->deploy('--dry-run import-publications '.$target.' trial');
            $this->assertSame(0, $code, $out);
            $this->assertStringContainsString('artisan ern:import-publications --dry-run --no-interaction', $out);

            [$code, $out] = $this->deploy('--dry-run import-publications '.$target.' import');
            $this->assertSame(0, $code, $out);
            $this->assertStringContainsString('artisan ern:import-publications --no-interaction', $out);
            $this->assertStringNotContainsString('--dry-run --no-interaction', $out);
        }
    }

    public function test_deploy_script_refuses_a_bad_publication_import_step(): void
    {
        foreach (['trial;id', 'IMPORT', 'invite-50', ''] as $bad) {
            [$code, $out] = $this->deploy(trim('--dry-run import-publications staging '.$bad));
            $this->assertSame(1, $code, $bad);
            $this->assertStringContainsString('Name the step: trial or import.', $out);
            $this->assertStringNotContainsString('artisan', $out);
        }
    }

    public function test_deploy_script_maps_every_literature_part_and_step_to_one_command(): void
    {
        foreach (['staging', 'live'] as $target) {
            foreach (['people', 'works', 'abstracts', 'links'] as $part) {
                foreach (['trial' => ' --dry-run', 'import' => ''] as $step => $flag) {
                    [$code, $out] = $this->deploy("--dry-run import-literature $target $part $step");
                    $this->assertSame(0, $code, $out);
                    $this->assertStringContainsString(" -d memory_limit=256M artisan ern:import-literature $part$flag --no-interaction\n", $out);
                    $this->assertSame(1, substr_count($out, 'artisan'));
                }
            }
        }
    }

    public function test_deploy_script_refuses_a_bad_literature_part_or_step(): void
    {
        foreach ([
            'people;id trial' => 'Name the part: people, works, abstracts or links.', 'WORKS import' => 'Name the part: people, works, abstracts or links.',
            'all import' => 'Name the part: people, works, abstracts or links.', '' => 'Name the part: people, works, abstracts or links.',
            'people trial;id' => 'Name the step: trial or import.', 'people IMPORT' => 'Name the step: trial or import.', 'people' => 'Name the step: trial or import.',
        ] as $bad => $words) {
            [$code, $out] = $this->deploy(trim('--dry-run import-literature staging '.$bad));
            $this->assertSame(1, $code, $bad);
            $this->assertStringContainsString($words, $out);
            $this->assertStringNotContainsString('artisan', $out);
        }
    }

    public function test_a_literature_import_that_breaks_off_says_so(): void
    {
        foreach ([['255', 1, true], ['137', 1, true], ['1', 1, false], ['0', 0, false]] as [$answer, $expected, $said]) {
            [$code, $out] = $this->deploy('import-literature staging works import', ['STUB_SSH_OK' => '1', 'STUB_SSH_ANSWER' => $answer]);
            $this->assertSame($expected, $code, $out);
            $this->assertSame($said, str_contains($out, 'STOPPED: The run broke off (answer '.$answer.')'), $out);
        }
    }

    public function test_deploy_script_maps_the_abstract_loading_steps(): void
    {
        foreach (['staging', 'live'] as $target) {
            [$code, $out] = $this->deploy('--dry-run load-abstracts '.$target.' trial');
            $this->assertSame(0, $code, $out);
            $this->assertStringContainsString('artisan ern:load-abstracts --dry-run --no-interaction', $out);

            [$code, $out] = $this->deploy('--dry-run load-abstracts '.$target.' first20');
            $this->assertSame(0, $code, $out);
            $this->assertStringContainsString('artisan ern:load-abstracts --limit=20 --no-interaction', $out);

            [$code, $out] = $this->deploy('--dry-run load-abstracts '.$target.' all');
            $this->assertSame(0, $code, $out);
            $this->assertStringContainsString('artisan ern:load-abstracts --no-interaction', $out);
            $this->assertStringNotContainsString('--dry-run --no-interaction', $out);
            $this->assertStringNotContainsString('--limit', $out);
        }
    }

    public function test_deploy_script_refuses_a_bad_abstract_loading_step(): void
    {
        foreach (['trial;id', 'ALL', 'import', ''] as $bad) {
            [$code, $out] = $this->deploy(trim('--dry-run load-abstracts staging '.$bad));
            $this->assertSame(1, $code, $bad);
            $this->assertStringContainsString('Name the step: trial, first20 or all.', $out);
            $this->assertStringNotContainsString('artisan', $out);
        }
    }

    public function test_the_example_data_goes_to_staging_only_with_three_fixed_steps(): void
    {
        foreach (['trial', 'load', 'remove'] as $step) {
            [$code, $out] = $this->deploy('--dry-run example-data staging '.$step);
            $this->assertSame(0, $code, $out);
            $this->assertStringContainsString('artisan ern:example-data '.$step.' --no-interaction', $out);

            [$code, $out] = $this->deploy('--dry-run example-data live '.$step);
            $this->assertSame(1, $code);
            $this->assertStringContainsString('The example data is for the staging site only.', $out);
            $this->assertStringNotContainsString('artisan', $out);
        }
        foreach (['trial;id', 'LOAD', 'import', ''] as $bad) {
            [$code, $out] = $this->deploy(trim('--dry-run example-data staging '.$bad));
            $this->assertSame(1, $code, $bad);
            $this->assertStringContainsString('Name the step: trial, load or remove.', $out);
            $this->assertStringNotContainsString('artisan', $out);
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

        foreach (['../../.env', 'db-x.sql.gz;rm', 'unsure-2027-01-31-030000.sql.gz', 'latest --force'] as $bad) {
            [$code, $out] = $this->deploy('--dry-run restore staging '.str_replace(' ', '_', $bad));
            $this->assertSame(1, $code, $bad);
            $this->assertStringContainsString('Name a backup like', $out);
        }
    }

    /** @return array{0: int, 1: string} A real run of the going-back action, whose last step is the checks. */
    private function checks(array $env): array
    {
        return $this->deploy('rollback staging', $env + ['STUB_SSH_OK' => '1', 'MAIN_DOMAIN_PROBE_URL' => 'https://main.example']);
    }

    public function test_a_main_domain_redirect_to_an_open_page_stops_the_script(): void
    {
        // Without following the redirect this looks like a 301; followed, it ends on an open page.
        [$code, $out] = $this->checks(['STUB_CURL_NOFOLLOW' => '301', 'STUB_CURL_FOLLOW' => '200']);

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('STOPPED: The new version is live, but ern-next/shared/.env can be opened through the main domain', $out);
        $this->assertStringNotContainsString('Checks passed.', $out);
    }

    public function test_the_main_domain_check_accepts_only_401_403_404(): void
    {
        foreach (['401', '403', '404'] as $answer) {
            [$code, $out] = $this->checks(['STUB_CURL_FOLLOW' => $answer]);
            $this->assertSame(0, $code, $answer.' '.$out);
            $this->assertStringContainsString('Checks passed.', $out);
        }
        foreach (['500', '000', '301', '302'] as $answer) {
            [$code, $out] = $this->checks(['STUB_CURL_FOLLOW' => $answer]);
            $this->assertSame(1, $code, $answer.' '.$out);
            $this->assertStringContainsString("got the answer $answer instead of 401, 403 or 404", $out);
            $this->assertStringNotContainsString('Checks passed.', $out);
        }
    }

    public function test_the_main_domain_check_probes_the_backups_folder_and_follows_redirects(): void
    {
        [$code, $out] = $this->checks(['STUB_CURL_FOLLOW' => '404']);

        $this->assertSame(0, $code, $out);
        $probes = array_values(array_filter(explode("\n", File::get($this->bin.'/log')), fn ($line) => str_starts_with($line, 'curl: ') && ! str_contains($line, 'https://site.example')));
        $this->assertCount(6, $probes);
        $this->assertStringContainsString('shared/storage/app/backups/', implode("\n", $probes));
        foreach ($probes as $probe) {
            $this->assertStringContainsString(' -L ', $probe);
            $this->assertStringContainsString('--max-redirs 5', $probe);
        }
    }

    public function test_the_script_runs_composer_only_in_the_build(): void
    {
        $script = File::get(base_path('scripts/deploy.sh'));
        $before = substr($script, 0, strpos($script, 'if [ "$ACTION" = build ]'));

        $this->assertStringContainsString('composer install', $before);
        $this->assertStringNotContainsString('composer install', substr($script, strlen($before)));
        // The build leaves before the settings, the key file and the fingerprint check.
        $this->assertLessThan(strpos($script, 'SSH_PRIVATE_KEY" > "$WORK/key"'), strlen($before));
    }

    public function test_going_back_uses_the_script_of_the_current_release(): void
    {
        [$code, $out] = $this->deploy('--dry-run rollback live');

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('ERN_TARGET=live', $out);
        $this->assertStringContainsString('current/scripts/server.sh rollback', $out);
    }

    public function test_without_the_address_of_the_site_nothing_is_uploaded_or_switched(): void
    {
        foreach (['--dry-run upload staging '.$this->packageDir(), 'rollback staging', '--dry-run rollback live'] as $args) {
            [$code, $out] = $this->deploy($args, ['STUB_SSH_OK' => '1', 'SITE_URL' => '']);
            $this->assertSame(1, $code, $args.' '.$out);
            $this->assertStringContainsString('SITE_URL is missing in the GitHub environment', $out);
            $this->assertStringNotContainsString('Checks passed.', $out);
        }
        $this->assertStringNotContainsString('ssh-ok:', File::exists($this->bin.'/log') ? File::get($this->bin.'/log') : '');

        // The other actions do not look at the site.
        [$code, $out] = $this->deploy('--dry-run import-publications staging trial', ['SITE_URL' => '']);
        $this->assertSame(0, $code, $out);
    }

    public function test_a_wrong_answer_of_the_site_is_never_a_pass(): void
    {
        [$code, $out] = $this->checks(['STUB_CURL_SITE' => '200']);

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('staging answered 200 without the directory password instead of 401', $out);
        $this->assertStringNotContainsString('Checks passed.', $out);
    }

    /** R1-86: every command in the folder of the site first looks whose folder it is, and the check itself works in a real shell. */
    public function test_every_command_on_the_server_first_looks_at_the_right_site(): void
    {
        $script = File::get(base_path('scripts/deploy.sh'));
        $this->assertGreaterThan(5, preg_match_all('/cd \$Q_PATH\/current && (?!php)(?<next>\S{0,12})/', $script, $found));
        foreach ($found['next'] as $next) {
            $this->assertStringStartsWith('$RIGHT_SITE', $next);
        }

        $this->assertSame(1, preg_match('/^    RIGHT_SITE="(.*)"$/m', $script, $m));
        $folder = sys_get_temp_dir().'/ern-right-'.bin2hex(random_bytes(4));
        File::makeDirectory($folder);
        try {
            foreach (['staging' => [0, 'ran'], 'production' => [1, 'STOPPED']] as $env => [$expected, $word]) {
                File::put($folder.'/.env', "APP_ENV=$env\n");
                $out = [];
                exec('bash -c '.escapeshellarg('cd '.$folder.' && '.$m[1].'echo ran').' 2>&1', $out, $code);
                $this->assertSame($expected, $code, implode($out));
                $this->assertStringContainsString($word, implode($out));
            }
        } finally {
            File::deleteDirectory($folder);
        }
    }
}
