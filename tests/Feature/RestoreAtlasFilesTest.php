<?php

namespace Tests\Feature;

use App\Atlas\AtlasFiles;
use App\Atlas\BuildStatus;
use App\Models\Publication;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesAtlas;
use Tests\TestCase;

/** R9-15: a restore takes the files of the atlas away; the first minute afterwards makes new ones. */
class RestoreAtlasFilesTest extends TestCase
{
    use DatabaseMigrations;
    use MakesAtlas;

    public function test_a_restore_drops_the_files_before_the_site_opens(): void
    {
        Storage::fake('backups');
        Storage::fake('local');
        $this->travelTo('2026-12-24 04:30:00');
        $this->publication(['title' => 'An invented work']);
        $this->built();
        $this->artisan('ern:backup-database')->assertSuccessful();
        $file = collect(Storage::disk('backups')->files())->sort()->last();
        $this->travel(5)->minutes();
        $this->publication(['title' => 'A work after the backup']);
        $build = $this->built();

        $this->travel(1)->minutes();
        $open = null;
        DB::listen(function ($query) use (&$open): void {
            // The first clean-up after the migrations: the site is still closed.
            if ($open === null && app()->isDownForMaintenance() && str_contains($query->sql, 'delete from') && str_contains($query->sql, 'researchers')) {
                $open = BuildStatus::current() ?? '';
            }
        });
        $this->assertSame(0, Artisan::call('ern:restore-backup', ['file' => $file]), Artisan::output());

        $this->assertSame('', $open, 'Closed before the site opened.');
        $this->assertNull(BuildStatus::current());
        $this->assertFalse(AtlasFiles::exists($build));
        $this->build(quick: true);
        $this->assertSame(['An invented work'], array_column($this->file('works'), 0));
        $this->assertSame(1, Publication::query()->count());
    }
}
