<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Http\Controllers\Admin\TeachingUnitAbstractController;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use App\Models\User;
use App\Teaching\AbstractLink;
use App\Teaching\WithheldTalks;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** R4-21: a teaching unit and the abstract of its talk, linked both ways. Invented data only. */
class TeachingAbstractLinkTest extends TestCase
{
    use RefreshDatabase;

    private const ADDRESS = 'INVENTED-LINK-WORD';

    private User $team;

    private Conference $conference;

    protected function setUp(): void
    {
        parent::setUp();
        $this->team = User::factory()->withRoles(Role::LectureTeam)->create();
        $this->conference = Conference::factory()->create(['slug' => 'exconf-link', 'name' => 'EXCONFLINK', 'status' => Conference::PAST]);
    }

    /** @param array<string, mixed> $attributes */
    private function abstract(string $title = 'An invented talk about tidy things', array $attributes = [], ?Conference $conference = null): ConferenceAbstract
    {
        $abstract = ConferenceAbstract::factory()->make(['title' => $title] + $attributes);
        $abstract->conference_id = ($conference ?? $this->conference)->id;
        $abstract->status = $attributes['status'] ?? ConferenceAbstract::PUBLISHED;
        $abstract->save();

        return $abstract;
    }

    /** A public unit, linked to the abstract (written with forceFill, like the editor). */
    private function unit(?ConferenceAbstract $abstract = null, string $title = 'An invented lecture on tidy things', bool $ready = true): TeachingUnit
    {
        $unit = ($ready ? TeachingUnit::factory()->ready() : TeachingUnit::factory())->create(['title' => $title]);
        if ($abstract !== null) {
            $unit->forceFill(['conference_abstract_id' => $abstract->id])->save();
        }

        return $unit;
    }

    private function link(TeachingUnit $unit, int|string $id, array $extra = []): TestResponse
    {
        return $this->actingAs($this->team)->post('/admin/teaching/units/'.$unit->id.'/abstract', ['abstract_id' => $id] + $extra);
    }

    private function unlink(TeachingUnit $unit): TestResponse
    {
        return $this->actingAs($this->team)->delete('/admin/teaching/units/'.$unit->id.'/abstract');
    }

    private function editor(TeachingUnit $unit, string $query = ''): TestResponse
    {
        return $this->actingAs($this->team)->get('/admin/teaching/units/'.$unit->id.($query === '' ? '' : '?aq='.rawurlencode($query)));
    }

    public function test_the_unit_page_and_the_guide_link_to_a_public_abstract(): void
    {
        $abstract = $this->abstract();
        $unit = $this->unit($abstract);
        $href = '/conferences/exconf-link/abstracts/'.$abstract->id;

        $this->get('/teaching/'.$unit->slug)->assertOk()->assertSee('Optional')->assertSee('The abstract with all references')->assertSee($href, false);
        $this->get('/teaching/'.$unit->slug.'/teacher-guide')->assertOk()->assertSee('The abstract with all references')->assertSee($href, false);
    }

    public function test_the_abstract_page_links_to_a_public_unit(): void
    {
        $abstract = $this->abstract();
        $unit = $this->unit($abstract, 'A unit title that is invented');

        $this->get('/conferences/exconf-link/abstracts/'.$abstract->id)->assertOk()
            ->assertSee('Teaching unit')->assertSee('A unit title that is invented')->assertSee('Open the teaching unit')
            ->assertSee('/teaching/'.$unit->slug, false);
    }

    public function test_a_unit_without_a_link_and_an_abstract_without_a_unit_show_nothing(): void
    {
        $abstract = $this->abstract();
        $unit = $this->unit();

        $this->get('/teaching/'.$unit->slug)->assertOk()->assertDontSee('The abstract with all references');
        $this->get('/conferences/exconf-link/abstracts/'.$abstract->id)->assertOk()->assertDontSee('Open the teaching unit');
    }

    public function test_a_hidden_abstract_removes_the_line_on_both_unit_pages(): void
    {
        $abstract = $this->abstract();
        $unit = $this->unit($abstract);
        $abstract->forceFill(['status' => ConferenceAbstract::HIDDEN])->save();

        $this->get('/teaching/'.$unit->slug)->assertOk()->assertDontSee('The abstract with all references');
        $this->get('/teaching/'.$unit->slug.'/teacher-guide')->assertOk()->assertDontSee('The abstract with all references');
    }

