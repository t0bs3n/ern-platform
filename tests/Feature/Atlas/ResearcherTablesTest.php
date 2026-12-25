<?php

namespace Tests\Feature\Atlas;

use App\Models\Publication;
use App\Models\Researcher;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/** R9-08: the tables of the people, up and down and through a backup. Outside a transaction, as both need it. */
class ResearcherTablesTest extends TestCase
{
    use DatabaseMigrations;

    public function test_down_and_up_on_filled_tables_leave_the_works_alone(): void
    {
        Researcher::factory()->withWorks(2)->create();
        // With the later files that point to a person: MariaDB does not drop a table that another one points to.
        $file = ['--path' => [
            'database/migrations/2027_02_06_100000_create_researcher_tables.php',
            'database/migrations/2027_02_09_100000_add_atlas_to_publication_reports.php',
            'database/migrations/2027_02_10_100000_add_researcher_id_to_users.php',
            'database/migrations/2027_02_13_100000_add_released_at_to_researchers.php',
        ], '--force' => true];

        Artisan::call('migrate:rollback', $file);
        $this->assertFalse(Schema::hasTable('researchers') || Schema::hasTable('work_researchers'));
        $this->assertSame(2, Publication::count());

        Artisan::call('migrate', ['--force' => true]);
        $this->assertTrue(Schema::hasColumns('researchers', ['family_name', 'match_name', 'state', 'objected_at', 'released_at']));
        $person = Researcher::factory()->withWorks(1)->create();
        $person->delete();
        $this->assertSame(0, DB::table('work_researchers')->count());
    }

    public function test_a_backup_keeps_people_letter_for_letter_and_a_restore_cleans_up(): void
    {
        Storage::fake('backups');
        $this->travelTo('2027-03-01 10:00:00');
        $kept = Researcher::factory()->withWorks(2)->create(['name' => 'Søren Ørbekk 見本', 'family_name' => 'Ørbekk 見本']);
        $old = Researcher::factory()->create(['name' => 'Zebulon Quillfeather']);
        $objected = Researcher::factory()->objected()->create();
        $rows = fn () => [DB::table('researchers')->where('id', $kept->id)->get()->toJson(), DB::table('work_researchers')->orderBy('work_id')->get()->toJson()];
        $before = $rows();
        $this->artisan('ern:backup-database')->assertSuccessful();
        $file = collect(Storage::disk('backups')->files())->sort()->last();

        $this->travelTo('2027-08-01 10:00:00');
        DB::table('researchers')->delete();
        $buffer = new BufferedOutput;
        $this->assertSame(0, Artisan::call('ern:restore-backup', ['file' => $file], $buffer));

        $this->assertSame($before, $rows());
        $this->assertNull(Researcher::find($old->id));
        $this->assertSame(Researcher::OBJECTED, Researcher::find($objected->id)?->state);
        $this->assertStringNotContainsString('Quillfeather', $buffer->fetch());
    }
}
