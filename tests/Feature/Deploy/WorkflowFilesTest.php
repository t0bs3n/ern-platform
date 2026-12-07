<?php

namespace Tests\Feature\Deploy;

use Illuminate\Support\Facades\File;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * R0-10: the GitHub workflow files are valid, are started by hand only, and never put a
 * secret or a typed-in value straight into a command (where it could reach the log).
 * R1-24: every outside action is pinned to a commit, and the jobs that hold the server key
 * run only GitHub's own actions on a named runner image.
 */
class WorkflowFilesTest extends TestCase
{
    private const MANUAL = ['deploy-staging', 'deploy-live', 'rollback', 'create-admin', 'reset-two-factor', 'restore'];

    private const PINNED = '/^[A-Za-z0-9-]+\/[A-Za-z0-9._-]+(\/[A-Za-z0-9._\/-]+)?@[0-9a-f]{40}$/';

    private const LOCAL = '/^\.\/\.github\/workflows\/[a-z0-9-]+\.yml$/';

    /** @return list<array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, mixed>}> file, job id, job, step */
    private function steps(): array
    {
        $all = [];
        foreach ($this->names() as $name) {
            foreach ($this->workflow($name)['jobs'] as $id => $job) {
                foreach ($job['steps'] ?? [] as $step) {
                    $all[] = [$name, $id, $job, $step];
                }
            }
        }

        return $all;
    }

    /** @param array<string, mixed> $job */
    private function holdsTheServerKey(array $job): bool
    {
        // An environment, or a secret anywhere in the job (job env, step env, step with).
        return isset($job['environment']) || str_contains(json_encode($job), 'secrets.');
    }

    /** @return array<string, mixed> */
    private function workflow(string $name): array
    {
        return Yaml::parseFile(base_path('.github/workflows/'.$name.'.yml'));
    }

    /** @return list<string> */
    private function names(): array
    {
        return array_map(fn ($f) => $f->getFilenameWithoutExtension(), File::files(base_path('.github/workflows')));
    }

    public function test_every_workflow_file_is_valid_and_has_jobs(): void
    {
        foreach ($this->names() as $name) {
            $workflow = $this->workflow($name);
            $this->assertNotEmpty($workflow['name'] ?? null, $name);
            $this->assertNotEmpty($workflow['jobs'] ?? null, $name);
            $this->assertArrayHasKey('on', $workflow, $name);
        }
        foreach (self::MANUAL as $name) {
            $this->assertContains($name, $this->names());
        }
    }

    public function test_uploads_and_going_back_are_started_by_hand_only(): void
    {
        foreach (self::MANUAL as $name) {
            $this->assertSame(['workflow_dispatch'], array_keys($this->workflow($name)['on']), $name);
            $this->assertSame(['contents' => 'read'], $this->workflow($name)['permissions'], $name);
        }
    }

    public function test_uploads_run_the_full_check_first_and_come_from_main(): void
    {
        foreach (['deploy-staging', 'deploy-live'] as $name) {
            $jobs = $this->workflow($name)['jobs'];
            $this->assertSame('./.github/workflows/check.yml', $jobs['check']['uses'], $name);
            $this->assertSame('check', $jobs['deploy']['needs'], $name);
            // The upload sends exactly the commit the check tested, not whatever main is a minute later.
            $checkout = collect($jobs['deploy']['steps'])->first(fn ($step) => str_starts_with($step['uses'] ?? '', 'actions/checkout@'));
            $this->assertSame(['persist-credentials' => false], $checkout['with'], $name);
            $this->assertStringContainsString('refs/heads/main', $jobs['guard']['steps'][0]['run'], $name);
        }
        $this->assertArrayHasKey('workflow_call', $this->workflow('check')['on']);
    }

    public function test_every_workflow_that_reaches_a_server_runs_from_main_only(): void
    {
        foreach (self::MANUAL as $name) {
            $jobs = $this->workflow($name)['jobs'];
            $guard = implode("\n", array_column($jobs['guard']['steps'] ?? [], 'run'));
            $this->assertStringContainsString('[ "$REF" = "refs/heads/main" ]', $guard, $name);
            foreach ($jobs as $id => $job) {
                if (isset($job['environment'])) {
                    $needs = (array) ($job['needs'] ?? []);
                    $this->assertTrue(in_array('guard', $needs, true) || in_array('check', $needs, true), $name.': '.$id.' must wait for the guard');
                }
            }
        }
    }

    public function test_the_live_upload_needs_the_word_live_and_the_protected_environment(): void
    {
        $live = $this->workflow('deploy-live');

        $this->assertTrue($live['on']['workflow_dispatch']['inputs']['confirm']['required']);
        $this->assertSame('live', $live['jobs']['deploy']['environment']);
        $this->assertStringContainsString('[ "$CONFIRM" = "live" ]', $live['jobs']['guard']['steps'][0]['run']);
        $this->assertStringContainsString('upload live', end($live['jobs']['deploy']['steps'])['run']);
        $this->assertSame('staging', $this->workflow('deploy-staging')['jobs']['deploy']['environment']);
    }

