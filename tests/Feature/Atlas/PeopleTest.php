<?php

namespace Tests\Feature\Atlas;

use App\Atlas\People;
use App\Models\ConferenceAbstract;
use App\Models\Publication;
use App\Models\Researcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** R9-08: who is public in the atlas. */
class PeopleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // An objection throws the files of the atlas away.
        Storage::fake('local');
    }

    public function test_three_public_works_are_not_public_and_four_are(): void
    {
        $three = Researcher::factory()->withWorks(3)->create();
        $four = Researcher::factory()->withWorks(4)->create();

        $this->assertSame([$four->id], People::public()->pluck('researchers.id')->all());
        $this->assertSame(4, People::public()->first()->public_works);
        $this->assertSame(1, People::public()->count());
        $this->assertTrue(People::isPublic($four));
        $this->assertFalse(People::isPublic($three));

        Publication::factory()->open()->create()->setPeople([$three->id]);
        $this->assertTrue(People::isPublic($three), 'A work "Not reviewed yet" is public and counts.');
    }

    public function test_held_and_objected_people_are_not_public(): void
    {
        $held = Researcher::factory()->held()->withWorks(5)->create();
        $objected = Researcher::factory()->withWorks(5)->create();
        $objected->forceFill(['state' => Researcher::OBJECTED, 'objected_at' => now()])->save();
        // Either mark alone is enough, even if something wrote past the model.
        $marked = Researcher::factory()->withWorks(5)->create();
        Researcher::query()->whereKey($marked->id)->update(['objected_at' => now()]);

        $this->assertSame(0, People::public()->count());
        $this->assertFalse(People::isPublic($held));
        $this->assertFalse(People::isPublic($objected));
        $this->assertFalse(People::isPublic($marked));
        $this->expectException(\InvalidArgumentException::class);
        Publication::factory()->create()->setPeople([$marked->id]);
    }

    public function test_hidden_unclear_out_and_merged_works_do_not_count(): void
    {
        $person = Researcher::factory()->withWorks(3)->create();
        $merged = Publication::factory()->create();
        $merged->forceFill(['status' => Publication::MERGED, 'merged_into_id' => $person->publications()->first()->id])->save();
        $hidden = Publication::factory()->hidden()->create();
        foreach ([$merged, $hidden, Publication::factory()->unclear()->create(), Publication::factory()->out()->create()] as $work) {
            $work->setPeople([$person->id]);
        }
        $this->assertFalse(People::isPublic($person));

        $hidden->forceFill(['status' => Publication::PUBLISHED])->save();
        $this->assertSame(4, People::find($person->slug)?->public_works);
    }

    public function test_abstracts_count_only_while_public_and_are_told_apart_from_a_publication_with_the_same_id(): void
    {
        $person = Researcher::factory()->withWorks(2)->create();
        $abstract = ConferenceAbstract::factory()->create(['status' => ConferenceAbstract::PUBLISHED]);
        $this->assertTrue(ConferenceAbstract::public()->whereKey($abstract->id)->exists());
        $abstract->setPeople([$person->id]);
        $this->assertFalse(People::isPublic($person));

        $twin = Publication::find($abstract->id) ?? Publication::factory()->create(['id' => $abstract->id]);
        $more = $person->publications()->whereKey($twin->id)->exists() ? Publication::factory()->create() : $twin;
        $more->setPeople([$person->id]);
        $this->assertSame(4, People::find($person->slug)?->public_works);

        $abstract->forceFill(['status' => ConferenceAbstract::DRAFT])->save();
        $this->assertFalse(People::isPublic($person));
    }

    public function test_find_answers_null_alike_for_unknown_held_objected_and_three_works(): void
    {
        $shown = Researcher::factory()->withWorks(4)->create(['name' => 'Alex Example', 'family_name' => 'Example']);
        $held = Researcher::factory()->held()->withWorks(4)->create();
        $objected = Researcher::factory()->objected()->create();
        $few = Researcher::factory()->withWorks(3)->create();

        $this->assertSame($shown->id, People::find('alex-example')?->id);
        foreach (['nobody', 'Alex-Example', 'alex-exämple', '', $held->slug, $objected->slug, $few->slug] as $slug) {
            $this->assertNull(People::find($slug), $slug);
        }
    }
}
