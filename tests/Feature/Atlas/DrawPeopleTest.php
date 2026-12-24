<?php

namespace Tests\Feature\Atlas;

use App\Atlas\AtlasFiles;
use App\Atlas\BuildFailed;
use App\Atlas\BuildStatus;
use App\Atlas\Objection;
use App\Atlas\PeopleLayout;
use App\Models\Researcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesAtlas;
use Tests\TestCase;

/** R9-16: the nightly run stores the places of the people, and the files carry them. */
class DrawPeopleTest extends TestCase
{
    use MakesAtlas;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo('2026-12-24 04:30:00');
    }

    /** @return array{?float, ?float} */
    private function placeOf(Researcher $person): array
    {
        return [$person->fresh()->map_x, $person->fresh()->map_y];
    }

    public function test_the_night_gives_every_public_person_a_place_and_nobody_else(): void
    {
        $alex = $this->person('Alex Example');
        $kim = $this->person('Kim Sample');
        $few = $this->person('Robin Few', 3);
        $held = Researcher::factory()->held()->withWorks(4)->create();
        $out = $this->person('Sam Out');
        Objection::store($out);
        $this->built();

        $this->assertSame([[null, null], [null, null], [null, null]], [$this->placeOf($few), $this->placeOf($held), $this->placeOf($out)]);
        $this->assertNotContains(null, [...$this->placeOf($alex), ...$this->placeOf($kim)]);
        $this->assertNotSame($this->placeOf($alex), $this->placeOf($kim));
        $file = collect($this->file('meta')['people'])->mapWithKeys(fn (array $person) => [$person[0] => [(float) $person[2], (float) $person[3]]])->all();
        $this->assertEquals(['Alex Example' => $this->placeOf($alex), 'Kim Sample' => $this->placeOf($kim)], $file);
    }

    public function test_only_public_works_bring_two_people_together(): void
    {
        $people = array_map(fn (int $number) => $this->person('Alex Example '.$number), range(1, 12));
        $public = $this->publication();
        $public->setPeople([$people[0]->id, $people[11]->id]);
        $draw = new class extends PeopleLayout
        {
            /** @var list<array{int, int, int}> */
            public array $seen = [];

            public function places(array $stored, array $links): array
            {
                $this->seen = $links;

                return parent::places($stored, $links);
            }
        };
        $this->publication([], ['status' => 'hidden'])->setPeople([$people[1]->id, $people[2]->id]);
        $few = $this->person('Robin Few', 1);
        $this->publication()->setPeople([$people[3]->id, $few->id]);
        $this->assertSame(12, $draw->run());
        $this->assertSame([[$people[0]->id, $people[11]->id, 1]], $draw->seen);
    }

    public function test_the_place_does_not_touch_the_day_of_the_last_change(): void
    {
        $person = $this->person('Alex Example');
        $before = $person->fresh()->updated_at;
        $this->travel(5)->days();
        $this->built();
        $this->assertNotNull($person->fresh()->map_x);
        $this->assertEquals($before, $person->fresh()->updated_at);
    }

    public function test_a_run_in_the_daytime_uses_the_stored_places_but_makes_the_first_drawing(): void
    {
        $alex = $this->person('Alex Example');
        $this->buildInTheDay();
        $place = $this->placeOf($alex);
        $this->assertNotNull($place[0]);

        $kim = $this->person('Kim Sample');
        $this->buildInTheDay();
        $this->assertSame([$place, [null, null]], [$this->placeOf($alex), $this->placeOf($kim)]);
        $this->assertSame(['Alex Example', 'Kim Sample'], array_column($this->file('meta')['people'], 0));
        $this->travel(1)->days();
        $this->built();
        $this->assertNotNull($this->placeOf($kim)[0]);
    }

    public function test_somebody_who_objects_while_it_draws_gets_no_place(): void
    {
        $alex = $this->person('Alex Example');
        $kim = $this->person('Kim Sample');
        $draw = new class($alex) extends PeopleLayout
        {
            public function __construct(private readonly Researcher $person)
            {
                parent::__construct();
            }

            public function places(array $stored, array $links): array
            {
                Objection::store($this->person);

                return parent::places($stored, $links);
            }
        };
        $this->assertSame(1, $draw->run());
        $this->assertSame([null, null], $this->placeOf($alex));
        $this->assertNotNull($this->placeOf($kim)[0]);
    }

    public function test_a_problem_with_the_drawing_does_not_stop_the_files(): void
    {
        $this->person('Alex Secretname');
        DB::listen(function ($query): void {
            if (str_contains($query->sql, 'update') && str_contains($query->sql, 'map_x')) {
                throw new \RuntimeException('Alex Secretname');
            }
        });
        $log = Log::spy();
        $this->built();
        $person = $this->file('meta')['people'][0];
        $this->assertSame(['Alex Secretname', null, null], [$person[0], $person[2], $person[3]]);
        $log->shouldHaveReceived('error')->once()->with('The people of the atlas could not be drawn (RuntimeException).');
    }

    public function test_nothing_is_stored_when_the_site_was_closed_meanwhile(): void
    {
        $person = $this->person('Alex Example');
        $draw = new class extends PeopleLayout
        {
            public function places(array $stored, array $links): array
            {
                app()->maintenanceMode()->activate([]);

                return parent::places($stored, $links);
            }
        };
        try {
            $draw->run();
            $this->fail('A closed site must stop it.');
        } catch (BuildFailed $e) {
            $this->assertSame('closed', $e->getMessage());
        } finally {
            app()->maintenanceMode()->deactivate();
        }
        $this->assertSame([null, null], $this->placeOf($person));
    }

    public function test_a_night_without_a_change_moves_nobody_and_a_new_work_together_draws_again(): void
    {
        $people = array_map(fn (int $number) => $this->person('Alex Example '.$number), range(1, 8));
        $this->assertSame(8, (new PeopleLayout)->run());
        $before = array_map($this->placeOf(...), $people);
        $draw = new class extends PeopleLayout
        {
            public int $drawn = 0;

            public function places(array $stored, array $links): array
            {
                $this->drawn++;

                return parent::places($stored, $links);
            }
        };
        $this->assertSame([0, 0], [$draw->run(), $draw->drawn]);
        $this->assertSame($before, array_map($this->placeOf(...), $people));

        $this->publication()->setPeople([$people[0]->id, $people[7]->id]);
        $draw->run();
        $this->assertSame(1, $draw->drawn);
        // Somebody without a place is drawn, also when the people are the same.
        DB::table('researchers')->where('id', $people[2]->id)->update(['map_x' => null, 'map_y' => null]);
        $draw->run();
        $this->assertSame(2, $draw->drawn);
        $this->assertNotNull($this->placeOf($people[2])[0]);
    }

    public function test_no_files_are_made_when_the_site_closed_while_it_drew(): void
    {
        $this->person('Alex Example');
        $this->app->bind(PeopleLayout::class, fn () => new class extends PeopleLayout
        {
            public function places(array $stored, array $links): array
            {
                app()->maintenanceMode()->activate([]);

                return parent::places($stored, $links);
            }
        });
        try {
            [$code, $output] = $this->build();
        } finally {
            app()->maintenanceMode()->deactivate();
        }
        $this->assertSame(0, $code);
        $this->assertStringContainsString('The site was closed meanwhile. No files were made.', $output);
        $this->assertNull(BuildStatus::current());
        $this->assertNull(BuildStatus::failingSince());
        $this->assertSame([], AtlasFiles::folders());
    }
}
