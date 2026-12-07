<?php

namespace Tests\Feature\Console;

use App\Console\Concerns\RunsOnLiveOnly;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * R1-25: commands that read real member data run on the live site only (SEC-04).
 */
class RunsOnLiveOnlyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->app[Kernel::class]->registerCommand(new class extends Command
        {
            use RunsOnLiveOnly;

            protected $signature = 'ern:test-live-only {--dry-run}';

            public function handle(): int
            {
                if ($this->refusesOutsideLive()) {
                    return self::FAILURE;
                }
                Cache::put('live-only-ran', $this->option('dry-run') ? 'dry' : 'real');

                return self::SUCCESS;
            }
        });
    }

    private function inEnvironment(string $env): void
    {
        $this->app['env'] = $env;
        config(['app.env' => $env]);
    }

    public function test_it_refuses_outside_the_live_site_also_as_a_dry_run(): void
    {
        foreach (['local', 'testing', 'staging'] as $env) {
            $this->inEnvironment($env);
            foreach ([[], ['--dry-run' => true]] as $options) {
                $this->artisan('ern:test-live-only', $options)
                    ->expectsOutputToContain('This command runs on the live site only. Real member data never goes to staging.')
                    ->assertExitCode(1);
                $this->assertNull(Cache::get('live-only-ran'), $env.' '.json_encode($options));
            }
        }
    }

    public function test_it_runs_on_the_live_site(): void
    {
        $this->inEnvironment('production');

        $this->artisan('ern:test-live-only', ['--dry-run' => true])->assertExitCode(0);
        $this->assertSame('dry', Cache::get('live-only-ran'));

        $this->artisan('ern:test-live-only')->assertExitCode(0);
        $this->assertSame('real', Cache::get('live-only-ran'));
    }

    public function test_env_production_on_the_command_line_does_not_get_past_the_settings_file(): void
    {
        // As `php artisan ... --env=production` on staging: the run says production, .env says staging.
        $this->app['env'] = 'production';
        config(['app.env' => 'staging']);

        $this->artisan('ern:test-live-only')->assertExitCode(1);
        $this->assertNull(Cache::get('live-only-ran'));
    }
}