    public function test_an_abstract_of_a_draft_conference_is_not_linked_on_the_unit_page(): void
    {
        $draft = Conference::factory()->draft()->create(['slug' => 'exconf-draft']);
        $abstract = $this->abstract('A talk in a draft conference', [], $draft);
        $unit = $this->unit($abstract);

        $this->get('/teaching/'.$unit->slug)->assertOk()->assertDontSee('The abstract with all references');
    }

    public function test_a_unit_that_is_not_public_gives_no_card_on_the_abstract_page(): void
    {
        $abstract = $this->abstract();
        $draftUnit = $this->unit($abstract, 'A draft unit title', false);
        $this->get('/conferences/exconf-link/abstracts/'.$abstract->id)->assertOk()->assertDontSee('Open the teaching unit')->assertDontSee('A draft unit title');

        // Public status but the speaker's recording permission was taken away.
        $draftUnit->forceFill(['status' => TeachingUnit::READY, 'permission_recording' => false])->save();
        $this->get('/conferences/exconf-link/abstracts/'.$abstract->id)->assertOk()->assertDontSee('Open the teaching unit');
    }

    public function test_a_withheld_title_on_the_abstract_side_never_shows_the_link_anywhere(): void
    {
        $abstract = $this->abstract('An invented talk');
        $unit = $this->unit($abstract);
        // A raw query: the model refuses this title only for recordings, so the abstract can have it; the unit never.
        DB::table('conference_abstracts')->where('id', $abstract->id)->update(['title' => WithheldTalks::TITLES[0]]);

        $this->get('/teaching/'.$unit->slug)->assertOk()->assertDontSee('The abstract with all references');
        $this->get('/teaching/'.$unit->slug.'/teacher-guide')->assertOk()->assertDontSee('The abstract with all references');
        $this->get('/conferences/exconf-link/abstracts/'.$abstract->id)->assertOk()->assertDontSee('Open the teaching unit')->assertDontSee('Teaching unit');
    }

    public function test_a_withheld_title_on_the_unit_side_never_shows_the_link_anywhere(): void
    {
        $abstract = $this->abstract('An invented talk');
        $unit = $this->unit($abstract);
        DB::table('teaching_units')->where('id', $unit->id)->update(['title' => 'Equality Work in Esports: a lecture']);

        $this->get('/conferences/exconf-link/abstracts/'.$abstract->id)->assertOk()->assertDontSee('Open the teaching unit')->assertDontSee('Equality Work in Esports: a lecture');
        $this->get('/teaching/'.$unit->slug)->assertNotFound();
        $this->get('/teaching/'.$unit->slug.'/teacher-guide')->assertNotFound();
    }

    public function test_the_editor_links_an_abstract_and_logs_ids_only(): void
    {
        $abstract = $this->abstract('A talk with a title that must not reach the log');
        $unit = $this->unit();

        $this->link($unit, $abstract->id)->assertRedirect()->assertSessionHas('status', 'The abstract is linked.');

        $this->assertSame($abstract->id, $unit->fresh()->conference_abstract_id);
        $line = TeachingLog::query()->where('action', 'abstract_linked')->sole();
        $this->assertSame($this->team->id, (int) $line->actor_id);
        $this->assertSame($unit->id, (int) $line->teaching_unit_id);
        $this->assertSame('abstract '.$abstract->id, $line->detail);
        $this->assertStringNotContainsString('title', (string) $line->detail);
    }

    public function test_linking_does_not_touch_the_draft_or_the_published_text(): void
    {
        $abstract = $this->abstract();
        $unit = $this->unit();
        $before = $unit->fresh()->only(['title', 'draft', 'draft_saved_at', 'status', 'version_minor', 'published_at']);

        $this->link($unit, $abstract->id);

        $this->assertEquals($before, $unit->fresh()->only(['title', 'draft', 'draft_saved_at', 'status', 'version_minor', 'published_at']));
    }

    public function test_the_link_can_be_set_on_a_unit_that_is_still_a_draft(): void
    {
        $abstract = $this->abstract();
        $unit = $this->unit(null, 'A unit not yet public', false);

        $this->link($unit, $abstract->id)->assertSessionHasNoErrors();
        $this->assertSame($abstract->id, $unit->fresh()->conference_abstract_id);
    }