    public function test_going_back_on_live_needs_the_word_live(): void
    {
        $rollback = $this->workflow('rollback');

        $this->assertSame(['staging', 'live'], $rollback['on']['workflow_dispatch']['inputs']['target']['options']);
        $this->assertStringContainsString('[ "$CONFIRM" != "live" ]', $rollback['jobs']['guard']['steps'][0]['run']);
        $this->assertSame('guard', $rollback['jobs']['rollback']['needs']);
    }

    public function test_no_secret_or_typed_in_value_is_written_into_a_command(): void
    {
        foreach ($this->names() as $name) {
            foreach ($this->workflow($name)['jobs'] as $jobName => $job) {
                foreach ($job['steps'] ?? [] as $step) {
                    $run = $step['run'] ?? '';
                    $this->assertDoesNotMatchRegularExpression('/\$\{\{\s*(secrets|inputs|github\.event)\./', $run, "$name / $jobName / ".($step['name'] ?? ''));
                }
            }
        }
    }

    public function test_the_first_admin_address_is_masked_and_only_piped_to_the_script(): void
    {
        $workflow = $this->workflow('create-admin');
        $step = end($workflow['jobs']['create']['steps']);

        $this->assertSame('staging', $workflow['jobs']['create']['environment']);
        $this->assertArrayNotHasKey('EMAIL', $step['env']);
        $this->assertStringContainsString('jq -r', $step['run']);
        $this->assertStringContainsString('::add-mask::$raw', $step['run']);
        $this->assertStringContainsString('::add-mask::$email', $step['run']);
        // Masked in the form the platform stores, so an error that repeats it is hidden too.
        $this->assertLessThan(strpos($step['run'], '::add-mask::$email'), strpos($step['run'], "tr '[:upper:]' '[:lower:]'"));
        $this->assertStringContainsString('| bash scripts/deploy.sh create-admin staging', $step['run']);
        $this->assertSame('deploy-staging', $workflow['concurrency']['group']);
    }

    public function test_the_two_factor_reset_address_is_masked_and_only_piped_to_the_script(): void
    {
        $workflow = $this->workflow('reset-two-factor');
        $step = end($workflow['jobs']['reset']['steps']);
        $run = $step['run'];

        $this->assertArrayNotHasKey('EMAIL', $step['env']);
        $this->assertStringContainsString('jq -r', $run);
        // A value with a line break is refused before anything is masked: a mask covers one line only.
        $this->assertStringContainsString('*$\'\n\'*|*$\'\r\'*) echo "Type the address on one line."; exit 1', $run);
        $this->assertLessThan(strpos($run, '::add-mask::$raw'), strpos($run, 'Type the address on one line.'));
        $this->assertStringContainsString('::add-mask::$raw', $run);
        $this->assertStringContainsString('::add-mask::$email', $run);
        // Masked in the form the platform stores, so an error that repeats it is hidden too.
        $this->assertLessThan(strpos($run, '::add-mask::$email'), strpos($run, "tr '[:upper:]' '[:lower:]'"));
        $this->assertStringContainsString('| bash scripts/deploy.sh reset-two-factor "$TARGET"', $run);
        $this->assertSame('deploy-${{ inputs.target }}', $workflow['concurrency']['group']);
    }

    public function test_a_two_factor_reset_on_live_needs_the_word_live(): void
    {
        $reset = $this->workflow('reset-two-factor');

        $this->assertSame(['staging', 'live'], $reset['on']['workflow_dispatch']['inputs']['target']['options']);
        $this->assertStringContainsString('[ "$CONFIRM" != "live" ]', $reset['jobs']['guard']['steps'][0]['run']);
        $this->assertSame('guard', $reset['jobs']['reset']['needs']);
        $this->assertSame('${{ inputs.target }}', $reset['jobs']['reset']['environment']);
    }

    public function test_a_restore_on_live_needs_the_word_live(): void
    {
        $restore = $this->workflow('restore');

        $this->assertSame(['staging', 'live'], $restore['on']['workflow_dispatch']['inputs']['target']['options']);
        $this->assertStringContainsString('[ "$CONFIRM" != "live" ]', $restore['jobs']['guard']['steps'][0]['run']);
        $this->assertSame('guard', $restore['jobs']['restore']['needs']);
        $this->assertSame('${{ inputs.target }}', $restore['jobs']['restore']['environment']);
    }

    public function test_an_upload_never_runs_twice_at_once(): void
    {
        foreach (self::MANUAL as $name) {
            $this->assertFalse($this->workflow($name)['concurrency']['cancel-in-progress'], $name);
        }
    }

