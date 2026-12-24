<?php

namespace Tests\Feature\Database;

use App\Atlas\Objection;
use App\Atlas\PeopleDesk;
use App\Enums\Role;
use App\Models\Publication;
use App\Models\Researcher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** R9-13: a page that is older than the row decides nothing. */
class PeopleStalePageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->actingAs(User::factory()->withRoles(Role::DatabaseLead)->create());
    }

    private function held(): Researcher
    {
        return Researcher::factory()->held()->withWorks(2)->create(['name' => 'Alex Example', 'family_name' => 'Example']);
    }

    private function url(Researcher $person, string $step = ''): string
    {
        return '/admin/database/people/'.$person->id.$step;
    }

    public function test_a_missing_or_old_mark_changes_nothing_on_every_action(): void
    {
        $person = $this->held();
        $old = PeopleDesk::stamp($person);
        // Another work since the page was opened.
        Publication::factory()->create()->setPeople([$person->id]);
        $work = 'publication-'.$person->publications()->first()->id;

        foreach ([null, $old, ['a']] as $seen) {
            foreach (['/objection' => [], '/show' => [], '/separate' => ['do' => 'remove', 'works' => [$work]]] as $step => $fields) {
                $this->post($this->url($person, $step), $fields + ['seen' => $seen])->assertRedirect($this->url($person))->assertSessionHas('status', PeopleDesk::OLD_PAGE);
            }
        }
        $this->assertSame([Researcher::HELD, 3], [$person->fresh()->state, $person->publications()->count()]);
        $this->assertDatabaseCount('database_log', 0);
    }

    public function test_a_second_press_changes_nothing(): void
    {
        $person = $this->held();
        $seen = PeopleDesk::stamp($person);
        $this->post($this->url($person, '/show'), ['seen' => $seen]);
        $this->post($this->url($person, '/show'), ['seen' => $seen])->assertSessionHas('status', PeopleDesk::OLD_PAGE);
        $this->post($this->url($person, '/show'), ['seen' => PeopleDesk::stamp($person->fresh())])->assertSessionHas('status', PeopleDesk::OLD_PAGE);
        $this->assertDatabaseCount('database_log', 1);
    }

    public function test_a_new_objection_since_the_page_opened_stops_show(): void
    {
        $person = $this->held();
        $seen = PeopleDesk::stamp($person);
        Objection::store(Researcher::factory()->create(['name' => 'A. Example', 'family_name' => 'Example']));
        $this->post($this->url($person, '/show'), ['seen' => $seen])->assertSessionHas('status', PeopleDesk::OLD_PAGE);
        $this->assertSame(Researcher::HELD, $person->fresh()->state);
    }

    public function test_nothing_lifts_or_moves_anything_after_an_objection(): void
    {
        $person = $this->held();
        $work = 'publication-'.$person->publications()->first()->id;
        Objection::store($person);
        $seen = PeopleDesk::stamp($person->fresh());
        $this->post($this->url($person, '/show'), ['seen' => $seen])->assertSessionHas('status', PeopleDesk::ALREADY_OUT);
        $this->post($this->url($person, '/separate'), ['seen' => $seen, 'do' => 'move', 'works' => [$work], 'name' => 'Alex Example', 'family_name' => 'Example'])
            ->assertSessionHas('status', PeopleDesk::ALREADY_OUT);
        $this->assertSame([Researcher::OBJECTED, 1, 0], [$person->fresh()->state, Researcher::count(), DB::table('work_researchers')->count()]);
        $this->assertDatabaseCount('database_log', 0);
    }

    /** Somebody else is quicker by a moment: the row is read again under the lock. */
    public function test_an_objection_between_reading_and_the_lock_wins(): void
    {
        $person = $this->held();
        $seen = PeopleDesk::stamp($person);
        $done = false;
        // The first read of the row is the one that finds the page.
        DB::listen(function ($query) use (&$done, $person): void {
            if (! $done && str_contains($query->sql, 'from "researchers"') || ! $done && str_contains($query->sql, 'from `researchers`')) {
                $done = true;
                Objection::store($person);
            }
        });
        $this->post($this->url($person, '/show'), ['seen' => $seen])->assertSessionHas('status', PeopleDesk::ALREADY_OUT);
        $this->assertSame(Researcher::OBJECTED, $person->fresh()->state);
    }
}
