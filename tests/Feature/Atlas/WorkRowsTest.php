<?php

namespace Tests\Feature\Atlas;

use App\Atlas\WorkRows;
use App\Models\Publication;
use App\Models\Researcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R9-09: the bulk form of the setters refuses what the setters refuse. */
class WorkRowsTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string, list<mixed>}> */
    public static function wrong(): array
    {
        return [
            'unknown topic' => ['topics', ['sleep']],
            'capitals' => ['topics', ['Mental-Health']],
            'four topics' => ['topics', ['is-it-a-sport', 'health-and-exercise', 'mental-health', 'teams-and-coaching']],
            'unknown theme' => ['themes', ['Sleep']],
            'small country' => ['countries', ['de']],
            'number' => ['countries', [1]],
        ];
    }

    /** @param  list<mixed>  $values */
    #[DataProvider('wrong')]
    public function test_both_forms_refuse_the_same(string $kind, array $values): void
    {
        $work = Publication::factory()->create();
        $refused = 0;
        foreach ([fn () => $work->{'set'.ucfirst($kind)}($values), fn () => WorkRows::insert('publication', $kind, [$work->id => $values])] as $form) {
            try {
                $form();
            } catch (InvalidArgumentException) {
                $refused++;
            }
        }
        $this->assertSame(2, $refused);
        $this->assertSame(0, DB::table(WorkRows::KINDS[$kind][0])->count());
    }

    public function test_nobody_who_objected_is_connected_and_an_unknown_person_stops_everything(): void
    {
        [$a, $b] = Researcher::factory()->count(2)->create()->all();
        $a->forceFill(['state' => Researcher::OBJECTED, 'objected_at' => now()])->save();
        $works = Publication::factory()->count(2)->create();

        $this->assertSame(['connected' => 2, 'left_out' => 1], WorkRows::people('publication', [$works[0]->id => [$a->id, $b->id, $b->id], $works[1]->id => [$b->id]]));
        $this->assertSame([[$b->id, 1]], $works[0]->researchers->map(fn ($p) => [$p->id, (int) $p->pivot->position])->all());

        DB::table('work_researchers')->delete();
        try {
            WorkRows::people('publication', [$works[0]->id => [$b->id], $works[1]->id => [999999]]);
            $this->fail('An unknown person was accepted.');
        } catch (InvalidArgumentException) {
            $this->assertSame(0, DB::table('work_researchers')->count());
        }
        $this->assertSame(['connected' => 0, 'left_out' => 0], WorkRows::people('publication', []));
    }

    public function test_the_mark_starts_as_off_and_stays_inside(): void
    {
        foreach (['publications', 'conference_abstracts'] as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'people_by_hand'));
        }
        $work = Publication::factory()->create()->fresh();
        $this->assertFalse($work->people_by_hand);
        $this->assertArrayNotHasKey('people_by_hand', $work->toArray());
    }
}
