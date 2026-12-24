<?php

namespace Tests\Feature\Logs;

use App\Console\Commands\DeleteOldLogs;
use App\Models\ContentLog;
use App\Models\DatabaseLog;
use App\Models\MemberAdminLog;
use App\Models\MembershipDecision;
use App\Models\TeachingLog;
use App\Models\TeamSignIn;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** R1-39: the daily job that deletes log lines and technical log files after their keeping period. */
class DeleteOldLogsTest extends TestCase
{
    use RefreshDatabase;

    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 8)->setTime(12, 0));
        $this->folder = sys_get_temp_dir().'/ern-logs-'.bin2hex(random_bytes(6));
        mkdir($this->folder);
        config(['logging.channels.daily.path' => $this->folder.'/laravel.log', 'logging.channels.daily.max_files' => 14]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->folder.'/*') ?: [] as $file) {
            is_dir($file) ? rmdir($file) : unlink($file);
        }
        rmdir($this->folder);
        parent::tearDown();
    }

    private function run_(): void
    {
        $this->artisan('ern:delete-old-logs')->assertSuccessful();
    }

    /** One row a minute past the limit and one a minute inside it. */
    private function pair(string $model, array $values, \Closure $limit): void
    {
        $edge = $limit();
        (new $model)->forceFill($values + ['created_at' => $edge->copy()->subMinute()])->save();
        (new $model)->forceFill($values + ['created_at' => $edge->copy()->addMinute()])->save();
    }

    public function test_members_log_lines_older_than_two_years_are_deleted_and_newer_kept(): void
    {
        $this->pair(MemberAdminLog::class, ['action' => 'list_exported'], fn () => now()->subYears(2));
        $this->run_();
        $this->assertSame(1, MemberAdminLog::count());
        $this->assertTrue(MemberAdminLog::first()->created_at->greaterThan(now()->subYears(2)));
    }

    public function test_database_log_lines_older_than_two_years_are_deleted_and_newer_kept(): void
    {
        $this->pair(DatabaseLog::class, ['action' => 'added'], fn () => now()->subYears(2));
        $this->run_();
        $this->assertSame(1, DatabaseLog::count());
        $this->assertTrue(DatabaseLog::first()->created_at->greaterThan(now()->subYears(2)));
    }

    public function test_content_log_lines_older_than_two_years_are_deleted_and_newer_kept(): void
    {
        $this->pair(ContentLog::class, ['kind' => 'page', 'item_id' => 1, 'action' => 'edited'], fn () => now()->subYears(2));
        $this->run_();
        $this->assertSame(1, ContentLog::count());
        $this->assertTrue(ContentLog::first()->created_at->greaterThan(now()->subYears(2)));
    }

    public function test_teaching_log_lines_older_than_two_years_are_deleted_and_newer_kept(): void
    {
        $this->pair(TeachingLog::class, ['action' => TeachingLog::PUBLISHED], fn () => now()->subYears(2));
        $this->run_();
        $this->assertSame(1, TeachingLog::count());
        $this->assertTrue(TeachingLog::first()->created_at->greaterThan(now()->subYears(2)));
    }

    public function test_sign_ins_older_than_90_days_are_deleted_and_newer_kept(): void
    {
        $user = User::factory()->create();
        $this->pair(TeamSignIn::class, ['member_id' => $user->id, 'network_hash' => str_repeat('a', 64)], fn () => now()->subDays(90));
        $this->run_();
        $this->assertSame(1, TeamSignIn::count());
        $this->assertTrue(TeamSignIn::first()->created_at->greaterThan(now()->subDays(90)));
    }

    public function test_membership_decisions_and_restore_role_differences_are_never_deleted(): void
    {
        $user = User::factory()->create();
        DB::table('membership_decisions')->insert([
            'application_id' => 1, 'decision' => 'approved', 'member_id' => $user->id, 'applied_at' => now()->subYears(9)->toDateString(),
            'created_at' => now()->subYears(9), 'updated_at' => now()->subYears(9),
        ]);
        DB::table('restore_role_differences')->insert([
            'member_id' => $user->id, 'roles_before' => 'admin', 'roles_after' => 'member',
            'created_at' => now()->subYears(9),
        ]);

        $this->run_();

        $this->assertSame(1, DB::table('membership_decisions')->count());
        $this->assertSame(1, DB::table('restore_role_differences')->count());
    }

    public function test_log_files_older_than_14_days_are_deleted_and_other_files_kept(): void
    {
        $old = $this->folder.'/laravel-'.today()->subDays(15)->format('Y-m-d').'.log';
        $veryOld = $this->folder.'/laravel-2025-01-01.log';
        $edge = $this->folder.'/laravel-'.today()->subDays(14)->format('Y-m-d').'.log';
        $recent = $this->folder.'/laravel-'.today()->subDays(3)->format('Y-m-d').'.log';
        foreach ([$old, $veryOld, $edge, $recent, $this->folder.'/laravel.log', $this->folder.'/notes.txt', $this->folder.'/laravel-2020-01-01.log.bak', $this->folder.'/other-2020-01-01.log'] as $file) {
            file_put_contents($file, 'x');
        }
        mkdir($this->folder.'/laravel-2020-01-01.log.d');

        $this->run_();

        $this->assertFileDoesNotExist($old);
        $this->assertFileDoesNotExist($veryOld);
        $this->assertFileExists($edge);
        $this->assertFileExists($recent);
        $this->assertFileExists($this->folder.'/laravel.log');
        $this->assertFileExists($this->folder.'/notes.txt');
        $this->assertFileExists($this->folder.'/laravel-2020-01-01.log.bak');
        $this->assertFileExists($this->folder.'/other-2020-01-01.log');
        $this->assertDirectoryExists($this->folder.'/laravel-2020-01-01.log.d');
        rmdir($this->folder.'/laravel-2020-01-01.log.d');
    }

    public function test_a_symlink_is_never_followed_or_deleted(): void
    {
        $outside = sys_get_temp_dir().'/ern-outside-'.bin2hex(random_bytes(6)).'.txt';
        file_put_contents($outside, 'keep me');
        $link = $this->folder.'/laravel-2020-01-01.log';
        symlink($outside, $link);

        $this->run_();

        $this->assertFileExists($outside);
        $this->assertTrue(is_link($link));
        unlink($link);
        unlink($outside);
    }

    public function test_a_log_daily_days_other_than_14_is_honored(): void
    {
        config(['logging.channels.daily.max_files' => 5]);
        $old = $this->folder.'/laravel-'.today()->subDays(6)->format('Y-m-d').'.log';
        $recent = $this->folder.'/laravel-'.today()->subDays(4)->format('Y-m-d').'.log';
        file_put_contents($old, 'x');
        file_put_contents($recent, 'x');

        $this->run_();

        $this->assertFileDoesNotExist($old);
        $this->assertFileExists($recent);
    }

    public function test_a_wrong_number_of_days_falls_back_to_14(): void
    {
        config(['logging.channels.daily.max_files' => 0]);
        $old = $this->folder.'/laravel-'.today()->subDays(15)->format('Y-m-d').'.log';
        $recent = $this->folder.'/laravel-'.today()->subDays(10)->format('Y-m-d').'.log';
        file_put_contents($old, 'x');
        file_put_contents($recent, 'x');

        $this->run_();

        $this->assertFileDoesNotExist($old);
        $this->assertFileExists($recent);
    }

    public function test_the_output_holds_numbers_only(): void
    {
        $this->pair(MemberAdminLog::class, ['action' => 'list_exported'], fn () => now()->subYears(2));
        file_put_contents($this->folder.'/laravel-2020-01-01.log', 'x');

        $this->artisan('ern:delete-old-logs')
            ->expectsOutput('Deleted 1 line(s) of the members log, 0 of the database log, 0 of the content log, 0 of the teaching log, 0 sign-in(s), 0 membership decision(s) and 1 log file(s).')
            ->assertSuccessful();
    }

    public function test_the_job_runs_every_day(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains($e->command, 'ern:delete-old-logs'));

        $this->assertCount(1, $events);
        $this->assertSame('0 0 * * *', $events->first()->expression);
    }

    public function test_the_periods_are_the_decided_ones(): void
    {
        $this->assertSame(2, MemberAdminLog::KEEP_YEARS);
        $this->assertSame(2, DatabaseLog::KEEP_YEARS);
        $this->assertSame(2, ContentLog::KEEP_YEARS);
        $this->assertSame(2, TeachingLog::KEEP_YEARS);
        $this->assertSame(90, TeamSignIn::KEEP_DAYS);
        $this->assertTrue(class_exists(DeleteOldLogs::class));
    }

    public function test_log_daily_days_is_14_in_the_staging_example(): void
    {
        $example = file_get_contents(base_path('.env.staging.example'));

        $this->assertMatchesRegularExpression('/^LOG_STACK=daily$/m', $example);
        $this->assertMatchesRegularExpression('/^LOG_DAILY_DAYS=14$/m', $example);
        $this->assertMatchesRegularExpression('/^LOG_DAILY_DAYS=14$/m', file_get_contents(base_path('.env.example')));
        $this->assertStringContainsString("env('LOG_DAILY_DAYS', 14)", file_get_contents(base_path('config/logging.php')));
    }

    /** R1-72: 3 years after the end of the membership, or after a refusal. */
    public function test_membership_decisions_go_three_years_after_the_membership_ended_or_the_refusal(): void
    {
        $member = fn (?string $ended) => User::factory()->create(['membership_ended_at' => $ended])->id;
        $row = function (string $decision, ?int $member, string $created): int {
            $new = new MembershipDecision;
            $new->forceFill(['application_id' => 1, 'decision' => $decision, 'member_id' => $member, 'applied_at' => '2015-01-01', 'created_at' => $created])->save();

            return $new->id;
        };
        $keep = [
            $row('approved', $member(null), '2015-01-01 12:00:00'),
            $row('approved', $member('2023-12-08 12:01:00'), '2015-01-01 12:00:00'),
            $row('declined', null, '2023-12-08 12:01:00'),
        ];
        $row('approved', $member('2023-12-08 11:59:00'), '2015-01-01 12:00:00');
        $row('declined', null, '2023-12-08 11:59:00');

        $this->run_();

        $this->assertSame($keep, MembershipDecision::orderBy('id')->pluck('id')->all());
    }
}
