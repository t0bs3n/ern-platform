<?php

namespace Tests\Feature\Database;

use App\Atlas\BuildStatus;
use App\Atlas\PeopleDesk;
use App\Enums\Role;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\Publication;
use App\Models\Researcher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\MakesLiteratureFiles;
use Tests\TestCase;

/** R9-13: "These works are by somebody else". */
class SeparateWorksTest extends TestCase
{
    use MakesLiteratureFiles;
    use RefreshDatabase;

    private Researcher $alex;

    /** @var list<Publication> */
    private array $works;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->actingAs(User::factory()->withRoles(Role::DatabaseLead)->create());
        $this->alex = Researcher::factory()->create(['name' => 'Alex Example', 'family_name' => 'Example']);
        $this->works = Publication::factory()->count(3)->create(['authors' => 'Sample, K., & Example, A.'])->all();
        foreach ($this->works as $work) {
            $work->setPeople([$this->alex->id]);
        }
    }

    /** @param  array<string, mixed>  $fields */
    private function separate(array $works, string $do = 'remove', array $fields = []): TestResponse
    {
        return $this->from('/admin/database/people/'.$this->alex->id)->post('/admin/database/people/'.$this->alex->id.'/separate', $fields + [
            'seen' => PeopleDesk::stamp($this->alex->fresh()), 'do' => $do, 'works' => array_map(fn ($work) => is_string($work) ? $work : 'publication-'.$work->id, $works),
            'name' => 'Alex Example', 'family_name' => 'Example', 'institution' => 'Test Institute (example)',
        ]);
    }

    /** @return list<int> */
    private function peopleOf(Publication|ConferenceAbstract $work): array
    {
        return $work->fresh()->researchers()->pluck('researchers.id')->all();
    }

    public function test_remove_takes_only_the_ticked_works_and_keeps_the_author_line(): void
    {
        $this->separate([$this->works[0]])->assertRedirect('/admin/database/people/'.$this->alex->id)->assertSessionHas('status', 'Removed from this person: 1 work.');
        $this->assertSame([[], [$this->alex->id]], [$this->peopleOf($this->works[0]), $this->peopleOf($this->works[1])]);
        $work = $this->works[0]->fresh();
        $this->assertSame(['Sample, K., & Example, A.', true], [$work->authors, (bool) $work->people_by_hand]);
        $this->assertFalse((bool) $this->works[1]->fresh()->people_by_hand);
        $this->assertDatabaseHas('database_log', ['action' => 'person_unlinked', 'detail' => 'person '.$this->alex->id.', 1 work']);
        $this->assertDatabaseHas('system_values', ['key' => BuildStatus::STALE_AT]);
    }

    public function test_move_makes_a_new_person_with_the_works(): void
    {
        $response = $this->separate([$this->works[0], $this->works[2]], 'move');
        $new = Researcher::query()->whereKeyNot($this->alex->id)->sole();
        $response->assertRedirect('/admin/database/people/'.$new->id)->assertSessionHas('status', 'Moved to a new person: 2 works.');
        $this->assertSame(['Alex Example', 'alex-example-2', 'Test Institute (example)', Researcher::SHOWN, null], [$new->name, $new->slug, $new->institution, $new->state, $new->literature_key]);
        $this->assertSame([[$new->id], [$this->alex->id], [$new->id]], array_map($this->peopleOf(...), $this->works));
        $this->assertSame('Sample, K., & Example, A.', $this->works[0]->fresh()->authors);
        $this->assertDatabaseHas('database_log', ['action' => 'person_unlinked', 'detail' => 'person '.$this->alex->id.' to person '.$new->id.', 2 works']);
    }

    public function test_co_authors_and_positions_stay(): void
    {
        [$kim, $sam] = Researcher::factory()->count(2)->create()->all();
        $this->works[0]->setPeople([$kim->id, $this->alex->id, $sam->id]);
        $this->works[1]->setPeople([$sam->id, $this->alex->id, $kim->id]);
        $this->separate([$this->works[0]], 'move');
        $new = Researcher::query()->latest('id')->firstOrFail();
        $this->assertSame([$kim->id, $new->id, $sam->id], $this->peopleOf($this->works[0]));
        $this->separate([$this->works[1]]);
        $this->assertSame([$sam->id, $kim->id], $this->peopleOf($this->works[1]));
    }

    public function test_a_later_import_does_not_undo_it(): void
    {
        $this->imported('people', [$this->person(['name' => 'Jo Tester', 'family_name' => 'Tester'])]);
        $rows = [$this->work(['people' => 'p1001']), $this->work(['literature_id' => 'w00002', 'title' => 'Another invented study', 'people' => 'p1001'])];
        $this->imported('works', $rows);
        $this->alex = $this->p('p1001');
        $this->separate([$this->w('w00001')]);
        $this->imported('works', [array_merge($rows[0], ['citations' => '14']), $rows[1]]);
        $this->assertSame([[], [$this->alex->id]], [$this->peopleOf($this->w('w00001')), $this->peopleOf($this->w('w00002'))]);
        $this->assertSame(14, $this->w('w00001')->citations);
    }

    public function test_abstracts_too_and_a_publication_with_the_same_id_stays(): void
    {
        $conference = Conference::factory()->create(['status' => Conference::UPCOMING]);
        $abstract = ConferenceAbstract::factory()->published()->create(['id' => $this->works[0]->id, 'conference_id' => $conference->id]);
        $abstract->setPeople([$this->alex->id]);
        $this->get('/admin/database/people/'.$this->alex->id)->assertSee($abstract->title);
        $this->separate(['abstract-'.$abstract->id])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame([[], [$this->alex->id]], [$this->peopleOf($abstract), $this->peopleOf($this->works[0])]);
        $this->assertTrue((bool) $abstract->fresh()->people_by_hand);
    }

    public function test_a_new_person_whose_name_fits_an_objection_is_held(): void
    {
        Researcher::factory()->objected()->create(['name' => 'Kim Outperson', 'family_name' => 'Outperson']);
        $this->separate([$this->works[0]], 'move', ['name' => 'K. Outperson', 'family_name' => 'Outperson'])
            ->assertSessionHas('status', 'Moved to a new person, who stays hidden: the name fits somebody who does not want to be listed. Look under To check.');
        $this->assertSame(Researcher::HELD, Researcher::query()->where('name', 'K. Outperson')->sole()->state);
    }

    public function test_all_works_none_foreign_or_too_many_are_refused(): void
    {
        $foreign = Publication::factory()->create();
        $this->separate($this->works)->assertSessionHasErrors(['works' => 'Leave at least one work with this person.']);
        $this->separate([])->assertSessionHasErrors(['works' => 'Tick at least one work.']);
        $this->separate(['publication-0'])->assertSessionHasErrors(['works' => 'Tick at least one work.']);
        $this->separate(["publication-1' or 1=1"])->assertSessionHasErrors('works');
        $this->separate(array_map(fn (int $n) => 'publication-'.$n, range(1, 201)))->assertSessionHasErrors(['works' => 'Tick at most 200 works at a time.']);
        $this->separate([$this->works[0]], 'something')->assertSessionHasErrors('do');
        $this->separate([$this->works[0], $foreign])->assertSessionHas('status', PeopleDesk::OLD_PAGE);
        $this->assertSame(3, $this->alex->publications()->count());
        $this->assertSame(1, Researcher::count());
        $this->assertDatabaseCount('database_log', 0);
    }

    public function test_a_draft_abstract_counts_as_a_work_that_stays_but_cannot_be_taken(): void
    {
        $draft = ConferenceAbstract::factory()->create();
        $draft->setPeople([$this->alex->id]);
        $this->separate(['abstract-'.$draft->id])->assertSessionHas('status', PeopleDesk::OLD_PAGE);
        $this->separate($this->works)->assertSessionHasNoErrors()->assertSessionHas('status', 'Removed from this person: 3 works.');
        $this->assertSame([$this->alex->id], $this->peopleOf($draft));
    }

    public function test_a_title_or_comma_in_the_name_is_refused(): void
    {
        foreach (['Dr. Alex Example', 'Example, Alex', '', '123'] as $name) {
            $this->separate([$this->works[0]], 'move', ['name' => $name])
                ->assertSessionHasErrors(['name' => 'Enter the name without a title and without a comma, for example Alex Example.']);
        }
        $this->separate([$this->works[0]], 'move', ['family_name' => ' '])->assertSessionHasErrors(['family_name' => 'Enter the family name.']);
        $this->separate([$this->works[0]], 'move', ['name' => ['a'], 'institution' => str_repeat('a', 201)])->assertSessionHasErrors(['name', 'institution']);
        $this->assertSame(1, Researcher::count());
        // The ticks and the fields are still there.
        $this->get('/admin/database/people/'.$this->alex->id)->assertOk()->assertSee('id="f-publication-'.$this->works[0]->id.'" name="works[]" value="publication-'.$this->works[0]->id.'" checked', false);
    }
}
