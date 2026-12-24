<?php

namespace Tests\Feature\Database;

use App\Atlas\Objection;
use App\Enums\Role;
use App\Models\ConferenceAbstract;
use App\Models\Publication;
use App\Models\Researcher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** R9-13: the lists of people and the page of one person. */
class PeopleListTest extends TestCase
{
    use RefreshDatabase;

    private const LIST = '/admin/database/people';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->actingAs(User::factory()->withRoles(Role::DatabaseLead)->create());
    }

    private function person(string $name, array $fields = []): Researcher
    {
        return Researcher::factory()->create($fields + ['name' => $name, 'family_name' => last(explode(' ', $name))]);
    }

    public function test_to_check_holds_only_held_people(): void
    {
        $this->get(self::LIST)->assertOk()->assertSee('Nobody waits for a check.')->assertSee('To check (0)');
        Researcher::factory()->held()->create(['name' => 'Alex Heldperson', 'family_name' => 'Heldperson']);
        $this->person('Sam Shownperson');
        $this->get(self::LIST)->assertSee('Alex Heldperson')->assertDontSee('Sam Shownperson')->assertSee('To check (1)')->assertSee('All people (2)')
            ->assertSee('They stay hidden until you decide.');
        $this->get(self::LIST.'?list=all')->assertSee('Alex Heldperson')->assertSee('Sam Shownperson')->assertSee('Fewer than four public works');
        $this->get(self::LIST.'?list[]=all&q[]=x')->assertOk();
    }

    public function test_search_finds_accents_and_people_who_objected(): void
    {
        $this->person('Jörg Müllfeld');
        Researcher::factory()->objected()->create(['name' => 'Kim Outperson', 'family_name' => 'Outperson']);
        $this->get(self::LIST.'?q=mullfeld')->assertSee('Jörg Müllfeld');
        $this->get(self::LIST.'?q='.urlencode('Jörg Müll'))->assertSee('Jörg Müllfeld');
        $this->get(self::LIST.'?q=outper')->assertSee('Kim Outperson')->assertSee('Does not want to be listed')->assertDontSee('Müllfeld');
        $this->get(self::LIST.'?q=%25')->assertSee('No person matches.');
    }

    public function test_people_who_objected_are_in_no_list_without_a_search(): void
    {
        Researcher::factory()->objected()->create(['name' => 'Kim Outperson', 'family_name' => 'Outperson']);
        $this->get(self::LIST)->assertDontSee('Outperson');
        $this->get(self::LIST.'?list=all')->assertDontSee('Outperson')->assertSee('All people (0)');
    }

    public function test_names_are_escaped(): void
    {
        $person = $this->person('Alex <b>Bold</b>', ['family_name' => '<b>Bold</b>', 'institution' => '<i>Italic</i>']);
        foreach (['?list=all', '/'.$person->id, '/'.$person->id.'/objection'] as $page) {
            $this->get(self::LIST.$page)->assertOk()->assertSee('Alex <b>Bold</b>')->assertDontSee('<b>Bold</b>', false)->assertDontSee('<i>Italic</i>', false);
        }
    }

    public function test_no_query_per_person(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(self::LIST.'?list=all')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->person('Alex One');
        $count(); // The very first page also reads what is remembered later.
        $first = $count();
        Researcher::factory()->count(8)->create();
        $this->assertSame($first, $count());
    }

    public function test_no_orcid_or_literature_id_on_any_page(): void
    {
        $objector = $this->person('Alex Example');
        $objector->forceFill(['orcid' => '0000-0002-1825-0097', 'literature_key' => 'keyone'])->save();
        Objection::store($objector);
        $held = Researcher::factory()->held()->create(['name' => 'Alex Example', 'family_name' => 'Example']);
        $held->forceFill(['orcid' => '0000-0001-5109-3700', 'literature_key' => 'keytwo'])->save();

        foreach (['?q=example', '/'.$held->id, '/'.$objector->id, '/'.$held->id.'/objection'] as $page) {
            $response = $this->get(self::LIST.$page)->assertOk();
            foreach (['0000-000', 'keyone', 'keytwo'] as $secret) {
                $response->assertDontSee($secret);
            }
        }
        $this->get(self::LIST.'/'.$held->id)->assertSee('Is this somebody who does not want to be listed?')
            ->assertSee('Both have an ORCID, and they are different.')->assertSee(self::LIST.'/'.$objector->id);
    }

    public function test_an_abstract_that_is_not_public_shows_no_title(): void
    {
        $person = $this->person('Alex Example');
        ConferenceAbstract::factory()->create(['title' => 'A secret draft title'])->setPeople([$person->id]);
        Publication::factory()->create(['title' => 'A merged title', 'status' => Publication::MERGED])->setPeople([$person->id]);
        Publication::factory()->create(['title' => 'A hidden title', 'status' => Publication::HIDDEN])->setPeople([$person->id]);
        $this->get(self::LIST.'/'.$person->id)->assertOk()->assertDontSee('A secret draft title')->assertSee('1 ERN abstract that is not public.')
            ->assertDontSee('A merged title')->assertSee('A hidden title')->assertSee('Hidden');
        $this->get(self::LIST.'?list=all')->assertSee('2 works');
    }
}
