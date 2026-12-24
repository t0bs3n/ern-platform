<?php

namespace Tests\Feature\Atlas;

use App\Atlas\People;
use App\Atlas\PublicWorks;
use App\Models\Publication;
use App\Models\Researcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R9-15: which works are in the atlas. */
class PublicWorksTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_published_reviewed_or_open_works_are_public(): void
    {
        $reviewed = Publication::factory()->create();
        $open = Publication::factory()->open()->create();
        Publication::factory()->hidden()->create();
        Publication::factory()->unclear()->create();
        Publication::factory()->out()->create();
        Publication::factory()->create()->forceFill(['status' => Publication::MERGED, 'merged_into_id' => $open->id])->save();

        $this->assertSame([$reviewed->id, $open->id], PublicWorks::publications()->orderBy('id')->pluck('id')->all());
    }

    public function test_a_published_row_marked_unclear_or_out_is_not_public_and_counts_for_nobody(): void
    {
        $person = Researcher::factory()->withWorks(4)->create();
        $this->assertTrue(People::isPublic($person));

        // No code writes this. If something ever does, it stays inside.
        foreach ([Publication::UNCLEAR, Publication::OUT] as $review) {
            Publication::query()->whereKey($person->publications()->first()->id)->update(['review' => $review]);
            $this->assertSame(3, PublicWorks::publications()->count());
            $this->assertFalse(People::isPublic($person));
        }
    }
}
