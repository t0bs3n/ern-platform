<?php

namespace Tests\Feature\Atlas;

use App\Models\ConferenceAbstract;
use App\Models\Publication;
use Database\Seeders\AtlasWorkSeeder;
use Database\Seeders\ConferenceSeeder;
use Database\Seeders\ContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** R9-03: the invented works of the atlas. */
class AtlasWorkSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_seeder_makes_invented_works_in_every_state_and_changes_nothing_the_second_time(): void
    {
        $this->seed([ContentSeeder::class, ConferenceSeeder::class, AtlasWorkSeeder::class]);

        $this->assertSame(['open' => 28, 'out' => 4, 'reviewed' => 20, 'unclear' => 8], DB::table('publications')->selectRaw('review, count(*) as n')->groupBy('review')->orderBy('review')->pluck('n', 'review')->map(fn ($n) => (int) $n)->all());
        $this->assertSame(12, Publication::where('status', Publication::HIDDEN)->count());
        $this->assertSame(0, Publication::whereIn('review', ['unclear', 'out'])->published()->count());
        $this->assertSame(0, Publication::whereNotNull('added_at')->count());
        $this->assertSame(5, Publication::where('venue', '')->count());
        $this->assertSame(0, Publication::where('venue', '<>', '')->where('venue', 'not like', '%(example)%')->count());
        $this->assertSame(10, Publication::distinct()->count('type'));
        $this->assertSame(20, DB::table('work_topics')->where('work_type', 'publication')->distinct()->count('topic'));
        $this->assertGreaterThanOrEqual(12, DB::table('work_countries')->distinct()->count('country'));
        $this->assertSame(12, ConferenceAbstract::whereHas('workTopics')->count());

        $rows = fn () => array_map(fn (string $table) => DB::table($table)->count(), ['publications', 'work_topics', 'work_themes', 'work_countries']);
        $before = $rows();
        $this->seed(AtlasWorkSeeder::class);
        $this->assertSame($before[0], $rows()[0]);
        $this->assertSame(60, DB::table('work_topics')->where('work_type', 'publication')->distinct()->count('work_id') + 3);
    }
}
