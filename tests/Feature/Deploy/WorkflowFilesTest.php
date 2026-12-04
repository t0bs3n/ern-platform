<?php

namespace Tests\Feature\Deploy;

use Illuminate\Support\Facades\File;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * R0-10: the GitHub workflow files are valid, are started by hand only, and never put a
 * secret or a typed-in value straight into a command (where it could reach the log).
 */
class WorkflowFilesTest extends TestCase
{
    private const MANUAL = ['deploy-staging', 'deploy-live', 'rollback', 'create-admin', 'restore'];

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
            $this->assertArrayNotHasKey('with', collect($jobs['deploy']['steps'])->firstWhere('uses', 'actions/checkout@v4'), $name);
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
}
