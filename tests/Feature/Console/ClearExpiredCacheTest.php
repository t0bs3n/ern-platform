<?php

namespace Tests\Feature\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The daily clean-up of the cache table (R1-37). */
class ClearExpiredCacheTest extends TestCase
{
    use RefreshDatabase;

    private function seedRows(int $now): void
    {
        DB::table('cache')->insert([
            ['key' => 'expired-a-second-ago', 'value' => 's:1:"x";', 'expiration' => $now - 1],
            ['key' => 'expires-right-now', 'value' => 's:1:"x";', 'expiration' => $now],
            ['key' => 'expires-in-a-minute', 'value' => 's:1:"x";', 'expiration' => $now + 60],
            ['key' => 'forever-stand-in', 'value' => 's:1:"x";', 'expiration' => $now + 315360000],
        ]);
        DB::table('cache_locks')->insert([
            ['key' => 'old-lock', 'owner' => 'a', 'expiration' => $now - 100],
            ['key' => 'live-lock', 'owner' => 'b', 'expiration' => $now + 100],
        ]);
    }

    public function test_no_expired_cache_row_is_left_after_the_clean_up(): void
    {
        $this->travelTo(now()->startOfSecond());
        $this->seedRows(now()->getTimestamp());

        $this->artisan('ern:clear-expired-cache')->assertSuccessful();

        $this->assertEqualsCanonicalizing(['expires-in-a-minute', 'forever-stand-in'], DB::table('cache')->pluck('key')->all());
        $this->assertSame(['live-lock'], DB::table('cache_locks')->pluck('key')->all());
    }

    public function test_the_clean_up_prints_only_a_number(): void
    {
        $this->travelTo(now()->startOfSecond());
        $this->seedRows(now()->getTimestamp());

        $this->artisan('ern:clear-expired-cache')->expectsOutput('Deleted 3 expired cache row(s).')->assertSuccessful();
        $this->artisan('ern:clear-expired-cache')->expectsOutput('Deleted 0 expired cache row(s).')->assertSuccessful();
    }

    public function test_the_clean_up_runs_daily(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command ?? '', 'ern:clear-expired-cache'));

        $this->assertNotNull($event);
        $this->assertSame('0 0 * * *', $event->expression);
    }

    /** R1-72: an expired session record goes at the next run, not by chance. */
    public function test_expired_session_records_are_deleted_and_running_ones_stay(): void
    {
        $this->travelTo(now()->startOfSecond());
        config(['session.driver' => 'database', 'session.lifetime' => 120]);
        $now = now()->getTimestamp();
        foreach (['old' => $now - 7200, 'running' => $now - 7199] as $id => $last) {
            DB::table('sessions')->insert(['id' => $id, 'payload' => '', 'last_activity' => $last]);
        }

        $this->artisan('ern:clear-expired-cache')->expectsOutput('Deleted 1 expired session record(s).')->assertSuccessful();

        $this->assertSame(['running'], DB::table('sessions')->pluck('id')->all());
    }
}
