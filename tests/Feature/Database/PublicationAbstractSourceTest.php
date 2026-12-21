<?php

namespace Tests\Feature\Database;

use App\Enums\Role;
use App\Models\Publication;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** R2-27: where the abstract came from, shown to members under the abstract, kept in step by the editor. */
class PublicationAbstractSourceTest extends TestCase
{
    use RefreshDatabase;

    private const TEXT = 'Invented players reported less sleep and more stress during the invented season.';

    private Publication $entry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-21 12:00');
        $this->entry = Publication::factory()->create([
            'title' => 'Esports psychology and stress', 'authors' => 'Example, A., & Sample, B.', 'year' => 2022,
            'doi' => '10.9999/stress', 'summary' => 'Stress among players.',
            'abstract' => self::TEXT, 'abstract_source' => 'crossref', 'abstract_loaded_at' => '2026-12-01 10:00:00',
        ]);
    }

    private function lead(): User
    {
        return User::factory()->withRoles(Role::DatabaseLead)->create();
    }

    /** @return array<string, mixed> */
    private function form(array $override = []): array
    {
        return $override + [
            'type' => 'article', 'title' => 'Esports psychology and stress', 'authors' => 'Example, A., & Sample, B.',
            'year' => '2022', 'venue' => $this->entry->venue, 'doi' => '10.9999/stress', 'url' => '',
            'language' => 'en', 'topic' => 'Psychology', 'open_access' => '1', 'summary' => 'Stress among players.',
            'abstract' => self::TEXT, 'keywords' => '',
        ];
    }

    private function member(): User
    {
        return User::factory()->create();
    }

    public function test_a_member_sees_via_crossref_under_the_abstract(): void
    {
        $html = (string) $this->actingAs($this->member())->get('/database/'.$this->entry->slug)->assertOk()
            ->assertSee('<p class="x-small x-muted">Abstract from the publication, via Crossref</p>', false)->getContent();

        $this->assertGreaterThan(strpos($html, self::TEXT), strpos($html, 'via Crossref'));
        $this->assertLessThan(strpos($html, 'Cite this publication'), strpos($html, 'via Crossref'));
    }

    public function test_a_member_sees_via_openalex(): void
    {
        $this->entry->forceFill(['abstract_source' => 'openalex'])->save();

        $this->actingAs($this->member())->get('/database/'.$this->entry->slug)->assertOk()
            ->assertSee('Abstract from the publication, via OpenAlex')->assertDontSee('via Crossref');
    }

    public function test_no_source_line_for_table_and_editor(): void
    {
        foreach (['table', 'editor', null] as $source) {
            $this->entry->forceFill(['abstract_source' => $source])->save();

            $this->actingAs($this->member())->get('/database/'.$this->entry->slug)->assertOk()
                ->assertSee(self::TEXT)->assertDontSee(', via ');
        }
    }

    public function test_a_guest_and_a_signed_in_non_member_see_neither_abstract_nor_source_line(): void
    {
        $nonMember = User::factory()->create();
        $nonMember->roles()->delete();

        foreach ([null, $nonMember] as $user) {
            $response = $user ? $this->actingAs($user)->get('/database/'.$this->entry->slug) : $this->get('/database/'.$this->entry->slug);
            $response->assertOk()->assertDontSee(self::TEXT)->assertDontSee('via Crossref')->assertDontSee('Abstract from the publication');
        }
    }

    public function test_the_about_card_says_nothing_about_the_abstract(): void
    {
        $html = (string) $this->actingAs($this->member())->get('/database/'.$this->entry->slug)->assertOk()->getContent();
        $card = substr($html, (int) strpos($html, 'About this entry'));
        $card = substr($card, 0, (int) strpos($card, '</dl>'));

        $this->assertStringContainsString('Details from', $card);
        $this->assertStringNotContainsString('Crossref', $card);
        $this->assertStringNotContainsString('bstract', $card);
    }

    public function test_source_and_date_never_leave_through_json_or_arrays(): void
    {
        foreach ([$this->entry->toArray(), Publication::query()->get()->toArray()[0]] as $array) {
            $this->assertArrayNotHasKey('abstract_source', $array);
            $this->assertArrayNotHasKey('abstract_loaded_at', $array);
        }
        $this->assertStringNotContainsString('crossref', $this->entry->toJson());
        $this->assertStringNotContainsString('abstract_loaded_at', $this->entry->toJson());
    }

    public function test_an_editor_change_marks_editor_and_sets_the_date(): void
    {
        $this->actingAs($this->lead())->put('/admin/database/entries/'.$this->entry->id, $this->form(['abstract' => 'Corrected by the team.']))
            ->assertSessionHasNoErrors();

        $entry = $this->entry->fresh();
        $this->assertSame('Corrected by the team.', $entry->abstract);
        $this->assertSame('editor', $entry->abstract_source);
        $this->assertTrue($entry->abstract_loaded_at->equalTo(now()));
    }

    public function test_the_form_says_where_a_loaded_abstract_came_from(): void
    {
        $this->actingAs($this->lead())->get('/admin/database/entries/'.$this->entry->id)->assertOk()
            ->assertSee('Loaded from Crossref. If you change it, it counts as written by the team.');

        $this->entry->forceFill(['abstract_source' => 'editor'])->save();
        $this->actingAs($this->lead())->get('/admin/database/entries/'.$this->entry->id)->assertOk()->assertDontSee('Loaded from');
    }

    public function test_clearing_the_abstract_keeps_it_from_being_loaded_again(): void
    {
        $this->actingAs($this->lead())->put('/admin/database/entries/'.$this->entry->id, $this->form(['abstract' => '']))->assertSessionHasNoErrors();

        $entry = $this->entry->fresh();
        $this->assertNull($entry->abstract);
        $this->assertSame('editor', $entry->abstract_source);
        $this->assertTrue($entry->abstract_loaded_at->equalTo(now()));
    }

    public function test_saving_without_changing_the_abstract_keeps_its_source(): void
    {
        $this->actingAs($this->lead())->put('/admin/database/entries/'.$this->entry->id, $this->form(['summary' => 'Another summary.']))->assertSessionHasNoErrors();

        $entry = $this->entry->fresh();
        $this->assertSame('crossref', $entry->abstract_source);
        $this->assertSame('2026-12-01 10:00:00', $entry->abstract_loaded_at->format('Y-m-d H:i:s'));
    }

    public function test_line_breaks_sent_by_the_browser_are_no_change_of_the_abstract(): void
    {
        $this->entry->forceFill(['abstract' => "First paragraph.\n\nSecond paragraph.", 'abstract_source' => 'table', 'abstract_loaded_at' => '2026-12-01 10:00:00'])->save();

        $this->actingAs($this->lead())->put('/admin/database/entries/'.$this->entry->id, $this->form(['abstract' => "First paragraph.\r\n\r\nSecond paragraph.", 'summary' => 'Another summary.']))->assertSessionHasNoErrors();

        $entry = $this->entry->fresh();
        $this->assertSame('table', $entry->abstract_source);
        $this->assertSame('2026-12-01 10:00:00', $entry->abstract_loaded_at->format('Y-m-d H:i:s'));
    }

    public function test_changing_the_doi_without_abstract_lets_it_be_asked_again(): void
    {
        $this->entry->forceFill(['abstract' => null, 'abstract_source' => null, 'abstract_loaded_at' => '2026-12-01 10:00:00'])->save();

        $this->actingAs($this->lead())->put('/admin/database/entries/'.$this->entry->id, $this->form(['abstract' => '', 'doi' => '10.9999/corrected']))->assertSessionHasNoErrors();

        $this->assertNull($this->entry->fresh()->abstract_loaded_at);
    }

    public function test_adding_by_hand_with_an_abstract_marks_editor(): void
    {
        $this->actingAs($this->lead())->post('/admin/database/entries', $this->form(['title' => 'A brand new invented study', 'doi' => '10.9999/new', 'abstract' => 'Typed in by the team.']))
            ->assertSessionHasNoErrors();
        $this->actingAs($this->lead())->post('/admin/database/entries', $this->form(['title' => 'Another new invented study', 'doi' => '10.9999/new2', 'abstract' => '']))
            ->assertSessionHasNoErrors();

        $with = Publication::where('doi', '10.9999/new')->firstOrFail();
        $this->assertSame('editor', $with->abstract_source);
        $this->assertTrue($with->abstract_loaded_at->equalTo(now()));
        $without = Publication::where('doi', '10.9999/new2')->firstOrFail();
        $this->assertNull($without->abstract_source);
        $this->assertNull($without->abstract_loaded_at);
    }

    public function test_the_migration_marks_existing_abstracts(): void
    {
        $migration = require base_path('database/migrations/2027_01_30_100000_add_keywords_and_abstract_source_to_publications.php');
        $imported = Publication::factory()->create(['source' => 'import', 'abstract' => 'From the old table.']);
        $manual = Publication::factory()->create(['source' => 'manual', 'abstract' => 'Typed by the team.']);
        $without = Publication::factory()->create(['source' => 'import', 'abstract' => null]);
        $migration->down();
        $this->assertFalse(Schema::hasColumn('publications', 'keywords'));

        $migration->up();

        $this->assertSame('table', DB::table('publications')->where('id', $imported->id)->value('abstract_source'));
        $this->assertSame('editor', DB::table('publications')->where('id', $manual->id)->value('abstract_source'));
        $this->assertNotNull(DB::table('publications')->where('id', $manual->id)->value('abstract_loaded_at'));
        $this->assertNull(DB::table('publications')->where('id', $without->id)->value('abstract_source'));
        $this->assertNull(DB::table('publications')->where('id', $without->id)->value('abstract_loaded_at'));
        $this->assertNull(DB::table('publications')->where('id', $without->id)->value('keywords'));
    }
}
