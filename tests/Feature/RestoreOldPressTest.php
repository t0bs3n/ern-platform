<?php

namespace Tests\Feature;

use App\Database\DigestStopLink;
use App\Models\PressItem;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\MakesPressItems;
use Tests\TestCase;

/** R6-09: a restore runs both daily rules, so rows that ran out since the backup do not come back. Invented data only. */
class RestoreOldPressTest extends TestCase
{
    use DatabaseMigrations;
    use MakesPressItems;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('backups');
    }

    public function test_a_restore_deletes_headlines_and_stop_links_that_ran_out_since_the_backup(): void
    {
        $this->travelTo('2027-03-01 10:00:00');
        $source = $this->makeSource();
        $member = User::factory()->create();
        $dueWaiting = $this->makeItem($source, ['status' => PressItem::WAITING, 'found_at' => '2027-03-01 09:00:00']);
        $dueShown = $this->makeItem($source, ['status' => PressItem::SHOWN, 'published_at' => '2027-03-01 09:00:00']);
        $freshShown = $this->makeItem($source, ['status' => PressItem::SHOWN, 'published_at' => '2027-12-01 09:00:00']);
        $dueLink = DigestStopLink::issue($member);
        $freshLink = DigestStopLink::issue($member);
        DB::table('digest_stop_links')->where('token_hash', hash('sha256', $freshLink))->update(['created_at' => '2027-10-01 10:00:00']);
        $this->artisan('ern:backup-database')->assertSuccessful();
        $file = collect(Storage::disk('backups')->files())->sort()->last();

        // The nights of the daily jobs were missed: the backup still holds the rows, which are past their limit by the restore.
        $this->travelTo('2028-03-02 10:00:00');
        $buffer = new BufferedOutput;
        $this->assertSame(0, Artisan::call('ern:restore-backup', ['file' => $file], $buffer));

        $this->assertFalse(PressItem::query()->whereKey($dueWaiting->id)->exists());
        $this->assertFalse(PressItem::query()->whereKey($dueShown->id)->exists());
        $this->assertTrue(PressItem::query()->whereKey($freshShown->id)->exists());
        $this->assertFalse(DB::table('digest_stop_links')->where('token_hash', hash('sha256', $dueLink))->exists());
        $this->assertTrue(DB::table('digest_stop_links')->where('token_hash', hash('sha256', $freshLink))->exists());
        $this->assertStringNotContainsString($dueShown->title, $buffer->fetch());
    }
}
