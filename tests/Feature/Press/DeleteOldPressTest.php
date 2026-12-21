<?php

namespace Tests\Feature\Press;

use App\Models\ContentLog;
use App\Models\PressItem;
use App\Models\PressSource;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\Support\MakesPressItems;
use Tests\TestCase;

/** R6-09: ern:delete-old-press. Invented headlines only, the clock is pinned, every rule is tested at its boundary. */
class DeleteOldPressTest extends TestCase
{
    use MakesPressItems;
    use RefreshDatabase;

    private PressSource $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->source = $this->makeSource();
    }

    /** @param array<string, mixed> $attributes */
    private function item(string $status, array $attributes = []): PressItem
    {
        return $this->makeItem($this->source, $attributes + ['status' => $status]);
    }

    private function runJob(string $at): string
    {
        $this->travelTo($at);
        Artisan::call('ern:delete-old-press');

        return Artisan::output();
    }

    private function exists(PressItem $item): bool
    {
        return PressItem::query()->whereKey($item->id)->exists();
    }

    public function test_a_waiting_headline_stays_one_second_and_one_day_before_30_days_after_found_at(): void
    {
        $item = $this->item(PressItem::WAITING, ['found_at' => '2027-03-01 12:00:00', 'published_at' => '2027-02-01 00:00:00']);

        $this->runJob('2027-03-30 12:00:00');
        $this->assertTrue($this->exists($item), 'a day before');
        $this->runJob('2027-03-31 11:59:59');
        $this->assertTrue($this->exists($item), 'a second before');
    }

    public function test_a_waiting_headline_is_deleted_at_and_one_day_after_30_days(): void
    {
        $at = $this->item(PressItem::WAITING, ['found_at' => '2027-03-01 12:00:00']);
        $after = $this->item(PressItem::WAITING, ['found_at' => '2027-02-28 12:00:00']);

        $this->runJob('2027-03-31 12:00:00');

        $this->assertFalse($this->exists($at));
        $this->assertFalse($this->exists($after));
    }

    public function test_a_left_out_headline_counts_from_decided_at_not_found_at(): void
    {
        $old = $this->item(PressItem::LEFT_OUT, ['found_at' => '2027-01-01 00:00:00', 'published_at' => '2027-01-01 00:00:00', 'decided_at' => '2027-03-02 12:00:00']);
        $due = $this->item(PressItem::LEFT_OUT, ['found_at' => '2027-03-30 00:00:00', 'decided_at' => '2027-03-01 12:00:00']);

        $this->runJob('2027-03-31 12:00:00');

        $this->assertTrue($this->exists($old), 'found long ago, decided recently: stays');
        $this->assertFalse($this->exists($due), 'found recently, decided 30 days ago: goes');
        $this->runJob('2027-04-01 11:59:59');
        $this->assertTrue($this->exists($old));
        $this->runJob('2027-04-01 12:00:00');
        $this->assertFalse($this->exists($old));
    }

    public function test_a_taken_down_headline_is_deleted_30_days_after_the_take_down(): void
    {
        // As PressCheck::takeDown() leaves the row (status, decided_by and decided_at together); the record file is not part of this test.
        $editor = User::factory()->create();
        $item = $this->item(PressItem::LEFT_OUT, ['published_at' => '2027-02-01 00:00:00', 'found_at' => '2027-02-01 01:00:00', 'decided_at' => '2027-03-01 09:00:00', 'decided_by' => $editor->id]);

        $this->runJob('2027-03-31 08:59:59');
        $this->assertTrue($this->exists($item));
        $this->runJob('2027-03-31 09:00:00');
        $this->assertFalse($this->exists($item));
    }

    public function test_a_shown_headline_stays_the_day_before_12_months_after_published_at(): void
    {
        $item = $this->item(PressItem::SHOWN, ['published_at' => '2027-03-31 12:00:00', 'found_at' => '2027-03-31 13:00:00', 'decided_at' => '2027-04-01 00:00:00']);

        $this->runJob('2028-03-30 12:00:00');
        $this->assertTrue($this->exists($item));
        $this->runJob('2028-03-31 11:59:59');
        $this->assertTrue($this->exists($item));
    }

    public function test_a_shown_headline_is_deleted_on_and_after_12_months(): void
    {
        $at = $this->item(PressItem::SHOWN, ['published_at' => '2027-03-31 12:00:00']);
        $after = $this->item(PressItem::SHOWN, ['published_at' => '2027-03-30 12:00:00']);

        $this->runJob('2028-03-31 12:00:00');

        $this->assertFalse($this->exists($at));
        $this->assertFalse($this->exists($after));
    }

    public function test_a_shown_headline_dated_29_february_is_deleted_on_1_march_next_year(): void
    {
        $item = $this->item(PressItem::SHOWN, ['published_at' => '2028-02-29 12:00:00']);

        $this->runJob('2029-02-28 12:00:00');
        $this->assertTrue($this->exists($item), 'the limit on 28 February 2029 is 28 February 2028: still younger');
        $this->runJob('2029-03-01 12:00:00');
        $this->assertFalse($this->exists($item));
    }

    public function test_a_shown_headline_counts_from_published_at_not_found_at_or_decided_at(): void
    {
        $old = $this->item(PressItem::SHOWN, ['published_at' => '2027-01-01 00:00:00', 'found_at' => '2027-12-01 00:00:00', 'decided_at' => '2027-12-02 00:00:00']);
        $young = $this->item(PressItem::SHOWN, ['published_at' => '2027-06-01 00:00:00', 'found_at' => '2026-01-01 00:00:00', 'decided_at' => '2026-01-02 00:00:00']);

        $this->runJob('2028-01-01 00:00:00');

        $this->assertFalse($this->exists($old));
        $this->assertTrue($this->exists($young));
    }

    public function test_missing_dates_fall_back_and_a_row_without_dates_is_deleted(): void
    {
        $now = '2027-06-01 00:00:00';
        $old = '2027-01-01 00:00:00';
        $new = '2027-05-30 00:00:00';
        $waitingOld = $this->item(PressItem::WAITING, ['found_at' => null, 'published_at' => $old]);
        $waitingNew = $this->item(PressItem::WAITING, ['found_at' => null, 'published_at' => $new]);
        $leftOutFoundOld = $this->item(PressItem::LEFT_OUT, ['decided_at' => null, 'found_at' => $old, 'published_at' => $new]);
        $leftOutFoundNew = $this->item(PressItem::LEFT_OUT, ['decided_at' => null, 'found_at' => $new, 'published_at' => $old]);
        $leftOutPublishedOld = $this->item(PressItem::LEFT_OUT, ['decided_at' => null, 'found_at' => null, 'published_at' => $old]);
        $shownFoundOld = $this->item(PressItem::SHOWN, ['published_at' => null, 'found_at' => '2025-01-01 00:00:00', 'decided_at' => $new]);
        $shownFoundNew = $this->item(PressItem::SHOWN, ['published_at' => null, 'found_at' => $new, 'decided_at' => '2025-01-01 00:00:00']);
        $shownDecidedOld = $this->item(PressItem::SHOWN, ['published_at' => null, 'found_at' => null, 'decided_at' => '2025-01-01 00:00:00']);
        $shownDecidedNew = $this->item(PressItem::SHOWN, ['published_at' => null, 'found_at' => null, 'decided_at' => $new]);
        $noDates = $this->item(PressItem::WAITING, ['found_at' => null, 'published_at' => null]);
        $oddStatus = $this->item('odd', ['found_at' => $old]);
        $oddStatusNew = $this->item('odd', ['found_at' => $new]);

        $this->runJob($now);

        foreach ([$waitingNew, $leftOutFoundNew, $shownFoundNew, $shownDecidedNew, $oddStatusNew] as $stays) {
            $this->assertTrue($this->exists($stays), 'stays: '.$stays->id);
        }
        foreach ([$waitingOld, $leftOutFoundOld, $leftOutPublishedOld, $shownFoundOld, $shownDecidedOld, $noDates, $oddStatus] as $goes) {
            $this->assertFalse($this->exists($goes), 'goes: '.$goes->id);
        }
    }

    public function test_headlines_of_a_paused_source_follow_the_same_rules(): void
    {
        $paused = $this->makeSource(['status' => PressSource::PAUSED]);
        $due = $this->makeItem($paused, ['status' => PressItem::WAITING, 'found_at' => '2027-03-01 12:00:00']);
        $young = $this->makeItem($paused, ['status' => PressItem::WAITING, 'found_at' => '2027-03-01 12:00:01']);

        $this->runJob('2027-03-31 12:00:00');

        $this->assertFalse($this->exists($due));
        $this->assertTrue($this->exists($young));
        $this->assertTrue(PressSource::query()->whereKey($paused->id)->exists());
    }

    public function test_one_content_log_line_with_the_count_and_no_actor(): void
    {
        $this->item(PressItem::WAITING, ['found_at' => '2027-01-01 00:00:00']);
        $this->item(PressItem::LEFT_OUT, ['decided_at' => '2027-01-01 00:00:00']);
        $this->item(PressItem::SHOWN, ['published_at' => '2025-01-01 00:00:00']);
        $this->item(PressItem::WAITING, ['found_at' => '2027-06-01 00:00:00']);

        $this->runJob('2027-06-01 00:00:00');

        $line = ContentLog::query()->sole();
        $this->assertSame(ContentLog::KIND_PRESS, $line->kind);
        $this->assertSame(ContentLog::DELETED_BY_RULE, $line->action);
        $this->assertNull($line->actor_id);
        $this->assertSame(3, (int) $line->item_id);
    }

    public function test_no_log_line_when_nothing_was_deleted(): void
    {
        $this->item(PressItem::WAITING, ['found_at' => '2027-06-01 00:00:00']);

        $output = $this->runJob('2027-06-02 00:00:00');

        $this->assertSame(0, ContentLog::count());
        $this->assertSame("Deleted 0 old press headline(s): 0 waiting, 0 left out or taken down, 0 shown.\n", $output);
    }

    public function test_the_output_holds_counts_only(): void
    {
        $item = $this->item(PressItem::WAITING, ['found_at' => '2027-01-01 00:00:00', 'title' => 'Invented Zorblax title (example)']);
        $this->item(PressItem::SHOWN, ['published_at' => '2025-01-01 00:00:00']);
        $this->item(PressItem::LEFT_OUT, ['decided_at' => '2027-01-01 00:00:00']);
        $this->item(PressItem::LEFT_OUT, ['decided_at' => '2027-01-01 00:00:00']);

        $output = $this->runJob('2027-06-01 00:00:00');

        $this->assertSame("Deleted 4 old press headline(s): 1 waiting, 2 left out or taken down, 1 shown.\n", $output);
        foreach (['Zorblax', 'example', 'https', $this->source->name, (string) $item->url] as $never) {
            $this->assertStringNotContainsString($never, $output);
        }
    }

    public function test_a_failed_delete_logs_the_class_only_and_returns_failure(): void
    {
        $waiting = $this->item(PressItem::WAITING, ['found_at' => '2027-01-01 00:00:00']);
        $left = $this->item(PressItem::LEFT_OUT, ['decided_at' => '2027-01-01 00:00:00']);
        $shown = $this->item(PressItem::SHOWN, ['published_at' => '2025-01-01 00:00:00']);
        $failOnce = true;
        // The first delete statement (the waiting group) fails with a text that holds the bound values; the other groups go on.
        DB::beforeExecuting(function (string $sql, array $bindings) use (&$failOnce): void {
            if ($failOnce && preg_match('/^delete from [`"]press_items[`"]/i', $sql) === 1) {
                $failOnce = false;
                throw new RuntimeException('Secret title Zorblax in '.json_encode($bindings));
            }
        });
        Log::partialMock()->shouldReceive('warning')->once()->with('Deleting old press headlines failed.', ['status' => 'waiting', 'error' => 'RuntimeException']);
        Log::partialMock()->shouldReceive('error')->never();

        $this->travelTo('2027-06-01 00:00:00');
        $code = Artisan::call('ern:delete-old-press');
        $output = Artisan::output();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Deleted 2 old press headline(s): 0 waiting, 1 left out or taken down, 1 shown.', $output);
        $this->assertStringContainsString('1 group(s) of headlines could not be deleted. The technical log names the error.', $output);
        $this->assertStringNotContainsString('Zorblax', $output);
        $this->assertTrue($this->exists($waiting));
        $this->assertFalse($this->exists($left));
        $this->assertFalse($this->exists($shown));
        $this->assertSame(2, (int) ContentLog::query()->sole()->item_id);
    }

    public function test_the_delete_repeats_the_rule_so_a_headline_shown_in_between_stays(): void
    {
        $item = $this->item(PressItem::WAITING, ['found_at' => '2027-01-01 00:00:00']);
        $flag = true;
        // An editor presses "Show to members" after the ids were collected and before the delete runs.
        DB::beforeExecuting(function (string $sql) use (&$flag, $item): void {
            if ($flag && preg_match('/^delete from [`"]press_items[`"]/i', $sql) === 1) {
                $flag = false;
                DB::table('press_items')->where('id', $item->id)->update(['status' => PressItem::SHOWN, 'decided_at' => now()]);
            }
        });

        $output = $this->runJob('2027-06-01 00:00:00');

        $this->assertTrue($this->exists($item));
        $this->assertSame(PressItem::SHOWN, $item->fresh()->status);
        $this->assertStringContainsString('Deleted 0 old press headline(s)', $output);
        $this->assertSame(0, ContentLog::count());
    }

    public function test_more_than_one_chunk_of_due_headlines_is_all_deleted(): void
    {
        $rows = [];
        for ($i = 0; $i < 501; $i++) {
            $rows[] = [
                'press_source_id' => $this->source->id, 'guid_hash' => hash('sha256', "g$i"), 'url_hash' => hash('sha256', "u$i"),
                'title' => "Bulk $i (example)", 'url' => "https://{$this->source->siteHost()}/a/$i", 'status' => PressItem::WAITING,
                'published_at' => '2027-01-01 00:00:00', 'found_at' => '2027-01-01 00:00:00',
            ];
        }
        foreach (array_chunk($rows, 100) as $part) {
            DB::table('press_items')->insert($part);
        }
        $keep = $this->item(PressItem::WAITING, ['found_at' => '2027-06-01 00:00:00']);

        $output = $this->runJob('2027-06-01 00:00:00');

        $this->assertStringContainsString('Deleted 501 old press headline(s): 501 waiting', $output);
        $this->assertSame(1, PressItem::count());
        $this->assertTrue($this->exists($keep));
        $this->assertSame(501, (int) ContentLog::query()->sole()->item_id);
    }

    public function test_removing_a_source_deletes_its_headlines(): void
    {
        $item = $this->item(PressItem::SHOWN, ['published_at' => '2027-06-01 00:00:00']);
        $this->source->delete();

        $this->assertFalse($this->exists($item));
    }

    public function test_both_commands_are_scheduled_daily(): void
    {
        foreach (['ern:delete-old-press', 'ern:delete-old-stop-links'] as $name) {
            $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command ?? '', $name));
            $this->assertNotNull($event, $name);
            $this->assertSame('0 0 * * *', $event->expression);
        }
    }
}