    public function test_the_pin_pattern_refuses_tags_short_hashes_and_docker(): void
    {
        $this->assertMatchesRegularExpression(self::PINNED, 'actions/checkout@11d5960a326750d5838078e36cf38b85af677262');
        foreach (['actions/checkout@v4', 'actions/checkout@11d5960a326750d5838078e36cf38b85af67726', 'docker://alpine:3', './local-action'] as $bad) {
            $this->assertDoesNotMatchRegularExpression(self::PINNED, $bad);
        }
    }

    public function test_every_step_action_is_pinned_to_a_full_commit_hash(): void
    {
        $count = 0;
        foreach ($this->steps() as [$name, $id, , $step]) {
            if (isset($step['uses'])) {
                $this->assertMatchesRegularExpression(self::PINNED, $step['uses'], "$name / $id");
                $count++;
            }
        }
        $this->assertGreaterThan(5, $count);
    }

    public function test_every_pinned_action_names_its_version_in_a_comment(): void
    {
        foreach ($this->names() as $name) {
            foreach (file(base_path('.github/workflows/'.$name.'.yml')) as $line) {
                if (preg_match('/uses:\s*\S+@[0-9a-f]{40}/', $line)) {
                    $this->assertMatchesRegularExpression('/@[0-9a-f]{40}\s+#\s*v?\d+\.\d+\.\d+\s*$/', $line, $name);
                }
            }
        }
    }

    public function test_only_the_local_check_workflow_is_called_as_a_job(): void
    {
        foreach ($this->names() as $name) {
            foreach ($this->workflow($name)['jobs'] as $id => $job) {
                if (isset($job['uses'])) {
                    $this->assertMatchesRegularExpression(self::LOCAL, $job['uses'], "$name / $id");
                    $this->assertSame('./.github/workflows/check.yml', $job['uses'], "$name / $id");
                }
            }
        }
    }

    public function test_no_checkout_keeps_the_token(): void
    {
        $count = 0;
        foreach ($this->steps() as [$name, $id, , $step]) {
            if (str_starts_with($step['uses'] ?? '', 'actions/checkout@')) {
                $this->assertFalse($step['with']['persist-credentials'] ?? null, "$name / $id");
                $count++;
            }
        }
        $this->assertSame(8, $count);
    }

    public function test_jobs_with_the_server_key_use_only_actions_from_github(): void
    {
        $found = [];
        foreach ($this->names() as $name) {
            foreach ($this->workflow($name)['jobs'] as $id => $job) {
                if (! $this->holdsTheServerKey($job)) {
                    continue;
                }
                $found[] = "$name/$id";
                foreach ($job['steps'] ?? [] as $step) {
                    if (isset($step['uses'])) {
                        $this->assertStringStartsWith('actions/', $step['uses'], "$name / $id");
                    }
                    $this->assertStringNotContainsString('setup-php', (string) ($step['uses'] ?? ''), "$name / $id");
                }
            }
        }
        sort($found);
        $this->assertSame(['create-admin/create', 'deploy-live/deploy', 'deploy-staging/deploy', 'reset-two-factor/reset', 'restore/restore', 'rollback/rollback'], $found);
    }

    public function test_every_job_names_its_runner_image(): void
    {
        foreach ($this->names() as $name) {
            $this->assertStringNotContainsString('ubuntu-latest', File::get(base_path('.github/workflows/'.$name.'.yml')), $name);
            foreach ($this->workflow($name)['jobs'] as $id => $job) {
                if (! isset($job['uses'])) {
                    $this->assertSame('ubuntu-24.04', $job['runs-on'] ?? null, "$name / $id");
                }
            }
        }
    }

    public function test_the_called_check_receives_no_secrets(): void
    {
        foreach (['deploy-staging', 'deploy-live'] as $name) {
            $check = $this->workflow($name)['jobs']['check'];
            $this->assertEqualsCanonicalizing(['needs', 'uses'], array_keys($check), $name);
        }
        $this->assertStringNotContainsString('secrets.', File::get(base_path('.github/workflows/check.yml')));
    }

    public function test_uploads_check_the_runner_php_before_the_key_is_used(): void
    {
        foreach (['deploy-staging', 'deploy-live'] as $name) {
            $steps = array_values($this->workflow($name)['jobs']['deploy']['steps']);
            $guard = collect($steps)->search(fn ($step) => str_contains($step['run'] ?? '', 'composer check-platform-reqs --lock --no-dev'));
            $upload = collect($steps)->search(fn ($step) => ($step['name'] ?? '') === 'Upload and switch');
            $this->assertIsInt($guard, $name);
            $this->assertIsInt($upload, $name);
            $this->assertLessThan($upload, $guard, $name);
            $this->assertStringContainsString('STOPPED:', $steps[$guard]['run'], $name);
            $this->assertArrayNotHasKey('env', $steps[$guard], $name);
        }
    }
}