    public function test_only_public_abstracts_can_be_linked(): void
    {
        $unit = $this->unit();
        $draft = $this->abstract('A draft talk', ['status' => ConferenceAbstract::DRAFT]);
        $hidden = $this->abstract('A hidden talk', ['status' => ConferenceAbstract::HIDDEN]);
        $draftConference = $this->abstract('A talk of a draft conference', [], Conference::factory()->draft()->create());

        foreach ([$draft->id, $hidden->id, $draftConference->id, 999999, 'abc', '', '0'] as $id) {
            $this->link($unit, $id)->assertSessionHasErrors('abstract');
        }
        $this->assertNull($unit->fresh()->conference_abstract_id);
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_a_withheld_abstract_cannot_be_linked(): void
    {
        $unit = $this->unit();
        $withheld = $this->abstract(WithheldTalks::TITLES[1]);

        $this->link($unit, $withheld->id)->assertSessionHasErrors(['abstract' => AbstractLink::WITHHELD]);
        $this->assertNull($unit->fresh()->conference_abstract_id);
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_a_withheld_unit_cannot_get_a_link(): void
    {
        $abstract = $this->abstract();
        $unit = $this->unit();
        DB::table('teaching_units')->where('id', $unit->id)->update(['title' => WithheldTalks::TITLES[0]]);

        $this->link($unit, $abstract->id)->assertSessionHasErrors(['abstract' => WithheldTalks::MESSAGE]);
        $this->assertNull(DB::table('teaching_units')->where('id', $unit->id)->value('conference_abstract_id'));
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_one_abstract_belongs_to_one_unit_only(): void
    {
        $abstract = $this->abstract();
        $first = $this->unit($abstract);
        $second = $this->unit(null, 'A second invented lecture');

        $this->link($second, $abstract->id)->assertSessionHasErrors(['abstract' => AbstractLink::TAKEN]);

        $this->assertNull($second->fresh()->conference_abstract_id);
        $this->assertSame($abstract->id, $first->fresh()->conference_abstract_id);
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_the_database_refuses_a_second_unit_for_one_abstract(): void
    {
        $abstract = $this->abstract();
        $this->unit($abstract);
        $other = $this->unit(null, 'Another invented lecture');

        $this->expectException(UniqueConstraintViolationException::class);
        $other->forceFill(['conference_abstract_id' => $abstract->id])->save();
    }

    public function test_linking_the_same_abstract_again_changes_nothing_and_logs_nothing(): void
    {
        $abstract = $this->abstract();
        $unit = $this->unit();
        $this->link($unit, $abstract->id);
        $this->link($unit, $abstract->id)->assertSessionHasErrors(['abstract' => TeachingUnitAbstractController::SAME]);

        $this->assertSame(1, TeachingLog::count());
    }

    public function test_another_abstract_replaces_the_link(): void
    {
        $one = $this->abstract('First invented talk');
        $two = $this->abstract('Second invented talk');
        $unit = $this->unit($one);

        $this->link($unit, $two->id)->assertSessionHasNoErrors();

        $this->assertSame($two->id, $unit->fresh()->conference_abstract_id);
    }

    public function test_the_link_is_removed_and_logged(): void
    {
        $abstract = $this->abstract();
        $unit = $this->unit($abstract);

        $this->unlink($unit)->assertRedirect()->assertSessionHas('status', 'The link to the abstract is removed.');

        $this->assertNull($unit->fresh()->conference_abstract_id);
        $line = TeachingLog::query()->where('action', 'abstract_linked')->sole();
        $this->assertSame('removed', $line->detail);
        $this->get('/teaching/'.$unit->slug)->assertDontSee('The abstract with all references');
        $this->get('/conferences/exconf-link/abstracts/'.$abstract->id)->assertDontSee('Open the teaching unit');
        // The abstract itself is untouched.
        $this->assertNotNull($abstract->fresh());
    }

    public function test_removing_when_nothing_is_linked_logs_nothing(): void
    {
        $unit = $this->unit();

        $this->unlink($unit)->assertSessionHas('status', 'There is no link to remove.');
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_deleting_the_abstract_keeps_the_unit(): void
    {
        $abstract = $this->abstract();
        $unit = $this->unit($abstract);

        $abstract->delete();

        $this->assertNotNull($unit->fresh());
        $this->assertNull($unit->fresh()->conference_abstract_id);
        $this->get('/teaching/'.$unit->slug)->assertOk()->assertDontSee('The abstract with all references');
    }

    public function test_the_editor_searches_public_abstracts_only(): void
    {
        $unit = $this->unit();
        $this->abstract('Public '.self::ADDRESS.' talk');
        $this->abstract('Draft '.self::ADDRESS.' talk', ['status' => ConferenceAbstract::DRAFT]);
        $this->abstract('Hidden '.self::ADDRESS.' talk', ['status' => ConferenceAbstract::HIDDEN]);
        $this->abstract(WithheldTalks::TITLES[0].' '.self::ADDRESS);
        $linked = $this->abstract('Linked '.self::ADDRESS.' talk');
        $this->unit($linked, 'A unit that holds a link');
        $this->abstract('A talk of a draft conference '.self::ADDRESS, [], Conference::factory()->draft()->create());

        $page = $this->editor($unit, self::ADDRESS)->assertOk();
        $page->assertSee('Public '.self::ADDRESS.' talk')
            ->assertDontSee('Draft '.self::ADDRESS)->assertDontSee('Hidden '.self::ADDRESS)
            ->assertDontSee(WithheldTalks::TITLES[0])->assertDontSee('Linked '.self::ADDRESS)
            ->assertDontSee('A talk of a draft conference');
        $this->editor($unit, 'no such invented words at all')->assertSee('No published abstract found');
    }

    public function test_the_editor_shows_the_linked_abstract_and_marks_a_hidden_one(): void
    {
        $abstract = $this->abstract('A linked talk, shown in the editor');
        $unit = $this->unit($abstract);

        $this->editor($unit)->assertOk()->assertSee('A linked talk, shown in the editor')->assertSee('Remove the link')->assertDontSee('Not public: the link is not shown');

        $abstract->forceFill(['status' => ConferenceAbstract::HIDDEN])->save();
        $this->editor($unit)->assertSee('Not public: the link is not shown')->assertSee('Remove the link');
    }

    public function test_the_editor_of_a_withheld_unit_has_no_card(): void
    {
        $unit = $this->unit();
        DB::table('teaching_units')->where('id', $unit->id)->update(['title' => WithheldTalks::TITLES[1]]);

        $this->editor($unit)->assertOk()->assertDontSee('From the abstract');
    }

    public function test_the_new_column_has_short_index_names_and_its_foreign_key_empties_on_delete(): void
    {
        $this->assertTrue(Schema::hasColumn('teaching_units', 'conference_abstract_id'));
        foreach (Schema::getIndexes('teaching_units') as $index) {
            $this->assertLessThanOrEqual(64, strlen($index['name']), $index['name']);
        }
        $names = array_column(Schema::getIndexes('teaching_units'), 'name');
        $this->assertContains('teaching_units_conference_abstract_id_unique', $names);
        $foreign = collect(Schema::getForeignKeys('teaching_units'))->first(fn ($key) => $key['columns'] === ['conference_abstract_id']);
        $this->assertNotNull($foreign);
        $this->assertSame('conference_abstracts', $foreign['foreign_table']);
        $this->assertSame('set null', strtolower((string) $foreign['on_delete']));
    }

    public function test_a_race_for_the_same_abstract_gives_the_taken_message_and_no_log_line(): void
    {
        $abstract = $this->abstract();
        $unit = $this->unit();
        $rival = $this->unit(null, 'A rival invented lecture');
        // Just before the editor's own write, another request takes the abstract (past the model, as a race would).
        $done = false;
        TeachingUnit::saving(function (TeachingUnit $saving) use (&$done, $unit, $rival, $abstract): void {
            if (! $done && $saving->is($unit)) {
                $done = true;
                DB::table('teaching_units')->where('id', $rival->id)->update(['conference_abstract_id' => $abstract->id]);
            }
        });

        $this->link($unit, $abstract->id)->assertSessionHasErrors(['abstract' => AbstractLink::TAKEN]);

        $this->assertNull($unit->fresh()->conference_abstract_id);
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_percent_and_underscore_in_the_search_match_literally(): void
    {
        $unit = $this->unit();
        $this->abstract('Plain invented talk alpha');
        $this->abstract('Invented 100% sure talk');
        $this->abstract('Invented under_score talk');

        $this->editor($unit, '%')->assertSee('Invented 100% sure talk')->assertDontSee('Plain invented talk alpha')->assertDontSee('under_score');
        $this->editor($unit, '_')->assertSee('under_score')->assertDontSee('Plain invented talk alpha')->assertDontSee('100% sure');
    }

    public function test_the_log_word_is_known(): void
    {
        $this->assertContains(TeachingLog::ABSTRACT_LINKED, TeachingLog::ACTIONS);
        $this->assertLessThanOrEqual(24, strlen(TeachingLog::ABSTRACT_LINKED));
    }
}
