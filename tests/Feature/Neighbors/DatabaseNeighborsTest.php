<?php

namespace Tests\Feature\Neighbors;

use App\Atlas\Objection;
use App\Atlas\PeopleDesk;
use App\Database\PublicationMerger;
use App\Database\SavedLibrary;
use App\Database\SavedSearches;
use App\Enums\Role;
use App\Models\Assembly;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\MemberMailingFailure;
use App\Models\Publication;
use App\Models\PublicationCandidate;
use App\Models\PublicationReport;
use App\Models\Researcher;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use App\Models\User;
use App\Search\PublicationQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Admin\MakesAssemblyOverview;
use Tests\TestCase;

/** R1-84: a step for one entry, person, member or unit touches and counts nothing of another one. Invented data only. */
class DatabaseNeighborsTest extends TestCase
{
    use MakesAssemblyOverview;
    use RefreshDatabase;

    private function wish(Researcher $person, ?string $note = null): PublicationReport
    {
        $report = new PublicationReport;
        $report->forceFill(['about' => PublicationReport::OBJECTION, 'researcher_id' => $person->id, 'note' => $note, 'status' => PublicationReport::OPEN])->save();

        return $report;
    }

    /** Everything that can hang on an entry, for a new entry. */
    private function entry(TeachingUnit $unit): Publication
    {
        $entry = Publication::factory()->create();
        DB::table('saved_publications')->insert(['user_id' => User::factory()->create()->id, 'publication_id' => $entry->id, 'created_at' => now()]);
        $list = DB::table('reading_lists')->insertGetId(['name' => 'List '.$entry->id, 'slug' => 'list-'.$entry->id, 'note' => 'Invented.', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('reading_list_publication')->insert(['reading_list_id' => $list, 'publication_id' => $entry->id]);
        (new PublicationReport)->forceFill(['publication_id' => $entry->id, 'note' => 'An invented note.', 'status' => PublicationReport::OPEN])->save();
        DB::table('teaching_unit_publication')->insert(['teaching_unit_id' => $unit->id, 'publication_id' => $entry->id]);
        PublicationCandidate::factory()->create()->forceFill(['publication_id' => $entry->id, 'status' => PublicationCandidate::DUPLICATE])->save();
        Publication::factory()->create()->forceFill(['merged_into_id' => $entry->id, 'status' => Publication::HIDDEN])->save();

        return $entry;
    }

    public function test_a_merge_counts_and_moves_only_what_hangs_on_the_duplicate(): void
    {
        $neighbor = $this->entry(TeachingUnit::factory()->create());
        $duplicate = $this->entry(TeachingUnit::factory()->create());
        $kept = Publication::factory()->create();
        $merger = app(PublicationMerger::class);
        $counts = fn (int $id): array => array_map(fn (array $at) => DB::table($at[0])->where($at[1], $id)->count(), [
            ['saved_publications', 'publication_id'], ['reading_list_publication', 'publication_id'], ['publication_reports', 'publication_id'],
            ['teaching_unit_publication', 'publication_id'], ['publication_candidates', 'publication_id'], ['publications', 'merged_into_id'],
        ]);

        $preview = $merger->preview($duplicate, $kept);
        $this->assertSame([1, 0, 1, 1, 1, 1], [$preview['saved'], $preview['savedBoth'], $preview['lists'], $preview['reports'], $preview['units'], $preview['found']]);
        $this->assertSame([1, 0], [$merger->inLists($duplicate), $merger->inLists($kept)]);

        $this->assertNull($merger->merge($duplicate->id, $kept->id, User::factory()->withRoles(Role::DatabaseLead)->create()));
        $this->assertSame([1, 1, 1, 1, 1, 1], $counts($neighbor->id));
        // The duplicate itself now points to the kept entry as well.
        $this->assertSame([1, 1, 1, 1, 1, 2], $counts($kept->id));
    }

    public function test_the_saved_library_and_searches_are_those_of_one_member(): void
    {
        [$first, $second] = [Publication::factory()->create(), Publication::factory()->create()];
        [$neighbor, $me] = [User::factory()->create(), User::factory()->create()];
        $library = app(SavedLibrary::class);
        $library->addMany($neighbor, collect([$first, $second]));
        $this->assertSame([0, false], [$library->count($me), $library->has($me, $first->id)]);
        $library->addMany($me, collect([$first, $second]));
        $this->assertSame(2, $library->count($me));

        $library->remove($me, $first);
        $this->assertSame([1, false, true], [$library->count($me), $library->has($me, $first->id), $library->has($me, $second->id)]);
        $this->assertSame(2, app(SavedLibrary::class)->count($neighbor));

        for ($i = 0; $i < SavedSearches::LIMIT; $i++) {
            DB::table('saved_searches')->insert(['params' => '{}', 'user_id' => $neighbor->id, 'params_hash' => hash('sha256', (string) $i)]);
        }
        $query = PublicationQuery::fromRequest(Request::create('/database', 'GET', ['q' => 'invented']));
        $this->assertSame(1, app(SavedSearches::class)->addMany($me, ['one' => $query])['added']);
    }

    public function test_an_objection_takes_only_this_person_out_and_the_desk_reads_only_this_person(): void
    {
        $neighbor = Researcher::factory()->withWorks(2)->create();
        $person = Researcher::factory()->withWorks(1)->create();
        $member = User::factory()->create();
        $member->forceFill(['researcher_id' => $neighbor->id])->save();
        $stamp = PeopleDesk::stamp($person);
        $wish = $this->wish($neighbor);
        $this->wish($neighbor, 'An invented note.');

        $this->assertFalse(PeopleDesk::wantsOut($person));
        $lead = User::factory()->withRoles(Role::DatabaseLead)->create();
        $page = $this->actingAs($lead)->withSession(['auth.password_confirmed_at' => now()->unix()])->get(route('admin.database.people.objection', $person))->assertOk();
        $this->assertSame(0, $page->viewData('notes'));
        // The page stays valid when something changes at another person.
        $neighbor->setAttribute('name', 'Another Name')->save();
        Publication::factory()->create()->setPeople([$neighbor->id]);
        $this->assertSame($stamp, PeopleDesk::stamp($person));

        Objection::store($person);
        $this->assertSame($neighbor->id, $member->fresh()->researcher_id);
        $this->assertSame(PublicationReport::OPEN, $wish->fresh()->status);
        $this->assertSame(3, DB::table('work_researchers')->where('researcher_id', $neighbor->id)->count());

        // The unread note of the neighbor does not keep this row.
        app(PeopleDesk::class)->delete($person->id, PeopleDesk::stamp($person->fresh()), $lead);
        $this->assertNull(Researcher::find($person->id));
    }

    public function test_deleting_a_work_keeps_the_people_and_topics_of_another_work(): void
    {
        $person = Researcher::factory()->create();
        [$kept, $gone] = [Publication::factory()->create(), Publication::factory()->create()];
        foreach ([$kept, $gone] as $work) {
            $work->setPeople([$person->id]);
            DB::table('work_countries')->insert(['work_type' => $work->getMorphClass(), 'work_id' => $work->id, 'country' => 'DE']);
        }

        $gone->delete();

        foreach (['work_researchers', 'work_countries'] as $table) {
            $this->assertSame([$kept->id], DB::table($table)->pluck('work_id')->map(fn ($id) => (int) $id)->all(), $table);
        }
    }

    public function test_who_is_invited_in_writing_is_listed_at_the_own_assembly(): void
    {
        $this->fixTime();
        $this->failure($this->invitation($this->ahead(20, Assembly::INVITED, 'Other Assembly')), MemberMailingFailure::BY_POST);
        $mine = $this->ahead(30, Assembly::INVITED, 'My Assembly');
        $this->invitation($mine);
        $this->resetTime();
        $this->fixTime();

        $page = $this->actingAs($this->admin())->get(route('admin.members.by-post'))->assertOk();
        $lists = $page->viewData('assemblies')->mapWithKeys(fn (array $one) => [$one['assembly']->title => $one['byPost']->count()])->all();
        $this->assertSame(['Other Assembly' => 1, 'My Assembly' => 0], ['Other Assembly' => $lists['Other Assembly'], 'My Assembly' => $lists['My Assembly']]);
        $this->overview(User::query()->findOrFail(auth()->id()))->assertSee('1 member is invited in writing to Other Assembly')->assertDontSee('invited in writing to My Assembly');
    }

    public function test_a_unit_can_take_an_abstract_while_another_unit_has_a_different_one(): void
    {
        $conference = Conference::factory()->create(['status' => Conference::PAST]);
        [$taken, $free] = ConferenceAbstract::factory()->published()->count(2)->create(['conference_id' => $conference->id]);
        TeachingUnit::factory()->create()->forceFill(['conference_abstract_id' => $taken->id])->save();
        $unit = TeachingUnit::factory()->ready()->create();
        $lead = User::factory()->withRoles(Role::LectureTeam)->create();

        $this->actingAs($lead)->post(route('admin.teaching.units.abstract.link', $unit), ['abstract_id' => (string) $free->id])->assertSessionHasNoErrors();
        $this->assertSame($free->id, (int) $unit->fresh()->conference_abstract_id);
    }

    public function test_the_older_versions_of_a_unit_are_its_own(): void
    {
        $neighbor = TeachingUnit::factory()->ready()->create(['version_minor' => 5]);
        $unit = TeachingUnit::factory()->ready()->create(['version_minor' => 1]);
        $lead = User::factory()->withRoles(Role::LectureTeam)->create();
        foreach (['1.0', '1.3', '1.5'] as $version) {
            TeachingLog::write(TeachingLog::PUBLISHED, $lead->id, $neighbor->id, null, $version);
        }
        TeachingLog::write(TeachingLog::PUBLISHED, $lead->id, $unit->id, null, '1.1');

        $versions = $this->actingAs($lead)->get(route('admin.teaching.units.edit', $unit))->assertOk()->viewData('versions');
        $this->assertSame([[], true], [$versions['older']->pluck('detail')->all(), $versions['notAllListed']]);
    }
}
