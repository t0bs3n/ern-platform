<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\Publication;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use App\Models\User;
use App\Teaching\UnitDraft;
use App\Teaching\WithheldTalks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** R3-03: the essential readings in the draft: search, add, order, remove. */
class TeachingReadingsTest extends TestCase
{
    use RefreshDatabase;

    private User $team;

    private TeachingUnit $unit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->team = User::factory()->withRoles(Role::LectureTeam)->create();
        $this->unit = TeachingUnit::factory()->create(['title' => 'An invented lecture']);
    }

    private function publication(?string $title = null): Publication
    {
        return Publication::factory()->create(['title' => $title ?? 'An invented study of '.fake()->unique()->words(2, true)]);
    }

    private function stamp(): string
    {
        return (string) UnitDraft::stamp($this->unit->fresh());
    }

    private function url(string $tail = ''): string
    {
        return '/admin/teaching/units/'.$this->unit->id.$tail;
    }

    /** @param  array<string, mixed>  $over */
    private function add(int|string|array $id, array $over = []): TestResponse
    {
        return $this->actingAs($this->team)->post($this->url('/readings'), $over + ['publication_id' => $id, 'draft_saved_at' => $this->stamp()]);
    }

    private function move(int $id, string $direction): TestResponse
    {
        return $this->actingAs($this->team)->post($this->url('/readings/move'), ['publication_id' => $id, 'direction' => $direction, 'draft_saved_at' => $this->stamp()]);
    }

    private function remove(int $id, ?string $stamp = null): TestResponse
    {
        return $this->actingAs($this->team)->delete($this->url('/readings/'.$id), ['draft_saved_at' => $stamp ?? $this->stamp()]);
    }

    /** @return list<int> */
    private function ids(): array
    {
        return UnitDraft::readingIds($this->unit->fresh());
    }

    public function test_search_finds_only_published_publications(): void
    {
        $this->publication('Zebra published study');
        $hidden = $this->publication('Zebra hidden study');
        $hidden->forceFill(['status' => Publication::HIDDEN])->save();
        $merged = $this->publication('Zebra merged study');
        DB::table('publications')->where('id', $merged->id)->update(['status' => Publication::MERGED]);

        $this->actingAs($this->team)->get($this->url('?q=Zebra'))->assertOk()
            ->assertSee('Zebra published study')->assertDontSee('Zebra hidden study')->assertDontSee('Zebra merged study')
            ->assertSee('Add', false)->assertSee('Title, author or DOI');

        $this->actingAs($this->team)->get($this->url('?q=Nothing+like+it'))->assertOk()
            ->assertSee('No published entry found, or all matches are in the readings already.');
    }

    public function test_search_leaves_out_what_is_in_the_readings_already(): void
    {
        $in = $this->publication('Quokka chosen study');
        $this->publication('Quokka other study');
        $this->add($in->id);

        $this->actingAs($this->team)->get($this->url('?q=Quokka'))->assertOk()->assertSee('Quokka other study');
        $html = $this->actingAs($this->team)->get($this->url('?q=Quokka'))->getContent();
        $this->assertSame(1, substr_count($html, 'action="'.url($this->url('/readings')).'"'));
    }

    public function test_search_with_a_forged_list_shows_no_error_page(): void
    {
        foreach (['?q[]=x', '?q[a][b]=x', '?q='.str_repeat('a', 5000)] as $query) {
            $this->actingAs($this->team)->get($this->url($query))->assertOk();
        }
        // Broken characters get the plain page "Bad request" (R1-81).
        $this->actingAs($this->team)->get($this->url('?q=%FF%FE'))->assertStatus(400);
    }

    public function test_add_writes_only_the_draft_not_the_pivot(): void
    {
        $p = $this->publication();

        $this->add($p->id)->assertRedirect(url($this->url()).'#readings')->assertSessionHas('status', 'Added to the readings of the draft.');

        $unit = $this->unit->fresh();
        $this->assertSame([$p->id], $unit->draft['publication_ids']);
        $this->assertSame(0, DB::table('teaching_unit_publication')->count());
        $this->assertSame($this->team->id, $unit->draft_saved_by);
        $this->assertSame(TeachingUnit::DRAFT, $unit->status);
        $this->assertNull($unit->version_minor);
    }

    public function test_add_seeds_the_draft_from_the_published_readings_when_there_is_no_draft(): void
    {
        [$a, $b, $c] = [$this->publication(), $this->publication(), $this->publication()];
        $this->unit->publications()->sync([$b->id => ['position' => 1], $a->id => ['position' => 2]]);

        $this->add($c->id);

        $unit = $this->unit->fresh();
        $this->assertSame([$b->id, $a->id, $c->id], $unit->draft['publication_ids']);
        $this->assertSame($unit->title, $unit->draft['title']);
        $this->assertSame([$b->id, $a->id], $unit->publications()->pluck('publications.id')->all());
    }

    public function test_add_refuses_a_hidden_or_unknown_publication(): void
    {
        $hidden = $this->publication();
        $hidden->forceFill(['status' => Publication::HIDDEN])->save();

        $merged = $this->publication();
        DB::table('publications')->where('id', $merged->id)->update(['status' => Publication::MERGED]);

        foreach ([$hidden->id, $merged->id, 999999, 'abc', ''] as $bad) {
            $this->add($bad)->assertSessionHasErrors(['readings' => 'Choose a publication from the search.']);
        }
        $this->assertNull($this->unit->fresh()->draft);
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_add_refuses_a_duplicate(): void
    {
        $p = $this->publication();
        $this->add($p->id);

        $this->add($p->id)->assertSessionHasErrors(['readings' => 'It is in the readings already.']);

        $this->assertSame([$p->id], $this->ids());
        $this->assertSame(1, TeachingLog::count());
    }

    public function test_add_refuses_the_eleventh(): void
    {
        $ids = [];
        for ($i = 0; $i < 10; $i++) {
            $ids[] = $p = $this->publication();
            $this->add($p->id)->assertSessionHasNoErrors();
        }
        $extra = $this->publication();

        $this->add($extra->id)->assertSessionHasErrors(['readings' => 'At most 10 essential readings.']);

        $this->assertCount(10, $this->ids());
        $this->assertNotContains($extra->id, $this->ids());
    }

    public function test_move_up_and_down_changes_the_order(): void
    {
        [$a, $b, $c] = [$this->publication(), $this->publication(), $this->publication()];
        foreach ([$a, $b, $c] as $p) {
            $this->add($p->id);
        }

        $this->move($c->id, 'up')->assertSessionHas('status', 'The order is saved in the draft.');
        $this->assertSame([$a->id, $c->id, $b->id], $this->ids());

        $this->move($a->id, 'down');
        $this->assertSame([$c->id, $a->id, $b->id], $this->ids());
        $this->assertSame(0, DB::table('teaching_unit_publication')->count());
    }

    public function test_move_at_the_edge_changes_nothing(): void
    {
        [$a, $b] = [$this->publication(), $this->publication()];
        $this->add($a->id);
        $this->add($b->id);
        $logs = TeachingLog::count();
        $stamp = $this->stamp();

        $this->move($a->id, 'up')->assertSessionHasErrors('readings');
        $this->move($b->id, 'down')->assertSessionHasErrors('readings');
        $this->move($this->publication()->id, 'up')->assertSessionHasErrors(['readings' => 'Nothing changed: it was not in the readings.']);

        $this->assertSame([$a->id, $b->id], $this->ids());
        $this->assertSame($stamp, $this->stamp());
        $this->assertSame($logs, TeachingLog::count());
    }

    public function test_remove_drops_the_reading(): void
    {
        [$a, $b] = [$this->publication(), $this->publication()];
        $this->add($a->id);
        $this->add($b->id);

        $this->remove($a->id)->assertSessionHas('status', 'Removed from the readings of the draft.');
        $this->assertSame([$b->id], $this->ids());

        $this->remove($a->id)->assertSessionHasErrors(['readings' => 'Nothing changed: it was not in the readings.']);
        $this->assertSame([$b->id], $this->ids());
    }

    public function test_a_hidden_reading_can_still_be_removed(): void
    {
        $p = $this->publication();
        $this->add($p->id);
        $p->forceFill(['status' => Publication::HIDDEN])->save();

        $this->remove($p->id)->assertSessionHasNoErrors();

        $this->assertSame([], $this->ids());
    }

    public function test_reading_actions_refuse_a_stale_stamp(): void
    {
        [$a, $b] = [$this->publication(), $this->publication()];
        $old = $this->stamp();
        $this->add($a->id);
        $stale = 'Someone else saved this draft in the meantime. Reload the page.';

        $this->add($b->id, ['draft_saved_at' => $old])->assertSessionHasErrors(['readings' => $stale]);
        $this->move($a->id, 'up');
        $this->actingAs($this->team)->post($this->url('/readings/move'), ['publication_id' => $a->id, 'direction' => 'down', 'draft_saved_at' => $old])
            ->assertSessionHasErrors(['readings' => $stale]);
        $this->remove($a->id, $old)->assertSessionHasErrors(['readings' => $stale]);

        $this->assertSame([$a->id], $this->ids());
        $this->assertSame(1, TeachingLog::count());
    }

    public function test_reading_actions_keep_the_editor_keys(): void
    {
        $p = $this->publication();
        $this->actingAs($this->team)->put($this->url(), ['title' => 'Saved title', 'draft_saved_at' => ''])->assertSessionHasNoErrors();
        $this->unit->refresh()->forceFill(['draft' => array_replace($this->unit->draft, ['recording_id' => 'abc12345'])])->save();

        $this->add($p->id);
        $draft = $this->unit->fresh()->draft;
        $this->assertSame('Saved title', $draft['title']);
        $this->assertSame('abc12345', $draft['recording_id']);

        // And the other way round: the editor keeps the readings.
        $this->actingAs($this->team)->put($this->url(), ['title' => 'Saved again', 'draft_saved_at' => $this->stamp()])->assertSessionHasNoErrors();
        $draft = $this->unit->fresh()->draft;
        $this->assertSame('Saved again', $draft['title']);
        $this->assertSame([$p->id], $draft['publication_ids']);
    }

    public function test_each_reading_action_logs_draft_saved_with_the_actor(): void
    {
        [$a, $b] = [$this->publication('Marmot study one'), $this->publication('Marmot study two')];
        $this->add($a->id);
        $this->add($b->id);
        $this->move($b->id, 'up');
        $this->remove($a->id);

        $lines = TeachingLog::orderBy('id')->get();
        $this->assertCount(4, $lines);
        foreach ($lines as $line) {
            $this->assertSame(TeachingLog::DRAFT_SAVED, $line->action);
            $this->assertSame($this->team->id, $line->actor_id);
            $this->assertSame($this->unit->id, $line->teaching_unit_id);
            $this->assertNull($line->detail);
        }
    }

    public function test_a_reading_no_longer_published_is_marked_in_the_editor(): void
    {
        $p = $this->publication('Okapi study of old');
        $this->add($p->id);
        $p->forceFill(['status' => Publication::HIDDEN])->save();

        $this->actingAs($this->team)->get($this->url())->assertOk()->assertSee('Okapi study of old')->assertSee('No longer in the database');
    }

    public function test_the_editor_shows_move_buttons_only_where_they_can_work(): void
    {
        [$a, $b] = [$this->publication(), $this->publication()];
        $this->add($a->id);
        $this->add($b->id);

        $html = $this->actingAs($this->team)->get($this->url())->getContent();

        $this->assertSame(1, substr_count($html, 'Move up'));
        $this->assertSame(1, substr_count($html, 'Move down'));
        $this->assertSame(2, substr_count($html, '>Remove<'));
        $this->assertStringContainsString('Changes to the readings are saved in the draft at once. Save your other changes first.', $html);
    }

    public function test_titles_in_search_and_list_are_escaped(): void
    {
        $evil = $this->publication('<script>alert(1)</script> study');
        $this->actingAs($this->team)->get($this->url('?q=alert'))->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;alert(1)&lt;/script&gt; study', false);

        $this->add($evil->id, ['q' => '<b>x</b>']);
        $this->actingAs($this->team)->get($this->url('?q=<i>x</i>'))->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)->assertDontSee('<i>x</i>', false);
    }

    public function test_forged_lists_give_validation_errors(): void
    {
        $p = $this->publication();
        $actor = $this->actingAs($this->team);

        $actor->post($this->url('/readings'), ['publication_id' => [$p->id], 'draft_saved_at' => ''])->assertSessionHasErrors('readings');
        $actor->post($this->url('/readings'), ['publication_id' => $p->id, 'draft_saved_at' => ['x']])->assertSessionHasErrors('readings');
        $actor->post($this->url('/readings'), ['publication_id' => $p->id])->assertSessionHasErrors('readings');
        $actor->post($this->url('/readings'), ['publication_id' => '99999999999999999999', 'draft_saved_at' => ''])->assertSessionHasErrors('readings');
        $actor->post($this->url('/readings/move'), ['publication_id' => $p->id, 'direction' => ['up'], 'draft_saved_at' => ''])->assertSessionHasErrors('readings');
        $actor->post($this->url('/readings/move'), ['publication_id' => $p->id, 'direction' => 'sideways', 'draft_saved_at' => ''])->assertSessionHasErrors('readings');
        $actor->post($this->url('/readings/move'), ['publication_id' => [1], 'direction' => 'up', 'draft_saved_at' => ''])->assertSessionHasErrors('readings');
        $actor->delete($this->url('/readings/'.$p->id), ['draft_saved_at' => ['x']])->assertSessionHasErrors('readings');
        $actor->post($this->url('/readings'), ['publication_id' => $p->id, 'draft_saved_at' => '', 'q' => ['x']])->assertRedirect(url($this->url()).'#readings');

        $this->assertSame(1, TeachingLog::count());
    }

    public function test_a_withheld_unit_refuses_reading_actions(): void
    {
        $p = $this->publication();
        $id = DB::table('teaching_units')->insertGetId([
            'slug' => 'raw-withheld', 'title' => 'Equality Work in Esports', 'speaker_line' => 'X (example)', 'topic' => 'T',
            'level' => 'Master', 'prerequisites' => 'None', 'status' => 'draft', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($this->team)->post('/admin/teaching/units/'.$id.'/readings', ['publication_id' => $p->id, 'draft_saved_at' => ''])
            ->assertSessionHasErrors(['readings' => WithheldTalks::MESSAGE]);

        $this->assertNull(DB::table('teaching_units')->where('id', $id)->value('draft'));
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_a_reading_whose_publication_row_is_gone_can_be_removed(): void
    {
        $p = $this->publication();
        $this->add($p->id);
        DB::table('teaching_unit_publication')->where('publication_id', $p->id)->delete();
        DB::table('publications')->where('id', $p->id)->delete();

        $this->actingAs($this->team)->get($this->url())->assertOk()->assertSee('No longer in the database');
        $this->remove($p->id)->assertSessionHasNoErrors()->assertSessionHas('status', 'Removed from the readings of the draft.');

        $this->assertSame([], $this->ids());
    }
}
