<?php

namespace Tests\Feature\Admin;

use App\Database\DuplicateFinder;
use App\Enums\Role;
use App\Models\Publication;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** R2-20: the list, the comparison and the confirmation page. All data is invented. */
class DatabaseDuplicatesTest extends TestCase
{
    use RefreshDatabase;

    private User $lead;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lead = User::factory()->withRoles(Role::DatabaseLead)->create();
    }

    private function entry(string $title, string $authors, int $year, array $over = []): Publication
    {
        $entry = new Publication($over + ['type' => 'article', 'title' => $title, 'authors' => $authors, 'year' => $year, 'venue' => 'Journal of Invented Studies (example)', 'language' => 'en', 'source' => 'manual']);
        $entry->save();

        return $entry;
    }

    private function fresh(): static
    {
        return $this->withSession(['auth.password_confirmed_at' => now()->unix()]);
    }

    public function test_pairs_with_the_same_title_and_year_are_listed(): void
    {
        $a = $this->entry('Stress in esports', 'Scholz, T.', 2022);
        $b = $this->entry('Stress in esports', 'Brandt, L.', 2022);
        $this->entry('Stress in esports', 'Other, A.', 2020);

        $this->actingAs($this->lead)->get('/admin/database/duplicates')->assertOk()
            ->assertSee('<title>Duplicates | Database | Admin area', false)
            ->assertSee('Possible duplicates')
            ->assertSee('Published entries with the same title and year, or the same title and first author. At most 50 pairs are shown.')
            ->assertSee('Same title and year')
            ->assertSee('href="'.route('admin.database.duplicates.compare', [$a->id, $b->id]).'"', false)
            ->assertSee('aria-current="page">Duplicates</a>', false);
    }

    public function test_pairs_with_the_same_title_and_first_author_are_listed(): void
    {
        $a = $this->entry('Stress in esports', 'Scholz, T., & Brandt, L.', 2022);
        $b = $this->entry('Stress in esports', 'Scholz, T.', 2023);

        $pairs = (new DuplicateFinder)->pairs();
        $this->assertCount(1, $pairs);
        $this->assertSame([$a->id, $b->id], [$pairs[0]['a']->id, $pairs[0]['b']->id]);
        $this->actingAs($this->lead)->get('/admin/database/duplicates')->assertSee('Same title and first author');
    }

    public function test_folding_ignores_case_accents_and_punctuation(): void
    {
        $this->entry('Stress: Étude of E-Sports players!', 'Müller, T.', 2022);
        $this->entry('stress etude of e sports players', 'Muller, T.', 2022);

        $this->assertCount(1, (new DuplicateFinder)->pairs());
    }

    public function test_hidden_and_merged_entries_are_not_paired(): void
    {
        $a = $this->entry('Stress in esports', 'Scholz, T.', 2022);
        $b = $this->entry('Stress in esports', 'Scholz, T.', 2022);
        $c = $this->entry('Stress in esports', 'Scholz, T.', 2022);
        $b->forceFill(['status' => Publication::HIDDEN])->save();
        $c->forceFill(['status' => Publication::MERGED, 'merged_into_id' => $a->id])->save();

        $this->assertSame([], (new DuplicateFinder)->pairs());
    }

    public function test_at_most_50_pairs_are_shown(): void
    {
        // Nine groups of six make 54 pairs: the list stops at 50.
        foreach (range(1, 9) as $group) {
            foreach (range(1, 6) as $i) {
                $this->entry('Invented group title '.$group, 'Surname'.$i.', A.', 2020 + $i % 2);
            }
        }

        $pairs = (new DuplicateFinder)->pairs();
        $this->assertCount(50, $pairs);
        $ids = array_map(fn ($p) => $p['b']->id, $pairs);
        $sorted = $ids;
        rsort($sorted);
        $this->assertSame($sorted, $ids);
    }

    public function test_the_empty_list_says_so(): void
    {
        $this->actingAs($this->lead)->get('/admin/database/duplicates')->assertOk()->assertSee('No possible duplicates found.');
    }

    public function test_the_comparison_shows_both_entries_and_keep_buttons(): void
    {
        $a = $this->entry('Stress in esports', 'Scholz, T.', 2022, ['doi' => '10.9999/a', 'topic' => 'Psychology', 'summary' => 'First summary.']);
        $b = $this->entry('Stress in esports', 'Brandt, L.', 2022);
        $user = User::factory()->create();
        DB::table('saved_publications')->insert(['user_id' => $user->id, 'publication_id' => $a->id, 'created_at' => now()]);

        $this->actingAs($this->lead)->get(route('admin.database.duplicates.compare', [$a->id, $b->id]))->assertOk()
            ->assertSee('Compare two entries')
            ->assertSee('10.9999/a')->assertSee('First summary.')->assertSee('Scholz, T.')->assertSee('Brandt, L.')
            ->assertSee('Saved by')->assertSee('1 member')->assertSee('0 members')->assertSee('0 reading lists')
            ->assertSee('href="'.route('admin.database.duplicates.confirm', [$b->id, $a->id]).'"', false)
            ->assertSee('href="'.route('admin.database.duplicates.confirm', [$a->id, $b->id]).'"', false)
            ->assertSee('Keep this one')->assertSee('Back to the duplicates');

        $b->forceFill(['status' => Publication::HIDDEN])->save();
        $this->actingAs($this->lead)->get(route('admin.database.duplicates.compare', [$a->id, $b->id]))->assertOk()
            ->assertSee('Show it again under Entries first.')->assertDontSee('Keep this one');
        $this->actingAs($this->lead)->get(route('admin.database.duplicates.compare', [$a->id, $a->id]))->assertOk()
            ->assertSee('an entry cannot be merged with itself.')->assertDontSee('Keep this one');
    }

    public function test_two_entries_that_differ_only_in_journal_and_address_can_be_told_apart(): void
    {
        $a = $this->entry('Stress in esports', 'Scholz, T.', 2022, ['venue' => 'Journal One (example)', 'url' => 'https://example.org/one']);
        $b = $this->entry('Stress in esports', 'Scholz, T.', 2022, ['venue' => 'Journal Two (example)']);

        $this->actingAs($this->lead)->get(route('admin.database.duplicates.compare', [$a->id, $b->id]))->assertOk()
            ->assertSee('<dt>Address</dt><dd>https://example.org/one</dd>', false)->assertSee('<dt>Address</dt><dd>None</dd>', false)
            ->assertSee('/database/'.$a->slug.'<', false)->assertSee('/database/'.$b->slug.'<', false)
            ->assertDontSee('<dd>manual</dd>', false);
        $this->fresh()->actingAs($this->lead)->get(route('admin.database.duplicates.confirm', [$a->id, $b->id]))->assertOk()
            ->assertSee('(Scholz, T., 2022, Journal Two (example)), /database/'.$b->slug.'</dd>', false)
            ->assertSee('(Scholz, T., 2022, Journal One (example)), /database/'.$a->slug.'</dd>', false);
    }

    public function test_titles_and_authors_are_escaped_on_all_three_pages(): void
    {
        $a = $this->entry('Stress <script>alert(1)</script>', 'Scholz <b>T</b>.', 2022);
        $b = $this->entry('Stress <script>alert(1)</script>', 'Scholz <b>T</b>.', 2022, ['venue' => 'Journal <i>x</i>']);

        foreach ([
            '/admin/database/duplicates',
            route('admin.database.duplicates.compare', [$a->id, $b->id], false),
            route('admin.database.duplicates.confirm', [$a->id, $b->id], false),
        ] as $url) {
            $this->fresh()->actingAs($this->lead)->get($url)->assertOk()
                ->assertDontSee('<script>alert(1)</script>', false)->assertDontSee('<b>T</b>', false)->assertDontSee('<i>x</i>', false)
                ->assertSee('Stress &lt;script&gt;', false);
        }
    }

    public function test_the_confirmation_lists_counts_and_filled_fields_without_member_names(): void
    {
        $keep = $this->entry('Stress in esports', 'Scholz, T.', 2022, ['topic' => 'Psychology']);
        $dup = $this->entry('Stress in esports', 'Scholz, T.', 2022, ['doi' => '10.9999/dup', 'summary' => 'Dup summary.']);
        [$u1, $u2] = User::factory()->count(2)->create(['first_name' => 'Zebulon', 'last_name' => 'Quillfeather'])->all();
        foreach ([[$u1, $dup], [$u2, $dup], [$u2, $keep]] as [$u, $p]) {
            DB::table('saved_publications')->insert(['user_id' => $u->id, 'publication_id' => $p->id, 'created_at' => now()]);
        }
        DB::table('publication_reports')->insert(['publication_id' => $dup->id, 'note' => 'Invented.', 'status' => 'open', 'created_at' => now()]);

        $page = $this->fresh()->actingAs($this->lead)->get(route('admin.database.duplicates.confirm', [$dup->id, $keep->id]))->assertOk()
            ->assertSee('Keep this entry and merge the other into it?')
            ->assertSee("Saved in 2 members' libraries (1 of them saved both, they keep one)")
            ->assertSee('0 reading lists')->assertSee('1 problem report')->assertSee('0 teaching units (published readings or drafts)')
            ->assertSee('0 found articles marked as already in the database')
            ->assertSee('Filled in from the other entry: DOI, Summary')
            ->assertSee("The other entry's address leads to the kept entry from now on. Nothing is deleted. A merge cannot be undone.", false)
            ->assertSee('Merge the entries')->assertSee('Back to the comparison');
        $page->assertDontSee('Zebulon')->assertDontSee('Quillfeather');
        // Opening the page changes nothing.
        $this->assertSame(Publication::PUBLISHED, $dup->fresh()->status);

        $same = $this->entry('Another', 'Other, A.', 2021);
        $this->fresh()->actingAs($this->lead)->get(route('admin.database.duplicates.confirm', [$same->id, $keep->id]))->assertOk()->assertSee('Nothing is filled in.');
    }

    public function test_the_merge_goes_through_the_page_and_says_so(): void
    {
        $keep = $this->entry('Stress in esports', 'Scholz, T.', 2022);
        $dup = $this->entry('Stress in esports', 'Scholz, T.', 2022);

        $this->fresh()->actingAs($this->lead)->post(route('admin.database.duplicates.merge', [$dup->id, $keep->id]))
            ->assertRedirect(route('admin.database.duplicates'))
            ->assertSessionHas('status', 'Merged. The address of the other entry now leads to the kept entry.');
        $this->fresh()->actingAs($this->lead)->post(route('admin.database.duplicates.merge', [$dup->id, $keep->id]))
            ->assertSessionHas('status', 'Nothing changed: this entry was merged already.');
        $this->fresh()->actingAs($this->lead)->get(route('admin.database.duplicates.confirm', [$keep->id, $dup->id]))
            ->assertRedirect(route('admin.database.duplicates'))
            ->assertSessionHas('status', 'Not merged: the entry to keep was merged into another entry.');
    }

    public function test_compare_and_confirm_show_the_new_kinds_but_no_literature_id_and_no_reviewer(): void
    {
        $keep = $this->entry('Stress in esports', 'Scholz, T.', 2022);
        $dup = $this->entry('Stress in esports', 'Scholz, T.', 2022);
        $reviewer = User::factory()->create(['first_name' => 'Zebulon', 'last_name' => 'Quillfeather']);
        $dup->setTopics(['mental-health']);
        $dup->setThemes(['burnout']);
        $dup->setCountries(['KR']);
        $dup->forceFill(['method' => 'survey', 'citations' => 0, 'citations_on' => '2026-12-01', 'literature_id' => 'w-secret-1', 'review' => Publication::REVIEWED, 'reviewed_by' => $reviewer->id, 'reviewed_at' => now()])->save();
        $keep->forceFill(['review' => Publication::OPEN])->save();

        $compare = $this->fresh()->actingAs($this->lead)->get(route('admin.database.duplicates.compare', [$dup->id, $keep->id]))->assertOk()
            ->assertSee('Mental health, stress and well-being')->assertSee('Burnout')->assertSee('Survey and statistics')->assertSee('South Korea')
            ->assertSee('<dt>Citations</dt><dd>0</dd>', false)->assertSee('<dd>Reviewed</dd>', false)->assertSee('<dd>Not reviewed yet</dd>', false);
        $confirm = $this->fresh()->actingAs($this->lead)->get(route('admin.database.duplicates.confirm', [$dup->id, $keep->id]))->assertOk()
            ->assertSee('Topics, Themes, Method, Countries of the authors, Number of citations, Review, Connection to the literature database');
        foreach ([$compare, $confirm] as $page) {
            $page->assertDontSee('w-secret-1')->assertDontSee('Quillfeather');
        }
    }
}
