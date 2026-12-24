<?php

namespace Tests\Feature\Atlas;

use App\Enums\Role;
use App\Models\Publication;
use App\Models\Researcher;
use App\Models\User;
use Database\Seeders\VolumeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Support\MakesAtlas;
use Tests\TestCase;

/** R9-26: the pages with as many works as the real literature database has. Times depend on the machine, so the tests count queries and memory. */
class VolumeTest extends TestCase
{
    use MakesAtlas;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function queries(string $address, ?User $user = null): int
    {
        $count = 0;
        DB::listen(function () use (&$count): void {
            $count++;
        });
        ($user ? $this->actingAs($user) : $this)->get($address)->assertOk();

        return $count;
    }

    public function test_the_real_amounts(): void
    {
        $this->seed(VolumeSeeder::class);
        $this->assertSame([12300, 1300, 95000], [Publication::count(), Researcher::count(), DB::table('work_links')->count()]);

        $busy = DB::table('work_researchers')->select('researcher_id')->groupBy('researcher_id')->orderByRaw('count(*) desc')->value('researcher_id');
        // Each a little above what the page needs today.
        foreach (['/database' => 12, '/database?more=10' => 12, '/database?q=training' => 13, '/database/volume-2' => 4, '/atlas/topics/is-it-a-sport' => 9, '/atlas/people/volume-person-'.$busy => 12] as $address => $most) {
            $this->assertLessThanOrEqual($most, $this->queries($address), $address);
        }
        $member = User::where('email', 'volume@example.test')->sole();
        $this->assertLessThanOrEqual(30, $this->queries('/members/profile/data', $member));

        // 123 titles occur twice. The page shows the newest fifty.
        $lead = User::factory()->withRoles(Role::DatabaseLead)->create();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        // Another person: a session of its own.
        $this->flushSession();
        $count = 0;
        DB::listen(function () use (&$count): void {
            $count++;
        });
        $page = $this->actingAs($lead)->get('/admin/database/duplicates')->assertOk();
        $this->assertLessThanOrEqual(8, $count);
        $this->assertLessThan(64 * 1024 * 1024, memory_get_peak_usage() - $before);
        $this->assertSame(50, substr_count((string) $page->getContent(), 'Same title and '));

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $this->build(quick: true);
        // The target is 128 MB for the whole command, which takes 56. Here only what the build adds is measured.
        $this->assertLessThan(40 * 1024 * 1024, memory_get_peak_usage() - $before);
        $this->assertCount(9840, $this->file('works')['works'] ?? $this->file('works'));
    }

    public function test_the_seeder_refuses_outside_a_local_empty_database(): void
    {
        $this->publication();
        $this->seed(VolumeSeeder::class);
        $this->assertSame(1, Publication::count());
        $this->app->instance('env', 'staging');
        $this->expectException(RuntimeException::class);
        (new VolumeSeeder)->run();
    }
}
