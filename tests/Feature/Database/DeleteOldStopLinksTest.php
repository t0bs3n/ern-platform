<?php

namespace Tests\Feature\Database;

use App\Database\DigestStopLink;
use App\Models\ContentLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

/** R6-09: ern:delete-old-stop-links. Invented members, the clock is pinned. The tokens are made by the code and never printed. */
class DeleteOldStopLinksTest extends TestCase
{
    use RefreshDatabase;

    private function link(User $user, string $createdAt): string
    {
        $token = DigestStopLink::issue($user);
        DB::table('digest_stop_links')->where('token_hash', hash('sha256', $token))->update(['created_at' => $createdAt]);

        return $token;
    }

    private function has(string $token): bool
    {
        return DB::table('digest_stop_links')->where('token_hash', hash('sha256', $token))->exists();
    }

    private function runJob(): string
    {
        Artisan::call('ern:delete-old-stop-links');

        return Artisan::output();
    }

    public function test_a_stop_link_stays_one_second_before_180_days_and_its_link_works(): void
    {
        $member = User::factory()->create();
        $token = $this->link($member, '2027-01-01 12:00:00');

        $this->travelTo('2027-06-30 11:59:59');
        $this->assertSame("Deleted 0 old stop link(s).\n", $this->runJob());

        $this->assertTrue($this->has($token));
        $this->assertSame($member->id, DigestStopLink::find($token)?->id);
    }

    public function test_a_stop_link_is_deleted_at_180_days_when_its_link_stops_working(): void
    {
        $member = User::factory()->create();
        $token = $this->link($member, '2027-01-01 12:00:00');

        $this->travelTo('2027-06-30 12:00:00');
        $this->assertNull(DigestStopLink::find($token), 'the link no longer works at this instant');
        $this->assertTrue($this->has($token), 'and the row is still there until the job runs');

        $this->assertSame("Deleted 1 old stop link(s).\n", $this->runJob());
        $this->assertFalse($this->has($token));
    }

    public function test_only_old_rows_go_and_other_members_rows_stay(): void
    {
        $one = User::factory()->create();
        $two = User::factory()->create();
        $oldOne = $this->link($one, '2027-01-01 00:00:00');
        $oldTwo = $this->link($two, '2026-12-01 00:00:00');
        $freshOne = $this->link($one, '2027-06-01 00:00:00');
        $freshTwo = $this->link($two, '2027-06-29 00:00:00');

        $this->travelTo('2027-07-01 00:00:00');
        $this->assertSame("Deleted 2 old stop link(s).\n", $this->runJob());

        $this->assertFalse($this->has($oldOne));
        $this->assertFalse($this->has($oldTwo));
        $this->assertTrue($this->has($freshOne));
        $this->assertTrue($this->has($freshTwo));
        $this->assertSame($two->id, DigestStopLink::find($freshTwo)?->id);
    }

    public function test_no_log_line_and_counts_only_in_output(): void
    {
        $member = User::factory()->create(['email' => 'zorblax.invented@example.test']);
        $token = $this->link($member, '2027-01-01 00:00:00');

        $this->travelTo('2027-07-01 00:00:00');
        $output = $this->runJob();

        $this->assertSame("Deleted 1 old stop link(s).\n", $output);
        foreach ([$token, hash('sha256', $token), 'zorblax'] as $never) {
            $this->assertStringNotContainsString($never, $output);
        }
        $this->assertSame(0, ContentLog::count());
    }

    public function test_a_failure_logs_the_class_only_and_returns_failure(): void
    {
        $member = User::factory()->create();
        $token = $this->link($member, '2027-01-01 00:00:00');
        DB::beforeExecuting(function (string $sql, array $bindings): void {
            if (preg_match('/^delete from [`"]digest_stop_links[`"]/i', $sql) === 1) {
                throw new RuntimeException('Secret '.json_encode($bindings));
            }
        });
        Log::partialMock()->shouldReceive('warning')->once()->with('Deleting old stop links failed.', ['error' => 'RuntimeException']);

        $this->travelTo('2027-07-01 00:00:00');
        $code = Artisan::call('ern:delete-old-stop-links');
        $output = Artisan::output();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('The old stop links could not be deleted. The technical log names the error.', $output);
        $this->assertStringNotContainsString('Secret', $output);
        $this->assertTrue($this->has($token));
    }
}
