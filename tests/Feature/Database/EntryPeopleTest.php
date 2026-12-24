<?php

namespace Tests\Feature\Database;

use App\Atlas\BuildStatus;
use App\Atlas\EntryPeople;
use App\Atlas\Objection;
use App\Database\ReviewList;
use App\Enums\Role;
use App\Models\Publication;
use App\Models\Researcher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** R9-13: "People in the atlas" in the editor of an entry. */
class EntryPeopleTest extends TestCase
{
    use RefreshDatabase;

    private Publication $work;

    private Researcher $alex;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->actingAs(User::factory()->withRoles(Role::DatabaseLead)->create());
        $this->work = Publication::factory()->create(['authors' => 'Sample, K., Example, A. B., & Müllfeld, J.', 'doi' => '10.1234/people.example', 'url' => null, 'venue' => 'Journal of Invented Studies (example)']);
        $this->alex = Researcher::factory()->create(['name' => 'Alex Example', 'family_name' => 'Example']);
    }

    /** @param  array<string, mixed>  $change */
    private function save(array $change = []): TestResponse
    {
        $work = $this->work->fresh();

        return $this->from('/admin/database/entries/'.$work->id)->put('/admin/database/entries/'.$work->id, $change + [
            'type' => $work->type, 'title' => $work->title, 'authors' => $work->authors, 'year' => $work->year, 'language' => $work->language,
            'venue' => $work->venue, 'doi' => $work->doi, 'url' => $work->url, 'open_access' => '0', 'topics' => $work->topicKeys(),
            EntryPeople::SEEN => EntryPeople::stamp($this->ids()),
        ])->assertRedirect();
    }

    /** @return list<int> */
    private function ids(): array
    {
        return $this->work->fresh()->researchers()->pluck('researchers.id')->all();
    }

    public function test_a_suggestion_is_never_ticked_and_never_saved_without_a_tick(): void
    {
        Researcher::factory()->held()->create(['name' => 'Kim Sample', 'family_name' => 'Sample']);
        $merged = Publication::factory()->create(['status' => Publication::MERGED]);
        foreach ([$merged, Publication::factory()->create()] as $work) {
            $work->setPeople([$this->alex->id]);
        }
        $this->get('/admin/database/entries/'.$this->work->id)->assertOk()->assertSee('People in the atlas')->assertSee('0 works, to check, not public')
            ->assertSee('Alex Example, University of Harbor Lights (example), 1 work')->assertSee('id="f-person-'.$this->alex->id.'" name="people[]" value="'.$this->alex->id.'" >', false);
        $this->save(['people' => ['']])->assertSessionHasNoErrors();
        $this->assertSame([], $this->ids());
        $this->assertFalse((bool) $this->work->fresh()->people_by_hand);
    }

    public function test_ticking_connects_in_the_order_of_the_line_and_sets_the_mark(): void
    {
        $other = Researcher::factory()->create(['name' => 'Jörg Mullfeld', 'family_name' => 'Mullfeld']);
        $kim = Researcher::factory()->create(['name' => 'Kim Sample', 'family_name' => 'Sample']);
        $this->save(['people' => ['', (string) $other->id, (string) $this->alex->id, (string) $kim->id]])->assertSessionHasNoErrors();
        $this->assertSame([$kim->id, $this->alex->id, $other->id], $this->ids());
        $this->assertTrue((bool) $this->work->fresh()->people_by_hand);
        $this->assertDatabaseHas('system_values', ['key' => BuildStatus::STALE_AT]);

        $this->save(['people' => ['', (string) $kim->id]])->assertSessionHasNoErrors();
        $this->assertSame([$kim->id], $this->ids());
    }

    public function test_the_same_people_set_no_mark(): void
    {
        $this->work->setPeople([$this->alex->id]);
        $this->save(['people' => ['', (string) $this->alex->id]])->assertSessionHasNoErrors();
        $this->assertFalse((bool) $this->work->fresh()->people_by_hand);
    }

    public function test_a_form_without_the_field_changes_nothing(): void
    {
        $this->work->setPeople([$this->alex->id]);
        $this->save(['title' => 'A new invented title'])->assertSessionHasNoErrors();
        $this->assertSame([[$this->alex->id], 'A new invented title'], [$this->ids(), $this->work->fresh()->title]);
        $this->assertFalse((bool) $this->work->fresh()->people_by_hand);
    }

    public function test_somebody_connected_by_hand_with_another_name_stays_ticked(): void
    {
        $other = Researcher::factory()->create(['name' => 'Kim Newname', 'family_name' => 'Newname']);
        $this->work->setPeople([$other->id]);
        $this->get('/admin/database/entries/'.$this->work->id)->assertSee('value="'.$other->id.'" checked', false);
        $this->save(['people' => ['', (string) $other->id, (string) $this->alex->id]])->assertSessionHasNoErrors();
        $this->assertSame([$this->alex->id, $other->id], $this->ids());
    }

    public function test_an_id_that_was_not_offered_or_an_old_form_is_refused_and_nothing_is_saved(): void
    {
        $foreign = Researcher::factory()->create(['name' => 'Kim Foreign', 'family_name' => 'Foreign']);
        $wrong = [
            ['people' => [(string) $foreign->id]], ['people' => ['999999']], ['people' => ['1 or 1']], ['people' => [['x']]], ['people' => 'x'],
            ['people' => [(string) $this->alex->id], EntryPeople::SEEN => EntryPeople::stamp([$foreign->id])],
            ['people' => [(string) $this->alex->id], EntryPeople::SEEN => null],
        ];
        foreach ($wrong as $fields) {
            $this->save($fields + ['title' => 'Never saved'])->assertSessionHasErrors('people');
        }
        $this->assertSame([], $this->ids());
        $this->assertNotSame('Never saved', $this->work->fresh()->title);
        $this->get('/admin/database/entries/'.$this->work->id)->assertOk();
    }

    public function test_somebody_who_objected_is_neither_offered_nor_named(): void
    {
        Objection::store($this->alex);
        $this->get('/admin/database/entries/'.$this->work->id)->assertDontSee('Alex Example')
            ->assertSee('A name in this author line fits somebody who does not want to be listed. That person is not offered here.');
        $this->save(['people' => [(string) $this->alex->id]])->assertSessionHasErrors(['people' => EntryPeople::NOT_OFFERED]);
        $this->assertSame([], $this->ids());
    }

    public function test_an_objection_between_the_look_and_the_lock_wins(): void
    {
        $seen = 0;
        DB::listen(function ($query) use (&$seen): void {
            if (preg_match('/from .researchers. where .match_name. in/', $query->sql) && $seen++ === 0) {
                Objection::store($this->alex);
            }
        });
        $this->save(['people' => ['', (string) $this->alex->id]])->assertSessionHasErrors(['people' => EntryPeople::NOT_OFFERED]);
        $this->assertSame([1, []], [$seen, $this->ids()]);
    }

    public function test_an_unusual_author_line_does_not_break_the_page(): void
    {
        foreach (['ERN Working Group (example)', 'Example, Alex; Sample, Kim', '&,,;', 'Example, A.'] as $line) {
            $this->work->forceFill(['authors' => $line])->save();
            $this->get('/admin/database/entries/'.$this->work->id)->assertOk();
        }
        $this->get('/admin/database/entries/'.$this->work->id)->assertSee('Alex Example');
    }

    public function test_save_this_work_belongs_saves_people_too(): void
    {
        $this->work->forceFill(['review' => Publication::OPEN, 'literature_id' => 'w1'])->save();
        $this->work->setTopics(['toxicity']);
        $this->save(['do' => 'belongs', 'seen_review' => ReviewList::stamp($this->work->fresh()), 'people' => ['', (string) $this->alex->id]])->assertSessionHasNoErrors();
        $this->assertSame([[$this->alex->id], Publication::REVIEWED], [$this->ids(), $this->work->fresh()->review]);
    }

    public function test_the_form_for_a_new_entry_has_no_people(): void
    {
        $this->get('/admin/database/entries/new')->assertOk()->assertDontSee('People in the atlas');
    }
}
