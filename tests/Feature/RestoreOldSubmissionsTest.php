<?php

namespace Tests\Feature;

use App\Models\Conference;
use App\Models\Submission;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/** R5-18: a restore runs the daily rule for submissions, so rows that ran out of their keeping period since the backup do not come back. Invented data only. */
class RestoreOldSubmissionsTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('backups');
    }

    public function test_a_restore_deletes_submissions_that_ran_out_since_the_backup(): void
    {
        $this->travelTo('2027-03-01 10:00:00');
        $ends = Conference::factory()->create(['status' => Conference::UPCOMING, 'start_date' => '2027-03-08', 'end_date' => '2027-03-10']);
        $later = Conference::factory()->create(['status' => Conference::UPCOMING, 'start_date' => '2028-03-08', 'end_date' => '2028-03-10']);
        $due = Submission::factory()->for($ends)->create();
        $stays = Submission::factory()->for($later)->create();
        $this->artisan('ern:backup-database')->assertSuccessful();
        $file = collect(Storage::disk('backups')->files())->sort()->last();

        // Night of the daily job is missed: the backup still holds the row, which is past its limit by the time of the restore.
        $this->travelTo('2027-09-01 10:00:00');
        $buffer = new BufferedOutput;
        $this->assertSame(0, Artisan::call('ern:restore-backup', ['file' => $file], $buffer));

        $this->assertFalse(Submission::query()->whereKey($due->id)->exists());
        $this->assertTrue(Submission::query()->whereKey($stays->id)->exists());
        $this->assertStringNotContainsString($due->email, $buffer->fetch());
    }
}
