<?php

namespace Tests\Feature\Admin;

use App\Database\CandidateQueue;
use App\Database\PublicationMerger;
use App\Database\SavedLibrary;
use App\Enums\Role;
use App\Models\DatabaseLog;
use App\Models\Publication;
use App\Models\PublicationCandidate;
use App\Models\ReadingList;
use App\Models\Researcher;
use App\Models\TeachingUnit;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/** R2-20: what a merge moves, fills and refuses. All data is invented. */
class DatabaseMergeTest extends TestCase
{
    use RefreshDatabase;

    private Publication $dup;

    private Publication $kept;

    private User $lead;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dup = Publication::factory()->create(['title' => 'Stress in esports', 'authors' => 'Scholz, T.', 'year' => 2022, 'doi' => null, 'topic' => null, 'summary' => null]);
        $this->kept = Publication::factory()->create(['title' => 'Stress in esports', 'authors' => 'Scholz, T.', 'year' => 2022, 'doi' => null, 'topic' => 'Psychology', 'summary' => 'Kept summary.']);
        $this->lead = User::factory()->withRoles(Role::DatabaseLead)->create();
    }

    private function merge(?Publication $dup = null, ?Publication $kept = null): ?string
    {
        return app(PublicationMerger::class)->merge(($dup ?? $this->dup)->id, ($kept ?? $this->kept)->id, $this->lead);
    }

    private function save(User $user, Publication $publication, ?string $at = null): void
    {
        DB::table('saved_publications')->insert(['user_id' => $user->id, 'publication_id' => $publication->id, 'created_at' => $at ?? now()]);
    }

    private function list(string $slug, string $order = ReadingList::NEWEST_FIRST): ReadingList
    {
        $list = new ReadingList(['slug' => $slug, 'name' => 'List '.$slug, 'note' => 'Invented.', 'order' => $order, 'position' => 10]);
        $list->forceFill(['status' => ReadingList::PUBLISHED])->save();

        return $list;
    }

    /** @param  list<int>  $ids */
    private function unit(array $ids, bool $draft = false, array $over = []): TeachingUnit
    {
        $unit = TeachingUnit::factory()->create($over);
        foreach ($ids as $i => $id) {
            DB::table('teaching_unit_publication')->insert(['teaching_unit_id' => $unit->id, 'publication_id' => $id, 'position' => $i + 1]);
        }
        if ($draft) {
            $unit->forceFill(['draft' => ['title' => $unit->title, 'publication_ids' => $ids], 'draft_saved_at' => now()->subDay(), 'draft_saved_by' => $this->lead->id])->save();
        }

        return $unit;
    }

    public function test_saves_move_without_duplicates_and_keep_their_dates(): void
    {
        [$a, $b, $c] = User::factory()->count(3)->create()->all();
        $this->save($a, $this->dup, '2026-01-01 10:00:00');
        $this->save($b, $this->dup, '2026-02-01 10:00:00');
        $this->save($b, $this->kept, '2026-03-01 10:00:00');
        $this->save($c, $this->kept, '2026-04-01 10:00:00');

        $this->assertNull($this->merge());

        $rows = DB::table('saved_publications')->orderBy('user_id')->get();
        $this->assertCount(3, $rows);
        $this->assertSame([$this->kept->id], $rows->pluck('publication_id')->unique()->all());
        $this->assertSame('2026-01-01 10:00:00', $rows->firstWhere('user_id', $a->id)->created_at);
        $this->assertSame('2026-03-01 10:00:00', $rows->firstWhere('user_id', $b->id)->created_at);
    }

    public function test_a_merge_never_raises_a_library_above_500(): void
    {
        $user = User::factory()->create();
        for ($i = 1; $i <= 498; $i++) {
            $p = new Publication(['type' => 'article', 'title' => 'Invented filler '.$i, 'authors' => 'Filler'.$i.', A.', 'year' => 2020, 'venue' => 'Journal (example)', 'language' => 'en', 'source' => 'manual']);
            $p->save();
            $this->save($user, $p);
        }
        $this->save($user, $this->dup);
        $this->save($user, $this->kept);
        $library = new SavedLibrary;
        $this->assertSame(500, $library->count($user));

        $this->assertNull($this->merge());

        $this->assertSame(499, (new SavedLibrary)->count($user));
        $this->assertLessThanOrEqual(SavedLibrary::LIMIT, DB::table('saved_publications')->where('user_id', $user->id)->count());
    }

    public function test_reading_list_rows_move_without_duplicates(): void
    {
        $both = $this->list('both');
        $only = $this->list('only', ReadingList::OLDEST_FIRST);
        $both->publications()->attach([$this->dup->id => ['added_at' => '2026-01-01 00:00:00'], $this->kept->id => ['added_at' => '2026-02-02 00:00:00']]);
        $only->publications()->attach($this->dup->id, ['added_at' => '2026-03-03 00:00:00']);

        $this->assertNull($this->merge());

        $this->assertSame(0, DB::table('reading_list_publication')->where('publication_id', $this->dup->id)->count());
        $rows = DB::table('reading_list_publication')->orderBy('reading_list_id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame('2026-02-02 00:00:00', $rows->firstWhere('reading_list_id', $both->id)->added_at);
        $this->assertSame('2026-03-03 00:00:00', $rows->firstWhere('reading_list_id', $only->id)->added_at);
        $this->assertSame([$this->kept->id], $both->fresh()->entries()->pluck('id')->all());
    }

    public function test_reports_move_to_the_kept_entry(): void
    {
        foreach (['open', 'done'] as $status) {
            DB::table('publication_reports')->insert(['publication_id' => $this->dup->id, 'note' => 'Invented note.', 'status' => $status, 'created_at' => now()]);
        }

        $this->assertNull($this->merge());

        $this->assertSame(2, DB::table('publication_reports')->where('publication_id', $this->kept->id)->count());
        $this->assertSame(0, DB::table('publication_reports')->where('publication_id', $this->dup->id)->count());
    }

    public function test_candidates_marked_duplicate_move_and_published_ones_stay(): void
    {
        $dupe = PublicationCandidate::factory()->create(['status' => PublicationCandidate::DUPLICATE]);
        $dupe->forceFill(['publication_id' => $this->dup->id])->save();
        $published = PublicationCandidate::factory()->create(['status' => PublicationCandidate::PUBLISHED]);
        $published->forceFill(['publication_id' => $this->dup->id])->save();
        $new = PublicationCandidate::factory()->create(['status' => PublicationCandidate::NEW]);
        $new->forceFill(['publication_id' => $this->dup->id])->save();

        $this->assertNull($this->merge());

        $this->assertSame($this->kept->id, $dupe->fresh()->publication_id);
        $this->assertSame($this->dup->id, $published->fresh()->publication_id);
        $this->assertSame($this->dup->id, $new->fresh()->publication_id);
    }

    public function test_queue_undo_of_a_merged_entry_is_refused_and_the_kept_entry_stays_public(): void
    {
        $published = PublicationCandidate::factory()->create(['status' => PublicationCandidate::PUBLISHED, 'decided_at' => now(), 'decided_by' => $this->lead->id]);
        $published->forceFill(['publication_id' => $this->dup->id])->save();

        $this->assertNull($this->merge());

        $outcome = app(CandidateQueue::class)->undo($published->fresh(), $this->lead);
        $this->assertSame('Not undone: the entry was merged into another. Open it under Entries.', $outcome->message);
        $this->assertSame(Publication::PUBLISHED, $this->kept->fresh()->status);
    }

    public function test_a_found_article_matching_a_merged_entry_points_to_the_kept_one(): void
    {
        $this->dup->forceFill(['source' => 'crossref', 'source_id' => 'invented-merged-1'])->save();
        $candidate = PublicationCandidate::factory()->create(['source' => 'crossref', 'source_id' => 'invented-merged-1', 'doi' => null, 'esports' => true]);

        $this->assertNull($this->merge());
        $outcome = app(CandidateQueue::class)->publish($candidate, ['topic' => 'mental-health'], $this->lead);

        $this->assertSame('Not published: the database has this article already.', $outcome->message);
        $this->assertSame($this->kept->id, $candidate->fresh()->publication_id);
        $this->assertSame(PublicationCandidate::DUPLICATE, $candidate->fresh()->status);
    }

    public function test_teaching_readings_move_keeping_order_and_positions(): void
    {
        $x = Publication::factory()->create();
        $y = Publication::factory()->create();
        $only = $this->unit([$x->id, $this->dup->id, $y->id]);
        $both = $this->unit([$this->kept->id, $x->id, $this->dup->id]);

        $this->assertNull($this->merge());

        $this->assertSame([$x->id, $this->kept->id, $y->id], $only->publications()->pluck('publications.id')->all());
        $this->assertSame([1, 2, 3], $only->publications()->pluck('position')->all());
        $this->assertSame([$this->kept->id, $x->id], $both->publications()->pluck('publications.id')->all());
        $this->assertSame([1, 2], $both->publications()->pluck('position')->all());
        $this->assertSame(0, DB::table('teaching_unit_publication')->where('publication_id', $this->dup->id)->count());
    }

    public function test_teaching_drafts_are_rewritten_without_duplicates_and_keep_their_stamp(): void
    {
        $x = Publication::factory()->create();
        $unit = $this->unit([], false);
        $stamp = now()->subDays(2)->startOfSecond();
        $unit->forceFill(['draft' => ['title' => 'Kept title', 'publication_ids' => [$this->dup->id, $x->id, $this->kept->id]], 'draft_saved_at' => $stamp, 'draft_saved_by' => $this->lead->id])->save();
        $other = $this->unit([], false);
        $other->forceFill(['draft' => ['title' => 'Other', 'publication_ids' => [$x->id]]])->save();

        $this->assertNull($this->merge());

        $draft = $unit->fresh()->draft;
        $this->assertSame([$this->kept->id, $x->id], $draft['publication_ids']);
        $this->assertSame('Kept title', $draft['title']);
        $this->assertTrue($stamp->equalTo($unit->fresh()->draft_saved_at));
        $this->assertSame($this->lead->id, $unit->fresh()->draft_saved_by);
        $this->assertSame([$x->id], $other->fresh()->draft['publication_ids']);
    }

    public function test_a_withheld_unit_does_not_stop_the_merge(): void
    {
        $unit = $this->unit([$this->dup->id], false);
        // Written past the model on purpose: a withheld title cannot be saved through it.
        DB::table('teaching_units')->where('id', $unit->id)->update(['title' => 'Equality Work in Esports', 'draft' => json_encode(['title' => 'Equality Work in Esports', 'publication_ids' => [$this->dup->id]])]);

        $this->assertNull($this->merge());

        $this->assertSame([$this->kept->id], DB::table('teaching_unit_publication')->where('teaching_unit_id', $unit->id)->pluck('publication_id')->map(fn ($i) => (int) $i)->all());
        $this->assertSame(Publication::MERGED, $this->dup->fresh()->status);
        $this->assertSame([$this->dup->id], json_decode(DB::table('teaching_units')->where('id', $unit->id)->value('draft'), true)['publication_ids']);
    }

    public function test_the_kept_entry_gains_only_missing_fields(): void
    {
        $this->dup->forceFill(['topic' => 'Law and governance', 'summary' => 'Other summary.', 'doi' => '10.9999/dup', 'language' => 'de', 'venue' => 'Other journal', 'url' => 'https://example.test/dup'])->save();
        $this->kept->forceFill(['checked_at' => null])->save();

        $this->assertNull($this->merge());

        $kept = $this->kept->fresh();
        $this->assertSame('Psychology', $kept->topic);
        $this->assertSame('Kept summary.', $kept->summary);
        $this->assertSame('10.9999/dup', $kept->doi);
        $this->assertSame('en', $kept->language);
        $this->assertNotSame('Other journal', $kept->venue);
        $this->assertNull($kept->url);
        $this->assertNotNull($kept->checked_at);
    }

    public function test_the_link_is_filled_only_when_the_kept_entry_has_no_doi(): void
    {
        $this->dup->forceFill(['url' => 'https://example.test/dup'])->save();
        $this->assertNull($this->merge());
        $this->assertSame('https://example.test/dup', $this->kept->fresh()->url);
    }

    public function test_the_doi_moves_to_the_kept_entry_without_a_clash(): void
    {
        $this->dup->forceFill(['doi' => '10.9999/same'])->save();

        $this->assertNull($this->merge());

        $this->assertSame('10.9999/same', $this->kept->fresh()->doi);
        $this->assertNull($this->dup->fresh()->doi);
    }

    public function test_differing_dois_both_stay(): void
    {
        $this->dup->forceFill(['doi' => '10.9999/one'])->save();
        $this->kept->forceFill(['doi' => '10.9999/two'])->save();

        $this->assertNull($this->merge());

        $this->assertSame('10.9999/two', $this->kept->fresh()->doi);
        $this->assertSame('10.9999/one', $this->dup->fresh()->doi);
    }

    public function test_older_merges_now_point_to_the_kept_entry(): void
    {
        $old = Publication::factory()->create();
        $old->forceFill(['status' => Publication::MERGED, 'merged_into_id' => $this->dup->id])->save();

        $this->assertNull($this->merge());

        $this->assertSame($this->kept->id, $old->fresh()->merged_into_id);
        $this->get('/database/'.$old->slug)->assertStatus(301)->assertRedirect(route('database.show', $this->kept->slug));
    }

    public function test_the_old_address_redirects_301_to_the_kept_entry(): void
    {
        $this->assertNull($this->merge());

        $this->get('/database/'.$this->dup->slug)->assertStatus(301)->assertRedirect(route('database.show', $this->kept->slug));
        $this->assertSame(Publication::MERGED, $this->dup->fresh()->status);
        $this->assertSame($this->kept->id, $this->dup->fresh()->merged_into_id);
    }

    public function test_merging_an_entry_with_itself_is_refused(): void
    {
        $this->assertSame('Not merged: an entry cannot be merged with itself.', $this->merge($this->kept, $this->kept));
        $this->assertSame(Publication::PUBLISHED, $this->kept->fresh()->status);
    }

    public function test_merging_into_a_merged_or_hidden_entry_is_refused(): void
    {
        $this->kept->forceFill(['status' => Publication::HIDDEN])->save();
        $this->assertSame('Not merged: the entry to keep is hidden. Show it again under Entries first.', $this->merge());
        $this->kept->forceFill(['status' => Publication::MERGED])->save();
        $this->assertSame('Not merged: the entry to keep was merged into another entry.', $this->merge());
        $this->assertSame(Publication::PUBLISHED, $this->dup->fresh()->status);
    }

    public function test_merging_a_hidden_or_already_merged_entry_is_refused(): void
    {
        $this->dup->forceFill(['status' => Publication::HIDDEN])->save();
        $this->assertSame('Not merged: the other entry is hidden. Show it again under Entries first.', $this->merge());
        $this->dup->forceFill(['status' => Publication::MERGED])->save();
        $this->assertSame('Nothing changed: this entry was merged already.', $this->merge());
        $this->assertDatabaseCount('database_log', 0);
    }

    public function test_a_second_press_changes_nothing(): void
    {
        $user = User::factory()->create();
        $this->save($user, $this->dup);

        $this->assertNull($this->merge());
        $this->assertSame('Nothing changed: this entry was merged already.', $this->merge());

        $this->assertSame(1, DB::table('saved_publications')->count());
        $this->assertSame(1, DatabaseLog::where('action', DatabaseLog::MERGED)->count());
    }

    public function test_nothing_is_deleted_except_double_saves_and_list_rows(): void
    {
        [$a, $b] = User::factory()->count(2)->create()->all();
        $this->save($a, $this->dup);
        $this->save($b, $this->dup);
        $this->save($b, $this->kept);
        $list = $this->list('l');
        $list->publications()->attach([$this->dup->id, $this->kept->id], ['added_at' => now()]);
        $this->unit([$this->dup->id], true);
        DB::table('publication_reports')->insert(['publication_id' => $this->dup->id, 'note' => 'Invented.', 'status' => 'open', 'created_at' => now()]);
        $counts = fn () => [
            'publications' => Publication::count(), 'users' => User::count(), 'lists' => ReadingList::count(), 'units' => TeachingUnit::count(),
            'reports' => DB::table('publication_reports')->count(), 'saved' => DB::table('saved_publications')->count(), 'rows' => DB::table('reading_list_publication')->count(),
            'unit_rows' => DB::table('teaching_unit_publication')->count(),
        ];
        $before = $counts();

        $this->assertNull($this->merge());

        $expected = $before;
        $expected['saved']--;
        $expected['rows']--;
        $this->assertSame($expected, $counts());
    }

    public function test_one_log_line_with_ids_only_reads_in_plain_words(): void
    {
        $this->assertNull($this->merge());

        $line = DatabaseLog::where('action', DatabaseLog::MERGED)->sole();
        $this->assertSame($this->dup->id, $line->publication_id);
        $this->assertSame($this->lead->id, $line->actor_id);
        $this->assertSame('into entry '.$this->kept->id, $line->detail);

        // A merged entry can only be looked at, so its button does not say "Edit".
        $this->actingAs($this->lead)->get('/admin/database/entries?status=merged')->assertOk()
            ->assertSee('>Open<span class="x-vh"> '.e($this->dup->title), false)->assertDontSee('>Edit<span', false);

        $admin = User::factory()->withRoles(Role::Admin)->create();
        $this->actingAs($admin)->get('/admin/system/logs/database')->assertOk()
            ->assertSee('Merged')->assertSee('into another entry')->assertSee('into entry '.$this->kept->id);
    }

    public function test_a_database_clash_changes_nothing_and_logs_only_the_class(): void
    {
        $user = User::factory()->create();
        $this->save($user, $this->dup);
        Log::spy();
        Publication::saving(function (Publication $p) {
            if ($p->id === $this->kept->id) {
                throw new UniqueConstraintViolationException('sqlite', 'insert into publications (title) values (?)', ['Secret title'], new \Exception('Secret title'));
            }
        });

        $this->assertSame('Not merged: the database refused the change. Nothing was changed.', $this->merge());

        $this->assertSame(Publication::PUBLISHED, $this->dup->fresh()->status);
        $this->assertSame($this->dup->id, DB::table('saved_publications')->value('publication_id'));
        $this->assertDatabaseCount('database_log', 0);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($m) => str_contains($m, UniqueConstraintViolationException::class) && ! str_contains($m, 'Secret'));
    }

    public function test_keywords_and_the_abstract_fill_empty_fields_with_their_source(): void
    {
        $this->dup->forceFill(['keywords' => 'stress; sleep', 'abstract' => 'An invented abstract.', 'abstract_source' => 'crossref', 'abstract_loaded_at' => '2026-12-01 10:00:00'])->save();
        $this->assertSame(['Keywords', 'Abstract'], app(PublicationMerger::class)->preview($this->dup, $this->kept)['filled']);
        $this->actingAs($this->lead)->get(route('admin.database.duplicates.compare', [$this->dup->id, $this->kept->id]))->assertOk()
            ->assertSee('stress; sleep')->assertSee('An invented abstract.');

        $this->assertNull($this->merge());

        $kept = $this->kept->fresh();
        $this->assertSame(['stress; sleep', 'An invented abstract.', 'crossref', '2026-12-01 10:00:00'],
            [$kept->keywords, $kept->abstract, $kept->abstract_source, $kept->abstract_loaded_at->format('Y-m-d H:i:s')]);
    }

    public function test_filled_fields_and_an_abstract_the_team_emptied_stay(): void
    {
        $this->dup->forceFill(['keywords' => 'other', 'abstract' => 'An invented abstract.', 'abstract_source' => 'crossref'])->save();
        $this->kept->forceFill(['keywords' => 'mine', 'abstract' => null, 'abstract_source' => 'editor'])->save();

        $this->assertNull($this->merge());

        $kept = $this->kept->fresh();
        $this->assertSame(['mine', null, 'editor'], [$kept->keywords, $kept->abstract, $kept->abstract_source]);
    }

    public function test_empty_kinds_are_filled_whole_and_filled_ones_never_mix(): void
    {
        $this->dup->setTopics(['mental-health', 'education']);
        $this->dup->setThemes(['burnout', 'dota-2']);
        $this->dup->setCountries(['DE', 'KR']);
        $this->dup->forceFill(['method' => 'survey'])->save();
        $this->kept->setTopics(['integrity']);

        $this->assertNull($this->merge());

        $kept = $this->kept->fresh();
        $this->assertSame([['integrity'], ['burnout', 'dota-2'], ['DE', 'KR'], 'survey'], [$kept->topicKeys(), collect($kept->themeKeys())->sort()->values()->all(), collect($kept->countryCodes())->sort()->values()->all(), $kept->method]);
        // The merged entry keeps its own rows.
        $this->assertCount(2, $this->dup->fresh()->topicKeys());
    }

    /** R9-08: a merge never loses the people of the works, never mixes them and never brings back somebody who objected. */
    public function test_the_people_come_along_only_when_the_kept_entry_has_none(): void
    {
        [$a, $b, $c] = Researcher::factory()->count(3)->create()->all();
        $gone = Researcher::factory()->create();
        $this->dup->setPeople([$b->id, $gone->id, $a->id]);
        $gone->forceFill(['state' => Researcher::OBJECTED, 'objected_at' => now()])->save();
        $this->assertContains('People in the atlas', app(PublicationMerger::class)->preview($this->dup, $this->kept)['filled']);

        $this->assertNull($this->merge());
        $this->assertSame([$b->id, $a->id], $this->kept->fresh()->researchers->pluck('id')->all());

        $third = Publication::factory()->create();
        $third->setPeople([$c->id]);
        $this->assertNotContains('People in the atlas', app(PublicationMerger::class)->preview($third, $this->kept)['filled']);
        $this->assertNull($this->merge($third));
        $this->assertSame([$b->id, $a->id], $this->kept->fresh()->researchers->pluck('id')->all());
    }

    /** R9-09: a list of people that the team has set by hand stays, also when it is empty. */
    public function test_people_set_by_hand_stay_and_come_with_their_mark(): void
    {
        $person = Researcher::factory()->create();
        $this->dup->setPeople([$person->id]);
        $this->kept->forceFill(['people_by_hand' => true])->save();
        $this->assertNotContains('People in the atlas', app(PublicationMerger::class)->preview($this->dup, $this->kept)['filled']);
        $this->assertNull($this->merge());
        $this->assertSame(0, $this->kept->fresh()->researchers()->count());

        $empty = Publication::factory()->create();
        $empty->forceFill(['people_by_hand' => true])->save();
        $other = Publication::factory()->create();
        $this->assertNull(app(PublicationMerger::class)->merge($empty->id, $other->id, $this->lead));
        $this->assertTrue($other->fresh()->people_by_hand);

        $filled = Publication::factory()->create();
        $filled->forceFill(['people_by_hand' => true])->save();
        $filled->setPeople([$person->id]);
        $third = Publication::factory()->create();
        $this->assertNull(app(PublicationMerger::class)->merge($filled->id, $third->id, $this->lead));
        $this->assertSame([true, 1], [$third->fresh()->people_by_hand, $third->fresh()->researchers()->count()]);

        // A kept entry with people of its own keeps them, and gets no mark.
        $own = Publication::factory()->create();
        $own->setPeople([$person->id]);
        $marked = Publication::factory()->create();
        $marked->forceFill(['people_by_hand' => true])->save();
        $this->assertNull(app(PublicationMerger::class)->merge($marked->id, $own->id, $this->lead));
        $this->assertSame([false, 1], [$own->fresh()->people_by_hand, $own->fresh()->researchers()->count()]);
    }

    public function test_the_literature_id_moves_without_a_clash_and_two_ids_both_stay(): void
    {
        $this->dup->forceFill(['literature_id' => 'w1'])->save();
        $third = Publication::factory()->create();
        $third->forceFill(['literature_id' => 'w2'])->save();

        $this->assertNull($this->merge());
        $this->assertSame([null, 'w1'], [$this->dup->fresh()->literature_id, $this->kept->fresh()->literature_id]);

        $this->assertNull($this->merge($third));
        $this->assertSame(['w2', 'w1'], [$third->fresh()->literature_id, $this->kept->fresh()->literature_id]);
    }

    public function test_citations_move_with_their_day_and_zero_counts_as_a_number(): void
    {
        $this->dup->forceFill(['citations' => 7, 'citations_on' => '2026-12-01'])->save();
        $third = Publication::factory()->create();
        $third->forceFill(['citations' => 99, 'citations_on' => '2026-12-05'])->save();

        $this->merge();
        $this->assertSame([7, '2026-12-01'], [$this->kept->fresh()->citations, $this->kept->fresh()->citations_on->toDateString()]);
        $this->kept->forceFill(['citations' => 0])->save();
        $this->merge($third);
        $this->assertSame(0, $this->kept->fresh()->citations);
    }

    public function test_a_review_is_carried_over_and_two_open_entries_stay_open(): void
    {
        $this->kept->forceFill(['review' => Publication::OPEN])->save();
        $third = Publication::factory()->create();
        $third->forceFill(['review' => Publication::OPEN])->save();

        $this->merge($third);
        $this->assertSame(Publication::OPEN, $this->kept->fresh()->review);

        $this->dup->forceFill(['review' => Publication::REVIEWED, 'reviewed_by' => $this->lead->id, 'reviewed_at' => '2026-05-01 10:00:00'])->save();
        $this->merge();
        $kept = $this->kept->fresh();
        $this->assertSame([Publication::REVIEWED, $this->lead->id, '2026-05-01'], [$kept->review, $kept->reviewed_by, $kept->reviewed_at->toDateString()]);
    }

    public function test_an_old_saved_search_still_finds_the_kept_entry(): void
    {
        $this->kept->forceFill(['topic' => null])->save();
        $this->dup->forceFill(['topic' => 'Law and governance'])->save();

        $this->assertNotContains('Topics', app(PublicationMerger::class)->preview($this->dup, $this->kept)['filled']);
        $this->merge();

        $this->assertSame([$this->kept->id], Publication::published()->aboutTopic('Law and governance')->pluck('id')->all());
    }

    public function test_a_failed_merge_changes_no_work_row(): void
    {
        $this->dup->setTopics(['mental-health']);
        $this->dup->forceFill(['literature_id' => 'w1', 'citations' => 7])->save();
        // The last step of the merge fails, after everything was written.
        DatabaseLog::creating(fn () => throw new \RuntimeException('Stopped for the test.'));

        try {
            $this->merge();
            $this->fail('The merge must stop.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Stopped for the test.', $e->getMessage());
        }
        $this->assertSame([[], null, null], [$this->kept->fresh()->topicKeys(), $this->kept->fresh()->literature_id, $this->kept->fresh()->citations]);
        $this->assertSame([['mental-health'], 'w1', Publication::PUBLISHED], [$this->dup->fresh()->topicKeys(), $this->dup->fresh()->literature_id, $this->dup->fresh()->status]);
    }
}
