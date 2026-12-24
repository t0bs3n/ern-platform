<?php

namespace Tests\Feature\Atlas;

use App\Atlas\People;
use App\Models\Publication;
use App\Models\Researcher;
use Database\Seeders\AtlasWorkSeeder;
use Database\Seeders\ResearcherSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ResearcherSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_forty_invented_people_in_every_state_and_no_change_the_second_time(): void
    {
        $this->seed([AtlasWorkSeeder::class, ResearcherSeeder::class]);

        $this->assertSame(40, Researcher::count());
        $this->assertSame([1, 1], [Researcher::where('state', Researcher::HELD)->count(), Researcher::where('state', Researcher::OBJECTED)->count()]);
        $this->assertSame(0, Researcher::whereNotNull('institution')->where('institution', 'not like', '%(example)')->count());
        $this->assertSame(0, Researcher::whereNotNull('orcid')->where('orcid', 'not like', '9999-%')->count());
        $this->assertGreaterThanOrEqual(12, People::public()->count());

        // Two people with one name: one with four works of which one is hidden, one with exactly three. Neither is public.
        $twins = Researcher::where('name', 'Robin Fernhollow')->orderBy('id')->get();
        $this->assertSame(['robin-fernhollow', 'robin-fernhollow-2'], $twins->pluck('slug')->all());
        $this->assertSame([[4, 3], [3, 3]], $twins->map(fn (Researcher $p) => [$p->publications()->count(), $p->publications()->published()->count()])->all());

        $objected = Researcher::where('state', Researcher::OBJECTED)->sole();
        $this->assertSame([0, null], [$objected->publications()->count(), $objected->institution]);
        $this->assertSame(5, Publication::where('authors', 'like', '%Silverquist, R.%')->whereDoesntHave('researchers', fn ($q) => $q->where('family_name', 'Silverquist'))->count());

        $rows = fn () => [Researcher::orderBy('id')->get()->toJson(), DB::table('work_researchers')->orderBy('work_id')->orderBy('position')->get()->toJson()];
        $before = $rows();
        $this->seed(ResearcherSeeder::class);
        $this->assertSame($before, $rows());
    }
}
