<?php

namespace Tests\Feature\Database;

use App\Atlas\BuildStatus;
use App\Atlas\Objection;
use App\Atlas\People;
use App\Atlas\PeopleDesk;
use App\Enums\Role;
use App\Models\Researcher;
use App\Models\User;
use App\Teaching\WithdrawalRecord;
use App\Teaching\WithdrawalRecordException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\MakesAtlas;
use Tests\Support\MakesLiteratureFiles;
use Tests\TestCase;

/** R9-13: taking a person out for good, and deciding about somebody who was held. */
class ObjectionTest extends TestCase
{
    use MakesAtlas, MakesLiteratureFiles {
        MakesLiteratureFiles::person as row;
        MakesAtlas::person insteadof MakesLiteratureFiles;
    }
    use RefreshDatabase;

    private User $lead;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo('2026-12-24 12:00');
        $this->actingAs($this->lead = User::factory()->withRoles(Role::DatabaseLead)->create());
    }

    private function takeOut(Researcher $person): TestResponse
    {
        return $this->post('/admin/database/people/'.$person->id.'/objection', ['seen' => PeopleDesk::stamp($person->fresh())])
            ->assertRedirect('/admin/database/people/'.$person->id);
    }

    public function test_the_confirmation_page_says_what_goes_and_what_stays(): void
    {
        $person = $this->person('Alex Example');
        $this->get('/admin/database/people/'.$person->id.'/objection')->assertOk()->assertSeeInOrder([
            'Take this person out of the people view?', 'Alex Example', '4 works.', 'What happens', 'If a member linked this page to their account, that link is removed.', 'A later import does not bring them back.',
            'What stays', 'with the name in the citation', 'Before you go on', 'This cannot be undone here.', 'separate them first', 'Take out for good', 'Cancel',
        ]);
        $this->assertSame(Researcher::SHOWN, $person->fresh()->state);
        $this->assertDatabaseCount('database_log', 0);
    }

    public function test_it_removes_links_institution_and_place_and_the_files_at_once(): void
    {
        $person = $this->person('Alex Example');
        $person->forceFill(['map_x' => 1.5, 'map_y' => 2.5])->save();
        $this->built();
        $this->assertNotNull(People::find($person->slug));

        $this->takeOut($person)->assertSessionHas('status', 'Taken out. This person is no longer named in the atlas, also after a later import.');

        $after = $person->fresh();
        $this->assertSame([Researcher::OBJECTED, null, null, null], [$after->state, $after->institution, $after->map_x, $after->map_y]);
        $this->assertSame(0, DB::table('work_researchers')->count());
        $this->assertNull(People::find($person->slug));
        $this->assertNull(BuildStatus::current());
        $this->assertSame('', $this->everyByte());
        $this->assertDatabaseHas('database_log', ['action' => 'person_objected', 'actor_id' => $this->lead->id, 'publication_id' => null, 'detail' => 'person '.$person->id.', 4 works']);
        $this->get('/admin/database/people/'.$person->id)->assertOk()->assertSee('Does not want to be listed')->assertSee('Taken out on 24 December 2026')
            ->assertDontSee('Take out of the people view')->assertDontSee('Move to a new person');
        $this->get('/admin/database/people/'.$person->id.'/objection')->assertRedirect('/admin/database/people/'.$person->id);
    }

    public function test_works_author_lines_and_citations_stay(): void
    {
        $person = $this->person('Alex Example');
        $work = $person->publications()->first();
        $before = $work->getRawOriginal('authors');
        $this->takeOut($person);
        $this->assertSame([$before, 'published'], [$work->fresh()->authors, $work->fresh()->status]);
        $this->assertDatabaseCount('publications', 4);
    }

    public function test_later_imports_of_people_and_works_do_not_bring_the_person_back(): void
    {
        $this->imported('people', [$this->row()]);
        $this->imported('works', [$this->work(['people' => 'p1001'])]);
        $person = $this->p('p1001');
        $this->assertSame(1, $person->publications()->count());
        $this->takeOut($person);

        $this->imported('people', [$this->row()]);
        $this->imported('works', [$this->work(['people' => 'p1001', 'citations' => '13'])]);
        $this->assertSame([Researcher::OBJECTED, null, 0], [$person->fresh()->state, $person->fresh()->institution, DB::table('work_researchers')->count()]);
        $this->assertSame(1, Researcher::count());
    }

    public function test_the_same_person_keeps_both_rows_out(): void
    {
        $this->imported('people', [$this->row()]);
        $this->takeOut($this->p('p1001'));
        $this->imported('people', [$this->row(), $this->row(['person' => 'p7', 'name' => 'A. Example'])]);
        $held = $this->p('p7');
        $this->assertSame(Researcher::HELD, $held->state);
        $this->get('/admin/database/people/'.$held->id.'/objection')->assertSee('The same person: take out for good?');

        $this->takeOut($held);
        $this->imported('people', [$this->row(), $this->row(['person' => 'p7', 'name' => 'A. Example'])]);
        $this->assertSame([Researcher::OBJECTED, Researcher::OBJECTED], [$this->p('p1001')->state, $this->p('p7')->state]);
    }

    public function test_a_different_person_is_shown_and_not_held_again_by_the_next_import(): void
    {
        $this->imported('people', [$this->row()]);
        $this->takeOut($this->p('p1001'));
        $this->imported('people', [$this->row(['person' => 'p7', 'name' => 'A. Example'])]);
        $held = $this->p('p7');
        $this->post('/admin/database/people/'.$held->id.'/show', ['seen' => PeopleDesk::stamp($held)])->assertRedirect('/admin/database/people/'.$held->id)
            ->assertSessionHas('status', 'Shown. The person appears in the atlas when they have at least four public works.');
        $this->assertDatabaseHas('database_log', ['action' => 'person_shown', 'detail' => 'person '.$held->id]);
        $this->assertDatabaseHas('system_values', ['key' => BuildStatus::STALE_AT]);

        $this->imported('people', [$this->row(['person' => 'p7', 'name' => 'A. Example', 'institution' => 'Test Institute (example)'])]);
        $this->assertSame([Researcher::SHOWN, 'Test Institute (example)'], [$held->fresh()->state, $held->fresh()->institution]);
        $this->assertSame(Researcher::OBJECTED, $this->p('p1001')->state);
    }

    public function test_similar_names_are_listed_and_nothing_happens_to_them(): void
    {
        $person = $this->person('Alex Example');
        $other = $this->person('A. Example');
        $this->person('Kim Sample');
        foreach (['', '/objection'] as $page) {
            $this->get('/admin/database/people/'.$person->id.$page)->assertSee('/admin/database/people/'.$other->id.'"', false)->assertDontSee('Kim Sample');
        }
        $this->takeOut($person);
        $this->assertSame([Researcher::SHOWN, 4], [$other->fresh()->state, $other->publications()->count()]);
    }

    public function test_the_time_of_an_objection_never_changes(): void
    {
        $person = $this->person('Alex Example');
        $this->takeOut($person);
        $this->travel(3)->days();
        $this->takeOut($person)->assertSessionHas('status', PeopleDesk::ALREADY_OUT);
        $this->assertSame('2026-12-24', $person->fresh()->objected_at->toDateString());
        $this->assertDatabaseCount('database_log', 1);
    }

    /** @return list<string> the word of each line, after the id and the creation time were compared */
    private function recorded(Researcher $person): array
    {
        $entries = (new WithdrawalRecord)->researcherEntries();
        foreach ($entries as $entry) {
            $this->assertSame([$person->id, $person->created_at->getTimestamp(), now()->getTimestamp()], [$entry['id'], $entry['created'], $entry['time']]);
        }

        return array_column($entries, 'word');
    }

    public function test_a_decision_writes_one_line_to_the_record_and_an_old_page_none(): void
    {
        $person = $this->person('Alex Example');
        $this->post('/admin/database/people/'.$person->id.'/objection', ['seen' => 'old']);
        $this->assertSame([], $this->recorded($person));
        $this->takeOut($person);
        $this->takeOut($person);
        $this->assertSame(['objected'], $this->recorded($person));
    }

    public function test_showing_a_held_person_writes_a_shown_line(): void
    {
        $held = Researcher::factory()->held()->create();
        $this->post('/admin/database/people/'.$held->id.'/show', ['seen' => PeopleDesk::stamp($held->fresh())]);
        $this->assertSame(['shown'], $this->recorded($held));
    }

    public function test_a_decision_that_is_rolled_back_writes_no_line(): void
    {
        $person = $this->person('Alex Example');
        try {
            DB::transaction(function () use ($person): void {
                Objection::store($person);
                throw new \RuntimeException('later');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame([], $this->recorded($person));
        $this->assertSame(Researcher::SHOWN, $person->fresh()->state);
    }

    public function test_an_objection_holds_when_the_line_cannot_be_written(): void
    {
        $person = $this->person('Alex Example');
        $folder = config('ern.withdrawal_folder');
        config(['ern.withdrawal_folder' => __FILE__.'/no-folder']);
        $log = Log::spy();
        $this->takeOut($person)->assertSessionHas('status', 'Taken out. This person is no longer named in the atlas, also after a later import.');
        config(['ern.withdrawal_folder' => $folder]);
        $this->assertSame(Researcher::OBJECTED, $person->fresh()->state);
        $log->shouldHaveReceived('warning')->once()->with('An objection to the atlas could not be recorded.', ['error' => WithdrawalRecordException::class]);
    }

    /** A new table that names people needs its own rule for an objection. It goes into this list only together with the rule. */
    public function test_every_table_that_points_to_a_person_is_known(): void
    {
        $found = [];
        foreach (Schema::getTables(DB::getDriverName() === 'sqlite' ? null : DB::getDatabaseName()) as $table) {
            foreach (Schema::getForeignKeys($table['name']) as $key) {
                if ($key['foreign_table'] === 'researchers') {
                    $found[] = $table['name'].'.'.implode(',', $key['columns']);
                }
            }
        }
        sort($found);
        // An open objection is closed, other notes stay (R9-24, AtlasReportTest). The link of a member is emptied (R9-25, ThisIsMeTest).
        $this->assertSame(['publication_reports.researcher_id', 'users.researcher_id', 'work_researchers.researcher_id'], $found);
    }
}
