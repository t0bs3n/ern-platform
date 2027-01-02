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
 * R1-42: the check also runs on PHP 8.5, and all tests run on MariaDB 10.11 with PHP 8.5.
 * R1-41: the package audit is part of the check and runs once a week, and Dependabot is set up.
 */
class WorkflowFilesTest extends TestCase
{
    private const MANUAL = ['deploy-staging', 'deploy-live', 'rollback', 'create-admin', 'reset-two-factor', 'import-members', 'set-membership-kinds', 'import-abstracts', 'import-publications', 'import-literature', 'load-abstracts', 'example-data', 'restore'];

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
        return isset($job['environment']) || isset($job['secrets']) || str_contains(json_encode($job), 'secrets.');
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
            $this->assertEqualsCanonicalizing(['build', 'check'], (array) $jobs['deploy']['needs'], $name);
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

        $this->assertArrayNotHasKey('EMAIL', $step['env']);
        $this->assertStringContainsString('jq -r', $step['run']);
        $this->assertStringContainsString('*$\'\n\'*|*$\'\r\'*) echo "Type the address on one line."; exit 1', $step['run']);
        $this->assertLessThan(strpos($step['run'], '::add-mask::$raw'), strpos($step['run'], 'Type the address on one line.'));
        $this->assertStringContainsString('::add-mask::$raw', $step['run']);
        $this->assertStringContainsString('::add-mask::$email', $step['run']);
        // Masked in the form the platform stores, so an error that repeats it is hidden too.
        $this->assertLessThan(strpos($step['run'], '::add-mask::$email'), strpos($step['run'], "tr '[:upper:]' '[:lower:]'"));
        $this->assertStringContainsString('| bash scripts/deploy.sh create-admin "$TARGET"', $step['run']);
        $this->assertSame('deploy-${{ inputs.target }}', $workflow['concurrency']['group']);
    }

    public function test_the_first_admin_on_live_needs_the_word_live(): void
    {
        $create = $this->workflow('create-admin');

        $this->assertSame(['staging', 'live'], $create['on']['workflow_dispatch']['inputs']['target']['options']);
        $this->assertStringContainsString('[ "$CONFIRM" != "live" ]', $create['jobs']['guard']['steps'][0]['run']);
        $this->assertSame('guard', $create['jobs']['create']['needs']);
        $this->assertSame('${{ inputs.target }}', $create['jobs']['create']['environment']);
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

    public function test_the_member_import_workflow_offers_only_live(): void
    {
        $import = $this->workflow('import-members');

        $this->assertSame(['live'], $import['on']['workflow_dispatch']['inputs']['target']['options']);
        $this->assertSame('live', $import['jobs']['run']['environment']);
        $this->assertSame('guard', $import['jobs']['run']['needs']);
        $this->assertSame('deploy-live', $import['concurrency']['group']);
        $this->assertStringContainsString('[ "$TARGET" = "live" ]', $import['jobs']['guard']['steps'][0]['run']);
        $this->assertStringContainsString('import-members live "$WORD"', end($import['jobs']['run']['steps'])['run']);
    }

    public function test_the_member_import_needs_main_and_the_word_live(): void
    {
        $import = $this->workflow('import-members');
        $guard = $import['jobs']['guard']['steps'][0]['run'];

        $this->assertTrue($import['on']['workflow_dispatch']['inputs']['confirm']['required']);
        $this->assertStringContainsString('[ "$CONFIRM" = "live" ]', $guard);
        $this->assertStringContainsString('[ "$REF" = "refs/heads/main" ]', $guard);
        $this->assertStringContainsString('case "$STEP" in "trial run"|import|"send invitations")', $guard);
        $this->assertStringContainsString('case "$BATCH" in 25|50|100)', $guard);
        $this->assertSame('main', $import['jobs']['run']['steps'][0]['with']['ref']);
    }

    public function test_the_member_import_workflow_types_in_no_personal_data(): void
    {
        $inputs = $this->workflow('import-members')['on']['workflow_dispatch']['inputs'];

        // No address, no file name, no path: two choices, the site and the word live.
        $this->assertSame(['target', 'step', 'batch', 'confirm'], array_keys($inputs));
        $this->assertSame('choice', $inputs['step']['type']);
        $this->assertSame('choice', $inputs['batch']['type']);
        $this->assertSame('choice', $inputs['target']['type']);
        $this->assertSame('trial run', $inputs['step']['default']);
        $this->assertSame(['trial run', 'import', 'send invitations'], $inputs['step']['options']);
        $this->assertSame(['25', '50', '100'], $inputs['batch']['options']);
        $this->assertSame('50', $inputs['batch']['default']);
        $this->assertSame('string', $inputs['confirm']['type']);
    }

    public function test_the_kinds_workflow_offers_only_live(): void
    {
        $kinds = $this->workflow('set-membership-kinds');

        $this->assertSame(['live'], $kinds['on']['workflow_dispatch']['inputs']['target']['options']);
        $this->assertSame('live', $kinds['jobs']['run']['environment']);
        $this->assertSame('guard', $kinds['jobs']['run']['needs']);
        $this->assertSame('deploy-live', $kinds['concurrency']['group']);
        $this->assertFalse($kinds['concurrency']['cancel-in-progress']);
        $this->assertStringContainsString('[ "$TARGET" = "live" ]', $kinds['jobs']['guard']['steps'][0]['run']);
        $this->assertStringContainsString('membership-kinds live "$WORD"', end($kinds['jobs']['run']['steps'])['run']);
    }

    public function test_the_kinds_workflow_needs_main_and_the_word_live(): void
    {
        $kinds = $this->workflow('set-membership-kinds');
        $guard = $kinds['jobs']['guard']['steps'][0]['run'];

        $this->assertTrue($kinds['on']['workflow_dispatch']['inputs']['confirm']['required']);
        $this->assertStringContainsString('[ "$CONFIRM" = "live" ]', $guard);
        $this->assertStringContainsString('[ "$REF" = "refs/heads/main" ]', $guard);
        $this->assertStringContainsString('case "$STEP" in "trial run"|import)', $guard);
        $this->assertSame('main', $kinds['jobs']['run']['steps'][0]['with']['ref']);
        $this->assertSame(['workflow_dispatch'], array_keys($kinds['on']));
    }

    public function test_the_kinds_workflow_types_in_no_personal_data(): void
    {
        $inputs = $this->workflow('set-membership-kinds')['on']['workflow_dispatch']['inputs'];

        $this->assertSame(['target', 'step', 'confirm'], array_keys($inputs));
        $this->assertSame('choice', $inputs['step']['type']);
        $this->assertSame('choice', $inputs['target']['type']);
        $this->assertSame('trial run', $inputs['step']['default']);
        $this->assertSame(['trial run', 'import'], $inputs['step']['options']);
        $this->assertSame('string', $inputs['confirm']['type']);
    }

    public function test_the_abstract_import_workflow_offers_only_live(): void
    {
        $import = $this->workflow('import-abstracts');

        $this->assertSame(['live'], $import['on']['workflow_dispatch']['inputs']['target']['options']);
        $this->assertSame('live', $import['jobs']['run']['environment']);
        $this->assertSame('guard', $import['jobs']['run']['needs']);
        $this->assertSame('deploy-live', $import['concurrency']['group']);
        $this->assertFalse($import['concurrency']['cancel-in-progress']);
        $this->assertStringContainsString('[ "$TARGET" = "live" ]', $import['jobs']['guard']['steps'][0]['run']);
        $this->assertStringContainsString('import-abstracts live "$WORD" "$CONFERENCE"', end($import['jobs']['run']['steps'])['run']);
    }

    public function test_the_abstract_import_needs_main_the_word_live_and_a_short_name(): void
    {
        $import = $this->workflow('import-abstracts');
        $guard = $import['jobs']['guard']['steps'][0]['run'];

        $this->assertTrue($import['on']['workflow_dispatch']['inputs']['confirm']['required']);
        $this->assertTrue($import['on']['workflow_dispatch']['inputs']['conference']['required']);
        $this->assertStringContainsString('[ "$CONFIRM" = "live" ]', $guard);
        $this->assertStringContainsString('[ "$REF" = "refs/heads/main" ]', $guard);
        $this->assertStringContainsString('case "$STEP" in "trial run"|import)', $guard);
        $this->assertStringContainsString('[[ "$CONFERENCE" =~ ^[a-z0-9]{2,20}$ ]]', $guard);
        $this->assertSame('main', $import['jobs']['run']['steps'][0]['with']['ref']);
        $this->assertSame(['workflow_dispatch'], array_keys($import['on']));
        $this->assertSame('${{ inputs.conference }}', $import['jobs']['guard']['steps'][0]['env']['CONFERENCE']);
    }

    public function test_the_abstract_import_types_in_only_a_short_name_and_the_word_live(): void
    {
        $inputs = $this->workflow('import-abstracts')['on']['workflow_dispatch']['inputs'];

        $this->assertSame(['target', 'step', 'conference', 'confirm'], array_keys($inputs));
        $this->assertSame('choice', $inputs['step']['type']);
        $this->assertSame('choice', $inputs['target']['type']);
        $this->assertSame('trial run', $inputs['step']['default']);
        $this->assertSame(['trial run', 'import'], $inputs['step']['options']);
        $this->assertSame('string', $inputs['conference']['type']);
        $this->assertSame('string', $inputs['confirm']['type']);
    }

    public function test_the_abstract_import_never_puts_the_typed_name_inside_a_command(): void
    {
        $text = File::get(base_path('.github/workflows/import-abstracts.yml'));

        $this->assertDoesNotMatchRegularExpression('/run:[^\n]*\$\{\{/', $text);
        $this->assertSame(2, substr_count($text, 'CONFERENCE: ${{ inputs.conference }}'));
    }

    public function test_the_publication_import_offers_staging_and_live(): void
    {
        $import = $this->workflow('import-publications');

        $this->assertSame(['staging', 'live'], $import['on']['workflow_dispatch']['inputs']['target']['options']);
        $this->assertSame('${{ inputs.target }}', $import['jobs']['run']['environment']);
        $this->assertSame('guard', $import['jobs']['run']['needs']);
        $this->assertStringContainsString('import-publications "$TARGET" "$WORD"', end($import['jobs']['run']['steps'])['run']);
        $this->assertSame(['workflow_dispatch'], array_keys($import['on']));
    }

    public function test_the_publication_import_runs_one_at_a_time_per_site(): void
    {
        $import = $this->workflow('import-publications');

        $this->assertSame('deploy-${{ inputs.target }}', $import['concurrency']['group']);
        $this->assertFalse($import['concurrency']['cancel-in-progress']);
        $this->assertSame(['contents' => 'read'], $import['permissions']);
    }

    public function test_the_publication_import_needs_main_and_the_word_live_for_live(): void
    {
        $import = $this->workflow('import-publications');
        $guard = $import['jobs']['guard']['steps'][0]['run'];

        $this->assertFalse($import['on']['workflow_dispatch']['inputs']['confirm']['required']);
        $this->assertStringContainsString('[ "$REF" = "refs/heads/main" ]', $guard);
        $this->assertStringContainsString('case "$TARGET" in staging|live)', $guard);
        $this->assertStringContainsString('if [ "$TARGET" = "live" ]', $guard);
        $this->assertStringContainsString('[ "$CONFIRM" = "live" ]', $guard);
        $this->assertStringContainsString('case "$STEP" in "trial run"|import)', $guard);
        $this->assertSame('main', $import['jobs']['run']['steps'][0]['with']['ref']);
    }

    public function test_the_publication_import_starts_with_a_trial_run_and_types_in_nothing_but_the_word_live(): void
    {
        $inputs = $this->workflow('import-publications')['on']['workflow_dispatch']['inputs'];

        $this->assertSame(['target', 'step', 'confirm'], array_keys($inputs));
        $this->assertSame('choice', $inputs['step']['type']);
        $this->assertSame('choice', $inputs['target']['type']);
        $this->assertSame('trial run', $inputs['step']['default']);
        $this->assertSame(['trial run', 'import'], $inputs['step']['options']);
        $this->assertSame('string', $inputs['confirm']['type']);
        $this->assertDoesNotMatchRegularExpression('/run:[^\n]*\$\{\{/', File::get(base_path('.github/workflows/import-publications.yml')));
    }

    public function test_the_literature_import_offers_staging_and_live_and_the_four_parts(): void
    {
        $import = $this->workflow('import-literature');
        $inputs = $import['on']['workflow_dispatch']['inputs'];

        $this->assertSame(['workflow_dispatch'], array_keys($import['on']));
        $this->assertSame(['target', 'part', 'step', 'confirm'], array_keys($inputs));
        $this->assertSame(['staging', 'live'], $inputs['target']['options']);
        $this->assertSame(['people', 'works', 'abstracts', 'links'], $inputs['part']['options']);
        $this->assertSame('${{ inputs.target }}', $import['jobs']['run']['environment']);
        $this->assertSame('guard', $import['jobs']['run']['needs']);
        $this->assertSame('main', $import['jobs']['run']['steps'][0]['with']['ref']);
    }

    public function test_the_literature_import_runs_one_at_a_time_per_site(): void
    {
        $import = $this->workflow('import-literature');
        $this->assertSame('deploy-${{ inputs.target }}', $import['concurrency']['group']);
        $this->assertFalse($import['concurrency']['cancel-in-progress']);
        $this->assertSame(15, $import['jobs']['run']['timeout-minutes']);
        $this->assertSame(['contents' => 'read'], $import['permissions']);
    }

    public function test_the_literature_import_starts_with_a_trial_run_and_types_in_only_the_confirming_word(): void
    {
        $inputs = $this->workflow('import-literature')['on']['workflow_dispatch']['inputs'];
        $this->assertSame(['choice', 'choice', 'choice', 'string'], array_column($inputs, 'type'));
        $this->assertSame('trial run', $inputs['step']['default']);
        $this->assertSame(['trial run', 'import'], $inputs['step']['options']);
        $this->assertFalse($inputs['confirm']['required']);
        $this->assertStringNotContainsString('$CONFIRM', end($this->workflow('import-literature')['jobs']['run']['steps'])['run']);
    }

    /**
     * Runs a step of the literature import as GitHub does, with a stand-in for deploy.sh that writes down its words.
     *
     * @param  array<string, string>  $env
     * @return array{int, string, ?string}
     */
    private function literatureStep(string $job, array $env): array
    {
        if (! is_executable('/bin/bash')) {
            $this->markTestSkipped('bash is needed.');
        }
        $dir = sys_get_temp_dir().'/ern-wf-'.bin2hex(random_bytes(4));
        File::makeDirectory($dir.'/scripts', 0755, true);
        File::put($dir.'/scripts/deploy.sh', "printf '%s|' \"\$@\" > \"$dir/called\"\n");
        File::put($dir.'/step.sh', end($this->workflow('import-literature')['jobs'][$job]['steps'])['run']);
        try {
            $env += ['PATH' => getenv('PATH'), 'REF' => 'refs/heads/main', 'TARGET' => 'staging', 'PART' => 'people', 'STEP' => 'trial run', 'CONFIRM' => ''];
            $p = proc_open(['bash', '--noprofile', '--norc', '-eo', 'pipefail', $dir.'/step.sh'], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $dir, $env);
            $out = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $code = proc_close($p);

            return [$code, $out, File::exists($dir.'/called') ? File::get($dir.'/called') : null];
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public function test_the_literature_import_guard_refuses_another_branch_site_part_or_step(): void
    {
        foreach ([
            ['REF', 'refs/heads/other', 'Choose the branch main when you press Run workflow.'],
            ['TARGET', 'elsewhere', 'Choose staging or live.'],
            ['TARGET', '', 'Choose staging or live.'],
            ['PART', 'all', 'Choose one of the parts in the list.'],
            ['PART', "people\nworks", 'Choose one of the parts in the list.'],
            ['STEP', 'trial', 'Choose one of the steps in the list.'],
        ] as [$name, $value, $words]) {
            $this->assertSame([1, $words."\n", null], $this->literatureStep('guard', [$name => $value]));
        }
    }

    public function test_the_literature_import_guard_needs_the_word_live(): void
    {
        foreach (['people', 'works', 'abstracts', 'links'] as $part) {
            foreach (['', 'Live', 'invented', 'live '] as $word) {
                $this->assertSame([1, "To import on the live site, type the word live.\n", null], $this->literatureStep('guard', ['TARGET' => 'live', 'CONFIRM' => $word, 'PART' => $part]));
            }
        }
    }

    /** Open since R9-14, because an objection survives a restore. */
    public function test_the_literature_import_on_live_runs_every_part_with_the_word_live(): void
    {
        foreach (['people', 'works', 'abstracts', 'links'] as $part) {
            foreach (['trial run', 'import'] as $step) {
                $this->assertSame([0, '', null], $this->literatureStep('guard', ['TARGET' => 'live', 'CONFIRM' => 'live', 'PART' => $part, 'STEP' => $step]));
            }
        }
    }

    public function test_the_literature_import_guard_wants_the_word_invented_for_abstracts_on_staging(): void
    {
        foreach (['trial run', 'import'] as $step) {
            foreach (['', 'live', 'Invented'] as $word) {
                [$code, $out] = $this->literatureStep('guard', ['PART' => 'abstracts', 'STEP' => $step, 'CONFIRM' => $word]);
                $this->assertSame(1, $code);
                $this->assertStringContainsString('use the small invented abstracts file only, never the real one', $out);
            }
            $this->assertSame([0, '', null], $this->literatureStep('guard', ['PART' => 'abstracts', 'STEP' => $step, 'CONFIRM' => 'invented']));
        }
    }

    public function test_the_literature_import_guard_lets_the_other_parts_run_on_staging_without_a_word(): void
    {
        foreach (['people', 'works', 'links'] as $part) {
            foreach (['trial run', 'import'] as $step) {
                $this->assertSame([0, '', null], $this->literatureStep('guard', ['PART' => $part, 'STEP' => $step]));
            }
        }
    }

    public function test_the_literature_import_step_hands_over_fixed_words_only(): void
    {
        $this->assertSame([0, '', 'import-literature|staging|works|trial|'], $this->literatureStep('run', ['PART' => 'works']));
        $this->assertSame([0, '', 'import-literature|staging|links|import|'], $this->literatureStep('run', ['PART' => 'links', 'STEP' => 'import']));
        $this->assertSame([0, '', 'import-literature|live|people|import|'], $this->literatureStep('run', ['TARGET' => 'live', 'STEP' => 'import']));
        $this->assertSame([1, "Choose one of the steps in the list.\n", null], $this->literatureStep('run', ['STEP' => 'import; id']));
    }

    public function test_the_abstract_loading_offers_staging_and_live(): void
    {
        $load = $this->workflow('load-abstracts');

        $this->assertSame(['staging', 'live'], $load['on']['workflow_dispatch']['inputs']['target']['options']);
        $this->assertSame('${{ inputs.target }}', $load['jobs']['run']['environment']);
        $this->assertSame('guard', $load['jobs']['run']['needs']);
        $this->assertStringContainsString('load-abstracts "$TARGET" "$WORD"', end($load['jobs']['run']['steps'])['run']);
        $this->assertSame(['workflow_dispatch'], array_keys($load['on']));
        $this->assertSame('deploy-${{ inputs.target }}', $load['concurrency']['group']);
        $this->assertFalse($load['concurrency']['cancel-in-progress']);
        $this->assertSame(['contents' => 'read'], $load['permissions']);
        $this->assertSame(25, $load['jobs']['run']['timeout-minutes']);
    }

    public function test_the_abstract_loading_needs_main_and_the_word_live_for_live(): void
    {
        $load = $this->workflow('load-abstracts');
        $guard = $load['jobs']['guard']['steps'][0]['run'];

        $this->assertFalse($load['on']['workflow_dispatch']['inputs']['confirm']['required']);
        $this->assertStringContainsString('[ "$REF" = "refs/heads/main" ]', $guard);
        $this->assertStringContainsString('case "$TARGET" in staging|live)', $guard);
        $this->assertStringContainsString('if [ "$TARGET" = "live" ]', $guard);
        $this->assertStringContainsString('[ "$CONFIRM" = "live" ]', $guard);
        $this->assertStringContainsString('case "$STEP" in "trial run"|"load 20"|"load all")', $guard);
        $this->assertSame('main', $load['jobs']['run']['steps'][0]['with']['ref']);
    }

    public function test_the_abstract_loading_starts_with_a_trial_run_and_types_in_nothing_but_the_word_live(): void
    {
        $inputs = $this->workflow('load-abstracts')['on']['workflow_dispatch']['inputs'];

        $this->assertSame(['target', 'step', 'confirm'], array_keys($inputs));
        $this->assertSame('choice', $inputs['step']['type']);
        $this->assertSame('choice', $inputs['target']['type']);
        $this->assertSame('trial run', $inputs['step']['default']);
        $this->assertSame(['trial run', 'load 20', 'load all'], $inputs['step']['options']);
        $this->assertSame('string', $inputs['confirm']['type']);
        $this->assertDoesNotMatchRegularExpression('/run:[^\n]*\$\{\{/', File::get(base_path('.github/workflows/load-abstracts.yml')));
    }

    public function test_the_example_data_knows_staging_only_and_types_nothing_in(): void
    {
        $example = $this->workflow('example-data');
        $inputs = $example['on']['workflow_dispatch']['inputs'];

        $this->assertSame(['workflow_dispatch'], array_keys($example['on']));
        $this->assertSame(['step'], array_keys($inputs));
        $this->assertSame('choice', $inputs['step']['type']);
        $this->assertSame('trial run', $inputs['step']['default']);
        $this->assertSame(['trial run', 'load', 'remove'], $inputs['step']['options']);
        $this->assertSame('staging', $example['jobs']['run']['environment']);
        $this->assertSame('guard', $example['jobs']['run']['needs']);
        $this->assertSame('deploy-staging', $example['concurrency']['group']);
        $this->assertSame(['contents' => 'read'], $example['permissions']);
        $this->assertSame('main', $example['jobs']['run']['steps'][0]['with']['ref']);
        $this->assertStringContainsString('[ "$REF" = "refs/heads/main" ]', $example['jobs']['guard']['steps'][0]['run']);
        $this->assertStringContainsString('bash scripts/deploy.sh example-data staging "$WORD"', end($example['jobs']['run']['steps'])['run']);
        $file = File::get(base_path('.github/workflows/example-data.yml'));
        $this->assertDoesNotMatchRegularExpression('/run:[^\n]*\$\{\{/', $file);
        $this->assertDoesNotMatchRegularExpression('/^\s*-\s*live\s*$/m', $file);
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

    public function test_the_check_runs_the_package_audit_and_it_runs_weekly(): void
    {
        $check = $this->workflow('check');

        $audit = $check['jobs']['audit'];
        $this->assertContains('composer audit --locked --no-interaction', array_column($audit['steps'], 'run'));
        $this->assertArrayNotHasKey('continue-on-error', $audit);
        foreach ($audit['steps'] as $step) {
            $this->assertArrayNotHasKey('continue-on-error', $step);
        }

        $cron = $check['on']['schedule'][0]['cron'] ?? '';
        $this->assertMatchesRegularExpression('/^\d{1,2} \d{1,2} \* \* [0-6]$/', $cron, 'once a week, on one day');

        // The weekly run does only the audit: the long jobs are skipped, the audit never is.
        $this->assertArrayNotHasKey('if', $audit);
        foreach (['check', 'mysql', 'check-php85', 'mariadb'] as $job) {
            $this->assertSame("github.event_name != 'schedule'", $check['jobs'][$job]['if'], $job);
        }
        // Every upload runs the audit, because it calls this workflow.
        $this->assertArrayHasKey('workflow_call', $check['on']);
    }

    public function test_the_tests_also_run_on_php_85_and_on_mariadb_10_11(): void
    {
        $jobs = $this->workflow('check')['jobs'];

        // The two names the ruleset on main requires must not change.
        $this->assertSame('composer check', $jobs['check']['name']);
        $this->assertSame('tests on MySQL', $jobs['mysql-done']['name']);
        $this->assertSame('8.3', $jobs['check']['steps'][1]['with']['php-version']);
        $this->assertSame('mysql:8.0', $jobs['mysql']['services']['mysql']['image']);

        $php = fn (array $job) => collect($job['steps'])->first(fn ($s) => str_contains($s['uses'] ?? '', 'shivammathur/setup-php@'))['with']['php-version'];
        $runs = fn (array $job) => implode("\n", array_column($job['steps'], 'run'));

        $this->assertSame('composer check on PHP 8.5', $jobs['check-php85']['name']);
        $this->assertSame('8.5', $php($jobs['check-php85']));
        $this->assertStringContainsString('composer check', $runs($jobs['check-php85']));

        $maria = $jobs['mariadb'];
        $this->assertSame('tests on MariaDB', $maria['name']);
        $this->assertSame('mariadb:10.11', $maria['services']['mariadb']['image']);
        $this->assertSame('8.5', $php($maria));
        $this->assertSame('mysql', $maria['env']['DB_CONNECTION']);
        $this->assertSame('mysql', $maria['env']['ERN_EXPECT_DB']);
        $this->assertSame('mariadb-10.11', $maria['env']['ERN_EXPECT_DB_SERVER']);
        $this->assertSame('ern_test', $maria['services']['mariadb']['env']['MARIADB_DATABASE']);
        // R1-60: this job runs on German time like the hosting, the MySQL job in UTC.
        $this->assertSame('Europe/Berlin', $maria['services']['mariadb']['env']['TZ']);
        $this->assertSame('Europe/Berlin', $maria['env']['ERN_EXPECT_DB_ZONE']);
        $this->assertArrayNotHasKey('ERN_EXPECT_DB_ZONE', $jobs['mysql']['env']);
        $this->assertSame($maria['env']['DB_PASSWORD'], $maria['services']['mariadb']['env']['MARIADB_PASSWORD']);
        $this->assertSame($maria['env']['DB_USERNAME'], $maria['services']['mariadb']['env']['MARIADB_USER']);
        $this->assertSame($maria['env']['DB_DATABASE'], $maria['services']['mariadb']['env']['MARIADB_DATABASE']);

        $run = $runs($maria);
        $this->assertStringContainsString('explicit_defaults_for_timestamp = OFF', $run);
        // The same steps, in the same order, as the MySQL job.
        $this->assertSame(1, preg_match('/migrate --force\n.*migrate:rollback --force\n.*migrate --force\n.*php artisan test/s', $run));
    }

    public function test_the_mysql_run_is_split_and_the_required_job_is_green_only_when_every_part_is(): void
    {
        $jobs = $this->workflow('check')['jobs'];
        $parts = $jobs['mysql'];

        $this->assertSame([1, 2, 3, 4], $parts['strategy']['matrix']['part']);
        $this->assertFalse($parts['strategy']['fail-fast']);
        $step = end($parts['steps']);
        $this->assertSame('${{ matrix.part }}', $step['env']['PART']);
        // The number of parts in the command is the number in the matrix: with another one, tests would be left out.
        $this->assertStringContainsString('php scripts/test-part.php "$PART" 4'."\n", $step['run']);
        // "artisan test" adds its own --configuration, and PHPUnit then fails although every test passed.
        $this->assertStringEndsWith("\nphp vendor/bin/phpunit --configuration=phpunit.part.xml\n", $step['run']);
        $this->assertStringNotContainsString('php artisan test', $step['run']);
        $this->assertSame(1, preg_match('/migrate --force\n.*migrate:rollback --force\n.*migrate --force\n.*vendor\/bin\/phpunit/s', $step['run']));
        // Both test databases are in memory: on GitHub's disk the same tests took between 15 and 79 minutes.
        $this->assertStringContainsString('--tmpfs /var/lib/mysql', $parts['services']['mysql']['options']);
        $this->assertStringContainsString('--tmpfs /var/lib/mysql', $jobs['mariadb']['services']['mariadb']['options']);
        // With continue-on-error a failed part would count as a success.
        foreach (['mysql', 'mysql-done'] as $id) {
            $this->assertArrayNotHasKey('continue-on-error', $jobs[$id]);
            foreach ($jobs[$id]['steps'] as $one) {
                $this->assertArrayNotHasKey('continue-on-error', $one);
            }
        }

        // A skipped job counts as passed for the ruleset, so this job always runs and looks at the result itself.
        $done = $jobs['mysql-done'];
        $this->assertSame('mysql', $done['needs']);
        $this->assertSame("always() && github.event_name != 'schedule'", $done['if']);
        $this->assertSame('${{ needs.mysql.result }}', $done['steps'][0]['env']['RESULT']);
        foreach (['success' => 0, 'failure' => 1, 'cancelled' => 1, 'skipped' => 1, '' => 1] as $result => $code) {
            exec('RESULT='.escapeshellarg($result).' bash -e -c '.escapeshellarg($done['steps'][0]['run']), $out, $exit);
            $this->assertSame($code, $exit, $result);
        }
    }

    public function test_dependabot_keeps_the_actions_monthly_and_composer_quarterly_in_one_group(): void
    {
        $config = Yaml::parseFile(base_path('.github/dependabot.yml'));
        $this->assertSame(2, $config['version']);

        $byEcosystem = collect($config['updates'])->keyBy('package-ecosystem');
        $this->assertEqualsCanonicalizing(['github-actions', 'composer'], $byEcosystem->keys()->all());
        $this->assertSame('monthly', $byEcosystem['github-actions']['schedule']['interval']);
        $this->assertSame('quarterly', $byEcosystem['composer']['schedule']['interval']);
        $this->assertSame(['*'], collect($byEcosystem['composer']['groups'])->first()['patterns']);
        $this->assertSame(['minor', 'patch'], collect($byEcosystem['composer']['groups'])->first()['update-types']);
        $this->assertSame([['dependency-name' => '*', 'update-types' => ['version-update:semver-major']]], $byEcosystem['composer']['ignore']);
        $this->assertSame(['*'], collect($byEcosystem['github-actions']['groups'])->first()['patterns']);
        $this->assertCount(1, $byEcosystem['github-actions']['groups']);
        foreach ($byEcosystem as $update) {
            $this->assertSame('/', $update['directory']);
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
        $this->assertSame(20, $count);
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
        $this->assertSame(['create-admin/create', 'deploy-live/deploy', 'deploy-staging/deploy', 'example-data/run', 'import-abstracts/run', 'import-literature/run', 'import-members/run', 'import-publications/run', 'load-abstracts/run', 'reset-two-factor/reset', 'restore/restore', 'rollback/rollback', 'set-membership-kinds/run'], $found);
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

    public function test_uploads_check_the_runner_php_in_the_build_before_the_package_is_built(): void
    {
        foreach (['deploy-staging', 'deploy-live'] as $name) {
            $steps = array_values($this->workflow($name)['jobs']['build']['steps']);
            $guard = collect($steps)->search(fn ($step) => str_contains($step['run'] ?? '', 'composer check-platform-reqs --lock --no-dev'));
            $build = collect($steps)->search(fn ($step) => str_contains($step['run'] ?? '', 'deploy.sh build'));
            $this->assertIsInt($guard, $name);
            $this->assertIsInt($build, $name);
            $this->assertLessThan($build, $guard, $name);
            $this->assertStringContainsString('STOPPED:', $steps[$guard]['run'], $name);
            $this->assertArrayNotHasKey('env', $steps[$guard], $name);
            // The job with the key has no PHP check any more: it runs no PHP at all.
            $this->assertStringNotContainsString('check-platform-reqs', json_encode($this->workflow($name)['jobs']['deploy']), $name);
        }
    }

    public function test_composer_runs_only_in_jobs_without_the_server_key(): void
    {
        $seen = 0;
        foreach ($this->names() as $name) {
            foreach ($this->workflow($name)['jobs'] as $id => $job) {
                $runs = implode("\n", array_column($job['steps'] ?? [], 'run'));
                $usesComposer = str_contains($runs, 'composer') || str_contains($runs, 'deploy.sh build');
                if ($usesComposer) {
                    $seen++;
                    $this->assertFalse($this->holdsTheServerKey($job), "$name / $id runs Composer where the server key is.");
                }
                if ($this->holdsTheServerKey($job)) {
                    $this->assertStringNotContainsString('composer', $runs, "$name / $id");
                    $this->assertStringNotContainsString('php ', $runs, "$name / $id");
                }
            }
        }
        $this->assertGreaterThanOrEqual(2, $seen, 'The two builds were found.');
    }

    public function test_uploads_build_in_a_job_without_secrets_and_hand_over_the_package(): void
    {
        foreach (['staging', 'live'] as $target) {
            $name = 'deploy-'.$target;
            $jobs = $this->workflow($name)['jobs'];
            $build = $jobs['build'];

            $this->assertArrayNotHasKey('environment', $build, $name);
            $this->assertStringNotContainsString('secrets.', json_encode($build), $name);
            $this->assertStringNotContainsString('SSH_', json_encode($build), $name);
            $this->assertSame('guard', $build['needs'], $name);
            $this->assertTrue(collect($build['steps'])->contains(fn ($step) => ($step['run'] ?? '') === 'bash scripts/deploy.sh build "$RUNNER_TEMP/ern-package"'), $name);

            $up = collect($build['steps'])->first(fn ($step) => str_starts_with($step['uses'] ?? '', 'actions/upload-artifact@'));
            $this->assertNotNull($up, $name);
            $this->assertSame('ern-package', $up['with']['name'], $name);
            $this->assertSame(1, $up['with']['retention-days'], $name);
            $this->assertSame('error', $up['with']['if-no-files-found'], $name);
            $this->assertSame('${{ runner.temp }}/ern-package/', $up['with']['path'], $name);

            $steps = array_values($jobs['deploy']['steps']);
            $down = collect($steps)->search(fn ($step) => str_starts_with($step['uses'] ?? '', 'actions/download-artifact@'));
            $send = collect($steps)->search(fn ($step) => ($step['name'] ?? '') === 'Upload and switch');
            $this->assertIsInt($down, $name);
            $this->assertIsInt($send, $name);
            $this->assertLessThan($send, $down, $name);
            $this->assertSame('ern-package', $steps[$down]['with']['name'], $name);
            $this->assertSame('${{ runner.temp }}/ern-package', $steps[$down]['with']['path'], $name);
            $this->assertSame('bash scripts/deploy.sh upload '.$target.' "$RUNNER_TEMP/ern-package"', $steps[$send]['run'], $name);
        }
    }

    public function test_the_address_workflows_refuse_a_line_break_when_run(): void
    {
        if (trim((string) shell_exec('command -v jq')) === '') {
            $this->markTestSkipped('jq is needed (it is on the GitHub runner).');
        }
        $cases = [
            'create-admin' => [['create', 'create-admin'], 'create'],
            'reset-two-factor' => [['reset', 'reset-two-factor'], 'reset'],
        ];
        foreach ($cases as $name => [, $job]) {
            $workflow = $this->workflow($name);
            $run = end($workflow['jobs'][$job]['steps'])['run'];
            $dir = sys_get_temp_dir().'/ern-wf-'.bin2hex(random_bytes(4));
            File::makeDirectory($dir.'/scripts', 0755, true);
            File::put($dir.'/scripts/deploy.sh', "#!/usr/bin/env bash\ncat > \"$dir/stdin\"\ntouch \"$dir/called\"\n");
            File::put($dir.'/step.sh', $run);

            try {
                $run = function (string $address) use ($dir): array {
                    File::put($dir.'/event.json', json_encode(['inputs' => ['email' => $address, 'target' => 'staging']]));
                    @unlink($dir.'/called');
                    $env = ['PATH' => getenv('PATH'), 'GITHUB_EVENT_PATH' => $dir.'/event.json', 'TARGET' => 'staging'];
                    $p = proc_open(['bash', '--noprofile', '--norc', '-eo', 'pipefail', $dir.'/step.sh'],
                        [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $dir, $env);
                    $out = stream_get_contents($pipes[1]);
                    fclose($pipes[1]);

                    return [proc_close($p), $out];
                };

                foreach (["first@example.test\n::warning::x", "first@example.test\r", "a\rb@example.test"] as $bad) {
                    [$code, $out] = $run($bad);
                    $this->assertSame(1, $code, $name);
                    $this->assertSame("Type the address on one line.\n", $out, $name);
                    $this->assertFileDoesNotExist($dir.'/called', $name);
                }

                [$code, $out] = $run('  First@Example.test ');
                $this->assertSame(0, $code, $name.' '.$out);
                $this->assertSame("first@example.test\n", File::get($dir.'/stdin'), $name);
                $this->assertStringContainsString('::add-mask::  First@Example.test ', $out, $name);

            } finally {
                File::deleteDirectory($dir);
            }
        }
    }

    /**
     * R1-92: a second build would pack the old code of the run under a new date, which the server takes for newer.
     * The check has to be in the job that builds: GitHub leaves out the jobs that succeeded when somebody runs the failed ones again.
     */
    public function test_an_upload_never_builds_a_second_time_in_the_same_run(): void
    {
        foreach (['deploy-staging', 'deploy-live'] as $name) {
            $jobs = $this->workflow($name)['jobs'];
            foreach ($jobs as $job => $parts) {
                $builds = str_contains(json_encode($parts['steps'] ?? [], JSON_UNESCAPED_SLASHES), 'deploy.sh build');
                $this->assertSame($job === 'build', $builds, $name.' '.$job);
            }
            $step = $jobs['build']['steps'][0];
            $this->assertArrayNotHasKey('if', $step, $name);
            $this->assertArrayNotHasKey('continue-on-error', $step, $name);
            $this->assertSame('${{ github.run_attempt }}', $step['env']['ATTEMPT'], $name);
            foreach (['1' => 0, '2' => 1] as $attempt => $expected) {
                $out = [];
                exec('ATTEMPT='.escapeshellarg((string) $attempt).' bash -c '.escapeshellarg($step['run']).' 2>&1', $out, $code);
                $this->assertSame($expected, $code, $name);
                $this->assertSame($expected === 0 ? '' : 'Do not run an upload again with Re-run jobs. Start a new one with Run workflow. Nothing was uploaded.', implode("\n", $out));
            }
        }
    }
}
