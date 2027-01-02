<?php

namespace Tests\Feature\Database;

use App\Admin\LogLines;
use App\Atlas\Topics;
use App\Database\ArticleSearch;
use App\Database\CandidateQueue;
use App\Database\Sources\FoundWork;
use App\Database\Sources\Source;
use App\Enums\Role;
use App\Models\DatabaseLog;
use App\Models\Publication;
use App\Models\PublicationCandidate;
use App\Models\User;
use App\Support\SeenStamp;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** R2-17: the queue of found articles. Invented articles only. */
class QueueTest extends TestCase
{
    use RefreshDatabase;

    private User $lead;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lead = User::factory()->withRoles(Role::DatabaseLead)->create();
    }

    private function candidate(array $attributes = []): PublicationCandidate
    {
        return PublicationCandidate::factory()->create($attributes);
    }

    private function publish(PublicationCandidate $c, array $input = ['topic' => 'mental-health'], ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->lead)->post('/admin/database/queue/'.$c->id.'/publish', $input);
    }

    // ----- The page

    public function test_lead_sees_new_candidates_with_venue_year_title_authors_source_and_abstract(): void
    {
        $this->candidate([
            'title' => 'Sleep of invented players (example)', 'authors' => 'Quill, A., & Marsh, B.', 'year' => 2026,
            'venue' => 'Journal of Invented Sleep (example), 4(2)', 'abstract' => 'A plain invented abstract.', 'doi' => '10.9998/see.1',
        ]);

        $this->actingAs($this->lead)->get('/admin/database/queue')->assertOk()
            ->assertSee('Found automatically, waiting for a check')
            ->assertSee('From Crossref, OpenAlex and PubMed. Published entries appear in the database.')
            ->assertDontSee('New articles')
            ->assertSee('Journal of Invented Sleep (example) · 2026')
            ->assertSee('Sleep of invented players (example)')->assertSee('Quill, A., &amp; Marsh, B.', false)
            ->assertSee('From Crossref')->assertSee('Open at the publisher')->assertSee('https://doi.org/10.9998/see.1')
            ->assertSee('<details', false)->assertSee('A plain invented abstract.')
            ->assertSee('1 article waits for a check')
            ->assertSee('Publish')->assertSee('Not esports')->assertSee('Check and edit before publishing');
    }

    public function test_without_abstract_there_is_no_details_block(): void
    {
        $this->candidate(['abstract' => null]);
        $this->actingAs($this->lead)->get('/admin/database/queue')->assertOk()->assertDontSee('<summary>Abstract', false);
    }

    public function test_empty_queue_says_so(): void
    {
        $this->actingAs($this->lead)->get('/admin/database/queue')->assertOk()->assertSee('No articles wait for a check.');
    }

    public function test_order_is_esports_then_unclassified_then_probably_not_each_oldest_first(): void
    {
        $this->candidate(['title' => 'T-notesports-old', 'esports' => false, 'found_at' => now()->subDays(9)]);
        $this->candidate(['title' => 'T-unclassified-new', 'esports' => null, 'found_at' => now()->subDays(1)]);
        $this->candidate(['title' => 'T-esports-new', 'esports' => true, 'found_at' => now()->subDays(2)]);
        $this->candidate(['title' => 'T-unclassified-old', 'esports' => null, 'found_at' => now()->subDays(5)]);
        $this->candidate(['title' => 'T-esports-old', 'esports' => true, 'found_at' => now()->subDays(8)]);

        $this->actingAs($this->lead)->get('/admin/database/queue')->assertSeeInOrder([
            'T-esports-old', 'T-esports-new', 'T-unclassified-old', 'T-unclassified-new', 'T-notesports-old',
        ]);
    }

    public function test_queue_pages_by_30(): void
    {
        PublicationCandidate::factory()->count(32)->create();

        $this->actingAs($this->lead)->get('/admin/database/queue')->assertOk()->assertSee('32 articles wait for a check')
            ->assertSee('Next')->assertViewHas('waiting', fn ($p) => $p->count() === 30);
        $this->actingAs($this->lead)->get('/admin/database/queue?page=2')->assertViewHas('waiting', fn ($p) => $p->count() === 2);
    }

    public function test_suggestion_lines_show_only_when_classified(): void
    {
        $this->candidate(['title' => 'A-with-topic', 'esports' => true, 'suggested_topic' => 'Psychology']);
        $this->candidate(['title' => 'B-no-topic', 'esports' => true, 'suggested_topic' => null]);
        $this->candidate(['title' => 'C-not', 'esports' => false, 'classifier_note' => 'It is about chess.']);
        $this->candidate(['title' => 'D-plain', 'esports' => null]);

        $page = $this->actingAs($this->lead)->get('/admin/database/queue')->assertOk();
        $page->assertSee('Suggested: esports. Psychology (earlier topic)')->assertSee('Suggested: probably not esports')->assertSee('It is about chess.');
        $this->assertSame(3, substr_count($page->getContent(), 'Suggested: '));
    }

    public function test_the_short_form_offers_the_20_topics_and_preselects_nothing(): void
    {
        $c = $this->candidate(['esports' => true, 'suggested_topic' => 'Law and governance']);

        $page = $this->actingAs($this->lead)->get('/admin/database/queue')
            ->assertSee('id="q-topic-'.$c->id.'"', false)
            ->assertSee('Choose a topic')->assertSee('Suggested: esports. Law and governance (earlier topic)')
            ->assertSee('<option value="law-and-regulation" >'.e(Topics::label('law-and-regulation')).'</option>', false)
            ->assertDontSee('value="Law and governance"', false)->assertDontSee(' selected>', false)
            ->getContent();
        preg_match('/<select[^>]*name="topic".*?<\/select>/s', (string) $page, $select);
        preg_match_all('/<option value="([^"]+)"/', $select[0] ?? '', $options);
        $this->assertSame(Topics::keys(), $options[1]);
    }

    public function test_the_search_status_card_is_on_the_queue_page_not_on_entries(): void
    {
        $this->actingAs($this->lead)->get('/admin/database/queue')->assertSee('Search for new articles');
        $this->actingAs($this->lead)->get('/admin/database/entries')->assertOk()->assertDontSee('Search for new articles');
    }

    public function test_admin_database_redirects_to_the_queue_and_queue_is_the_first_chip(): void
    {
        $this->actingAs($this->lead)->get('/admin/database')->assertRedirect('/admin/database/queue');
        $html = $this->actingAs($this->lead)->get('/admin/database/entries')->getContent();
        $this->assertLessThan(strpos($html, '>Entries</a>'), strpos($html, '>Queue</a>'));
        $this->actingAs($this->lead)->get('/admin/database/queue')->assertSee('href="'.route('admin.database.queue').'" aria-current="page"', false);
    }

    public function test_outside_text_is_escaped(): void
    {
        $c = $this->candidate([
            'title' => '<script>alert(1)</script>T', 'authors' => '<b>Au</b>', 'venue' => '<i>Ven</i>, 1', 'abstract' => '<script>x</script> **bold**',
            'esports' => false, 'classifier_note' => '<script>y</script>',
        ]);

        foreach (['/admin/database/queue', '/admin/database/queue/'.$c->id] as $url) {
            $html = $this->actingAs($this->lead)->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('<script>alert', $html);
            $this->assertStringNotContainsString('<script>x', $html);
            $this->assertStringNotContainsString('<script>y', $html);
            $this->assertStringNotContainsString('<b>Au', $html);
            $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;T', $html);
            $this->assertStringContainsString('**bold**', $html);
        }
    }

    // ----- Publish

    public function test_publish_creates_exactly_one_published_entry_with_the_chosen_topic(): void
    {
        $c = $this->candidate(['source' => 'openalex', 'source_id' => 'W123', 'authors' => 'Thiel, A., & Roe, B.', 'year' => 2026, 'doi' => '10.9998/pub.1', 'abstract' => 'Not published.']);

        $this->publish($c, ['topic' => 'health-and-exercise'])->assertRedirect('/admin/database/queue')->assertSessionHas('status', 'Published in the database.');

        $entry = Publication::sole();
        $this->assertSame(['health-and-exercise'], $entry->topicKeys());
        $this->assertNull($entry->topic);
        $this->assertSame(Publication::PUBLISHED, $entry->status);
        $this->assertSame('openalex', $entry->source);
        $this->assertSame('W123', $entry->source_id);
        $this->assertSame('thiel-2026', $entry->slug);
        $this->assertSame('10.9998/pub.1', $entry->doi);
        $this->assertNull($entry->summary);
        $this->assertNotNull($entry->added_at);
        $this->assertNotNull($entry->checked_at);
        $this->get('/database/thiel-2026')->assertOk();
        $this->get('/database')->assertOk()->assertSee($c->title);
    }

    public function test_publish_sets_decided_by_and_decided_at_and_writes_one_log_line(): void
    {
        $c = $this->candidate();
        $this->publish($c);

        $c->refresh();
        $this->assertSame(PublicationCandidate::PUBLISHED, $c->status);
        $this->assertSame($this->lead->id, $c->decided_by);
        $this->assertNotNull($c->decided_at);
        $this->assertSame(Publication::sole()->id, $c->publication_id);
        $log = DatabaseLog::sole();
        $this->assertSame(DatabaseLog::PUBLISHED, $log->action);
        $this->assertSame($this->lead->id, $log->actor_id);
        $this->assertSame($c->publication_id, $log->publication_id);
        $this->assertSame($c->id, $log->candidate_id);
    }

    public function test_not_esports_creates_no_entry_and_sets_rejected(): void
    {
        $c = $this->candidate();

        $this->actingAs($this->lead)->post('/admin/database/queue/'.$c->id.'/reject')->assertRedirect('/admin/database/queue')->assertSessionHas('status', 'Discarded.');

        $c->refresh();
        $this->assertSame(PublicationCandidate::REJECTED, $c->status);
        $this->assertSame($this->lead->id, $c->decided_by);
        $this->assertSame(0, Publication::count());
        $this->assertSame(DatabaseLog::REJECTED, DatabaseLog::sole()->action);
    }

    public function test_publish_twice_creates_one_entry(): void
    {
        $c = $this->candidate();
        $this->publish($c);
        $this->publish($c)->assertSessionHas('status', 'Nothing changed: this article was already decided.');

        $this->assertSame(1, Publication::count());
        $this->assertSame(1, DatabaseLog::count());
    }

    public function test_reject_after_publish_changes_nothing(): void
    {
        $c = $this->candidate();
        $this->publish($c);
        $this->actingAs($this->lead)->post('/admin/database/queue/'.$c->id.'/reject')->assertSessionHas('status', 'Nothing changed: this article was already decided.');

        $this->assertSame(PublicationCandidate::PUBLISHED, $c->fresh()->status);
        $this->assertSame(Publication::PUBLISHED, Publication::sole()->status);
    }

    public function test_doi_that_exists_meanwhile_marks_duplicate_and_creates_nothing(): void
    {
        $c = $this->candidate(['doi' => '10.9998/dup.1']);
        $existing = Publication::factory()->create(['doi' => '10.9998/dup.1']);

        $this->publish($c)->assertSessionHas('status', 'Not published: the database has this article already.');

        $this->assertSame(1, Publication::count());
        $c->refresh();
        $this->assertSame(PublicationCandidate::DUPLICATE, $c->status);
        $this->assertSame($existing->id, $c->publication_id);
        $this->assertSame($this->lead->id, $c->decided_by);
        $this->assertSame(DatabaseLog::DUPLICATE, DatabaseLog::sole()->action);
    }

    public function test_hidden_merged_and_same_source_entries_also_count_as_duplicates(): void
    {
        $hidden = $this->candidate(['doi' => '10.9998/dup.2']);
        Publication::factory()->hidden()->create(['doi' => '10.9998/dup.2']);
        $merged = $this->candidate(['doi' => '10.9998/dup.3']);
        Publication::factory()->create(['doi' => '10.9998/dup.3', 'status' => Publication::MERGED]);
        $sameSource = $this->candidate(['doi' => null, 'source' => 'pubmed', 'source_id' => '777']);
        Publication::factory()->create(['source' => 'pubmed', 'source_id' => '777', 'doi' => null]);

        foreach ([$hidden, $merged, $sameSource] as $c) {
            $this->publish($c);
            $this->assertSame(PublicationCandidate::DUPLICATE, $c->fresh()->status);
        }
        $this->assertSame(3, Publication::count());
    }

    public function test_typed_doi_of_another_entry_is_a_field_error(): void
    {
        $c = $this->candidate(['doi' => '10.9998/own.1']);
        Publication::factory()->create(['doi' => '10.9998/taken.1']);

        $this->publish($c, ['topic' => 'mental-health', 'doi' => 'https://doi.org/10.9998/TAKEN.1'])
            ->assertRedirect('/admin/database/queue/'.$c->id)->assertSessionHasErrors(['doi' => 'Another entry has this DOI already.']);

        $this->assertSame(PublicationCandidate::NEW, $c->fresh()->status);
        $this->assertSame(1, Publication::count());
    }

    public function test_publish_without_topic_goes_to_the_check_page_with_the_topic_marked(): void
    {
        $c = $this->candidate();

        $this->publish($c, ['topic' => ''])->assertRedirect('/admin/database/queue/'.$c->id)->assertSessionHasErrors(['topics' => 'Choose a topic.']);

        $this->assertSame(0, Publication::count());
        $this->assertSame(PublicationCandidate::NEW, $c->fresh()->status);
        // In the same request chain, because the check above uses up the message.
        $this->followingRedirects();
        $this->publish($c, ['topic' => ''])->assertOk()->assertSee('id="f-topics-err">Choose a topic.', false);
    }

    public function test_an_earlier_topic_name_from_an_old_page_is_refused(): void
    {
        $c = $this->candidate();
        foreach (['Psychology', 'nothing', ['mental-health']] as $topic) {
            $this->publish($c, ['topic' => $topic])->assertSessionHasErrors(['topics' => 'Choose a topic.']);
        }
        $this->assertSame(0, Publication::count());
    }

    public function test_candidate_with_missing_venue_or_bad_year_goes_to_the_check_page(): void
    {
        $noVenue = $this->candidate(['venue' => '']);
        $badYear = $this->candidate(['year' => 1900]);

        $this->publish($noVenue)->assertRedirect('/admin/database/queue/'.$noVenue->id)->assertSessionHasErrors('venue');
        $this->publish($badYear)->assertRedirect('/admin/database/queue/'.$badYear->id)->assertSessionHasErrors('year');
        $this->assertSame(0, Publication::count());
    }

    public function test_check_page_publish_uses_the_corrected_fields(): void
    {
        $c = $this->candidate(['language' => 'en', 'open_access' => true, 'title' => 'Original title (example)', 'suggested_topic' => 'Psychology', 'esports' => true]);

        $this->actingAs($this->lead)->get('/admin/database/queue/'.$c->id)->assertOk()
            ->assertSee('Check before publishing')->assertSee('Back to the queue')->assertSee('Original title (example)')
            ->assertDontSee('name="summary"', false)
            ->assertSee('Suggested: esports. Psychology (earlier topic)');
        $page = (string) $this->get('/admin/database/queue/'.$c->id)->getContent();
        $this->assertSame(0, preg_match('/id="f-(topic|theme)-[a-z0-9-]+"[^>]* checked/', $page));

        $this->publish($c, [
            'type' => 'report', 'title' => 'Corrected title (example)', 'authors' => 'Fix, A.', 'year' => '2025', 'venue' => 'Corrected venue',
            'doi' => $c->doi, 'url' => '', 'language' => 'de', 'open_access' => '0',
            'topics' => ['', 'toxicity', 'audiences-and-streaming'], 'themes' => ['', 'dota-2'], 'method' => 'survey', 'countries' => 'de, KR',
        ])->assertRedirect('/admin/database/queue');

        $entry = Publication::sole();
        $this->assertSame('Corrected title (example)', $entry->title);
        $this->assertSame('report', $entry->type);
        $this->assertSame('de', $entry->language);
        $this->assertSame(2025, $entry->year);
        $this->assertFalse($entry->open_access);
        $this->assertEqualsCanonicalizing(['toxicity', 'audiences-and-streaming'], $entry->topicKeys());
        $this->assertSame([['dota-2'], 'survey'], [$entry->themeKeys(), $entry->method]);
        $this->assertEqualsCanonicalizing(['DE', 'KR'], $entry->countryCodes());

        $c2 = $this->candidate(['open_access' => false]);
        $this->publish($c2, ['open_access' => '1', 'topic' => 'mental-health']);
        $this->assertTrue(Publication::where('source_id', $c2->source_id)->sole()->open_access);
    }

    public function test_check_page_of_a_decided_article_redirects_to_the_queue(): void
    {
        $c = $this->candidate(['status' => PublicationCandidate::REJECTED, 'decided_at' => now()]);

        $this->actingAs($this->lead)->get('/admin/database/queue/'.$c->id)->assertRedirect('/admin/database/queue')
            ->assertSessionHas('status', 'Nothing changed: this article was already decided.');
    }

    // ----- Undo

    public function test_undo_publish_hides_the_entry_and_returns_the_candidate_to_new(): void
    {
        $c = $this->candidate();
        $this->publish($c);
        $entry = Publication::sole();

        $this->actingAs($this->lead)->post('/admin/database/queue/'.$c->id.'/undo')
            ->assertSessionHas('status', 'Undone. The entry is hidden and the article waits for a check again.');

        $this->assertSame(Publication::HIDDEN, $entry->fresh()->status);
        $c->refresh();
        $this->assertSame(PublicationCandidate::NEW, $c->status);
        $this->assertNull($c->decided_by);
        $this->assertNull($c->decided_at);
        $this->assertSame($entry->id, $c->publication_id);
        $this->get('/database/'.$entry->slug)->assertNotFound();
        $log = DatabaseLog::where('action', DatabaseLog::UNDONE)->sole();
        $this->assertSame($entry->id, $log->publication_id);
        $this->assertSame('published', $log->detail);
    }

    public function test_publishing_again_after_undo_shows_the_same_entry(): void
    {
        $c = $this->candidate();
        $this->publish($c, ['topic' => 'mental-health']);
        $first = Publication::sole();
        $this->actingAs($this->lead)->post('/admin/database/queue/'.$c->id.'/undo');
        $this->travel(14)->days();
        $this->publish($c, ['topic' => 'mental-health'])->assertSessionHas('status', 'Published in the database.');

        $this->assertSame(1, Publication::count());
        $again = Publication::sole();
        $this->assertSame($first->id, $again->id);
        $this->assertSame($first->slug, $again->slug);
        $this->assertSame(Publication::PUBLISHED, $again->status);
        // New again for readers: a saved search that looked in between still finds it (R2-29).
        $this->assertSame(now()->toDateString(), $again->added_at->toDateString());
        $this->assertNotSame($first->added_at->toDateString(), $again->added_at->toDateString());
        $this->assertSame(['mental-health'], $again->topicKeys());
        $this->get('/database/'.$first->slug)->assertOk();
    }

    public function test_undo_reject_returns_the_candidate_to_new(): void
    {
        $c = $this->candidate();
        $this->actingAs($this->lead)->post('/admin/database/queue/'.$c->id.'/reject');
        $this->actingAs($this->lead)->post('/admin/database/queue/'.$c->id.'/undo')->assertSessionHas('status', 'Undone. The article waits for a check again.');

        $this->assertSame(PublicationCandidate::NEW, $c->fresh()->status);
        $this->assertSame(0, Publication::count());
    }

    public function test_undo_of_a_duplicate_returns_it_to_new_and_drops_the_link(): void
    {
        $existing = Publication::factory()->create(['doi' => '10.9998/dup.9']);
        $c = $this->candidate(['doi' => '10.9998/dup.9']);
        $this->publish($c);
        $this->actingAs($this->lead)->post('/admin/database/queue/'.$c->id.'/undo');

        $this->assertSame(PublicationCandidate::NEW, $c->fresh()->status);
        $this->assertNull($c->fresh()->publication_id);
        $this->assertSame(Publication::PUBLISHED, $existing->fresh()->status);
    }

    public function test_undo_after_7_days_is_refused(): void
    {
        $c = $this->candidate();
        $this->publish($c);
        $c->forceFill(['decided_at' => now()->subDays(8)])->save();

        $this->actingAs($this->lead)->post('/admin/database/queue/'.$c->id.'/undo')->assertSessionHas('status', 'Not undone: a decision can be undone for 7 days. Use Entries to hide or show the entry.');

        $this->assertSame(PublicationCandidate::PUBLISHED, $c->fresh()->status);
        $this->assertSame(Publication::PUBLISHED, Publication::sole()->status);
    }

    public function test_undo_of_a_new_candidate_changes_nothing(): void
    {
        $c = $this->candidate();
        $this->actingAs($this->lead)->post('/admin/database/queue/'.$c->id.'/undo')->assertSessionHas('status', 'Nothing changed: this article waits for a check.');

        $this->assertSame(PublicationCandidate::NEW, $c->fresh()->status);
        $this->assertDatabaseCount('database_log', 0);
    }

    public function test_undo_of_a_merged_entry_is_refused(): void
    {
        $c = $this->candidate();
        $this->publish($c);
        $kept = Publication::sole();
        $other = Publication::factory()->create();
        $kept->forceFill(['status' => Publication::MERGED, 'merged_into_id' => $other->id])->save();

        $this->actingAs($this->lead)->post('/admin/database/queue/'.$c->id.'/undo')
            ->assertSessionHas('status', 'Not undone: the entry was merged into another. Open it under Entries.');
        $this->assertSame(PublicationCandidate::PUBLISHED, $c->fresh()->status);
        $this->assertSame(Publication::MERGED, $kept->fresh()->status);
    }

    public function test_decided_list_shows_only_the_last_7_days_with_undo(): void
    {
        $recent = $this->candidate(['title' => 'Recent-published (example)']);
        $this->publish($recent);
        $rejected = $this->candidate(['title' => 'Recent-rejected (example)']);
        $this->actingAs($this->lead)->post('/admin/database/queue/'.$rejected->id.'/reject');
        $old = $this->candidate(['title' => 'Old-rejected (example)', 'status' => PublicationCandidate::REJECTED, 'decided_at' => now()->subDays(8)]);

        $this->actingAs($this->lead)->get('/admin/database/queue')->assertOk()
            ->assertSee('Decided in the last 7 days')->assertSee('Recent-published (example)')->assertSee('Recent-rejected (example)')
            ->assertSee('Published')->assertSee('Not esports, discarded')->assertSee('Undo')->assertSee('Edit the entry')
            ->assertSee('/admin/database/queue/'.$recent->id.'/undo', false)
            ->assertDontSee('Old-rejected (example)');
    }

    // ----- Nothing without a press

    public function test_nothing_is_published_without_a_press(): void
    {
        config(['services.sources' => ['contact_email' => 'ern-test@example.test', 'openalex_key' => null, 'ncbi_key' => null]]);
        $c = $this->candidate();
        $this->actingAs($this->lead)->get('/admin/database/queue')->assertOk();
        $this->actingAs($this->lead)->get('/admin/database/queue/'.$c->id)->assertOk();
        $this->actingAs($this->lead)->get('/admin/database/queue/'.$c->id.'/publish')->assertStatus(405);
        $this->actingAs($this->lead)->get('/admin')->assertOk();

        $this->assertSame(0, Publication::count());
        $this->assertSame(PublicationCandidate::NEW, $c->fresh()->status);

        // The nightly search finds a new article and queues it, but publishes nothing.
        $source = new class extends Source
        {
            public function name(): string
            {
                return 'Crossref';
            }

            protected function paceMs(): int
            {
                return 0;
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function findSince(CarbonImmutable $from, array $terms): iterable
            {
                yield new FoundWork('crossref', 'night-1', '10.9998/night.1', 'article', 'Esports at night (example)', 'Invented, A.', 2026, 'Journal (example)', null, true, null, null);
            }
        };
        (new ArticleSearch)->run(['crossref' => $source], CarbonImmutable::now()->addMinutes(ArticleSearch::RUN_MINUTES));
        $this->assertSame(2, PublicationCandidate::where('status', PublicationCandidate::NEW)->count());
        $this->assertSame(0, Publication::count());
    }

    public function test_a_doi_taken_during_the_press_stops_it_with_a_message_and_publishes_nothing(): void
    {
        $c = $this->candidate(['doi' => '10.9998/race.1']);
        $done = false;
        // "Add by DOI" wins the race: the database itself refuses the second row with this DOI.
        Publication::creating(function () use (&$done) {
            if (! $done) {
                $done = true;
                foreach (['race-2026', 'race-2026-b'] as $slug) {
                    DB::table('publications')->insert([
                        'slug' => $slug, 'type' => 'article', 'title' => 'Raced', 'authors' => 'Race, A.', 'year' => 2026, 'venue' => 'V',
                        'doi' => '10.9998/race.1', 'language' => 'en', 'status' => 'published', 'source' => 'manual',
                    ]);
                }
            }
        });

        $this->publish($c)->assertRedirect('/admin/database/queue')->assertSessionHas('status', 'Not published: the database has this DOI already.');

        // The whole press was rolled back: no entry, the article still waits, no log line.
        $this->assertSame(0, Publication::count());
        $this->assertSame(PublicationCandidate::NEW, $c->fresh()->status);
        $this->assertDatabaseCount('database_log', 0);
    }

    public function test_corrections_made_under_entries_stay_when_publishing_again_from_the_queue(): void
    {
        $c = $this->candidate();
        $this->publish($c);
        $this->actingAs($this->lead)->post('/admin/database/queue/'.$c->id.'/undo');
        Publication::sole()->forceFill(['title' => 'Corrected under Entries (example)'])->save();

        $this->publish($c);

        $this->assertSame('Corrected under Entries (example)', Publication::sole()->title);
        $this->assertSame(Publication::PUBLISHED, Publication::sole()->status);
    }

    public function test_a_duplicate_of_a_merged_entry_points_to_the_kept_entry(): void
    {
        $kept = Publication::factory()->create();
        $merged = Publication::factory()->create(['status' => Publication::MERGED, 'merged_into_id' => $kept->id]);
        $c = $this->candidate(['status' => PublicationCandidate::NEW, 'publication_id' => $merged->id]);

        $this->publish($c);

        $this->assertSame(PublicationCandidate::DUPLICATE, $c->fresh()->status);
        $this->assertSame($kept->id, $c->fresh()->publication_id);
    }

    public function test_posts_need_the_csrf_token(): void
    {
        $c = $this->candidate();
        // The test run switches the check off; switch it back on for these requests.
        $this->app->instance('env', 'staging');

        foreach (['publish', 'reject', 'undo'] as $action) {
            $this->actingAs($this->lead)->post('/admin/database/queue/'.$c->id.'/'.$action, ['topic' => 'mental-health'])->assertStatus(419);
        }
        $this->assertSame(0, Publication::count());
        $this->assertSame(PublicationCandidate::NEW, $c->fresh()->status);
    }

    /** R9-12: found before the literature database came in, and there as an unclear work. */
    public function test_an_article_that_waits_in_the_review_list_says_so_and_is_not_published(): void
    {
        $work = Publication::factory()->unclear()->create(['doi' => '10.9999/waits']);
        Publication::factory()->out()->create(['doi' => '10.9999/out']);
        $c = $this->candidate(['doi' => '10.9999/waits', 'title' => 'Waiting article (example)']);
        $this->candidate(['doi' => '10.9999/out']);
        $this->candidate(['doi' => null]);

        $page = $this->actingAs($this->lead)->get('/admin/database/queue')->assertOk()
            ->assertSee(route('admin.database.review', ['list' => 'unclear', 'q' => '10.9999/waits']))->getContent();
        $this->assertSame(1, substr_count($page, 'This work waits in the review list.'));

        $this->publish($c)->assertSessionHas('status', 'Not published: this work waits in the review list.');
        $this->assertSame([PublicationCandidate::DUPLICATE, $work->id], [$c->fresh()->status, $c->fresh()->publication_id]);
        $this->assertSame([Publication::UNCLEAR, Publication::HIDDEN], [$work->fresh()->review, $work->fresh()->status]);
    }

    // ----- Overview and tab bar

    public function test_overview_line_and_tile_match_the_number_of_new_candidates(): void
    {
        $page = $this->actingAs($this->lead)->get('/admin')->assertOk();
        $page->assertSeeInOrder(['<b>0</b>', 'Articles to check'], false)->assertDontSee('wait for a check')->assertDontSee('waits for a check');

        $this->candidate();
        $this->actingAs($this->lead)->get('/admin')->assertSeeInOrder(['<b>1</b>', 'Articles to check'], false)->assertSee('1 new article waits for a check')->assertSee('Database Lead')->assertSee('Check');

        PublicationCandidate::factory()->count(2)->create();
        PublicationCandidate::factory()->create(['status' => PublicationCandidate::REJECTED, 'decided_at' => now()]);
        $this->actingAs($this->lead)->get('/admin')->assertSeeInOrder(['<b>3</b>', 'Articles to check'], false)->assertSee('3 new articles wait for a check');
    }

    public function test_overview_line_and_tile_are_not_shown_to_an_editor(): void
    {
        $this->candidate();
        $this->actingAs(User::factory()->withRoles(Role::Editor)->create())->get('/admin')->assertOk()
            ->assertDontSee('wait for a check')->assertDontSee('waits for a check')->assertDontSee('Articles to check');
    }

    public function test_tab_bar_shows_the_count_only_when_above_zero(): void
    {
        $this->actingAs($this->lead)->get('/admin/database/queue')->assertDontSee('articles to check', false);

        PublicationCandidate::factory()->count(2)->create();
        $this->actingAs($this->lead)->get('/admin/database/queue')->assertSee('<small>2<span class="x-vh"> articles to check</span></small>', false);
        $this->actingAs($this->lead)->get('/admin/database/entries')->assertSee('<small>2<span class="x-vh"> articles to check</span></small>', false);
    }

    public function test_log_lines_read_in_plain_words(): void
    {
        $this->assertSame(
            'Marked a found article as already in the database: {entry}',
            LogLines::describe('database', (new DatabaseLog)->forceFill(['action' => DatabaseLog::DUPLICATE])),
        );
    }

    /** R2-30: corrections made under Entries fill the form of an article that waits again. */
    public function test_the_check_page_of_an_undone_article_shows_the_corrected_entry(): void
    {
        $c = $this->candidate(['title' => 'A title as it was found (example)']);
        $this->publish($c);
        Publication::sole()->update(['title' => 'A title that was corrected (example)']);
        $this->actingAs($this->lead)->post('/admin/database/queue/'.$c->id.'/undo');

        $this->actingAs($this->lead)->get(route('admin.database.queue.check', $c))->assertOk()
            ->assertSee('>A title that was corrected (example)</textarea>', false)->assertDontSee('>A title as it was found (example)</textarea>', false);
    }

    /** R2-30: a correction made under Entries while the check page was open is not overwritten. */
    public function test_an_old_check_page_does_not_overwrite_a_correction(): void
    {
        $c = $this->candidate(['title' => 'A title as it was found (example)']);
        $this->publish($c);
        $this->actingAs($this->lead)->post('/admin/database/queue/'.$c->id.'/undo');
        $url = route('admin.database.queue.check', $c);
        $page = $this->actingAs($this->lead)->get($url)->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="seen" value="([0-9a-f]{64})"/', $page, $m));
        Publication::sole()->update(['title' => 'A title that was corrected (example)']);

        $old = ['title' => 'A title as it was found (example)', 'topics' => ['mental-health'], 'seen' => $m[1]];
        $this->publish($c, $old)->assertRedirect($url)->assertSessionHasErrors(['seen' => SeenStamp::STALE]);
        unset($old['seen']);
        $this->publish($c, $old)->assertSessionHasErrors('seen');
        // The short "Publish" without a topic leads to the entry as it was corrected.
        $this->publish($c, ['topic' => ''])->assertSessionHasErrors('topics');
        $this->get($url)->assertOk()->assertSee('A title that was corrected (example)');
        // A wrong field on a page without a mark does not give it a fresh one either.
        $this->publish($c, ['topics' => ['']] + $old)->assertSessionHasErrors('topics');
        $this->get($url)->assertOk()->assertSee('name="seen" value="none"', false);
        $this->publish($c, $old)->assertSessionHasErrors('seen');
        // A page without a mark does not get a fresh one, so the second press is refused too.
        $this->assertSame(1, preg_match('/name="seen" value="([^"]*)"/', (string) $this->get($url)->getContent(), $again));
        $this->publish($c, ['seen' => $again[1]] + $old)->assertSessionHasErrors('seen');
        $old['seen'] = $m[1];
        $this->followingRedirects();
        $this->publish($c, $old)->assertOk()->assertSee(SeenStamp::STALE)->assertSee('name="seen" value="'.$m[1].'"', false)->assertSee('>A title as it was found (example)</textarea>', false);
        $this->assertSame('A title that was corrected (example)', Publication::sole()->title);
        $this->assertSame(Publication::HIDDEN, Publication::sole()->status);

        $page = $this->get($url)->assertOk()->getContent();
        preg_match('/name="seen" value="([0-9a-f]{64})"/', $page, $m);
        $this->publish($c, ['title' => 'A title that was corrected (example)', 'topics' => ['mental-health'], 'seen' => $m[1]])->assertSessionHasNoErrors();
        $this->assertSame(Publication::PUBLISHED, Publication::sole()->status);
    }

    /** An article that was published with all four kinds and undone. */
    private function undone(): PublicationCandidate
    {
        $c = $this->candidate();
        $this->publish($c);
        $entry = Publication::sole();
        $entry->setTopics(['mental-health', 'toxicity', 'integrity']);
        $entry->setThemes(['burnout']);
        $entry->setCountries(['DE']);
        $entry->setMethod('survey');
        $entry->save();
        $this->post('/admin/database/queue/'.$c->id.'/undo');

        return $c;
    }

    /** @return array<mixed> */
    private function sorted(): array
    {
        $entry = Publication::sole();

        return [$entry->topicKeys(), $entry->themeKeys(), $entry->countryCodes(), $entry->method];
    }

    public function test_undo_and_publish_again_keeps_all_topics_themes_countries_and_the_method(): void
    {
        $c = $this->undone();
        $before = $this->sorted();
        $this->assertCount(3, $before[0]);
        $this->get('/admin/database/queue')->assertOk()->assertSee('Topics: ')->assertSee('Mental health')->assertDontSee('id="q-topic-'.$c->id.'"', false);

        $this->publish($c, [])->assertSessionHasNoErrors()->assertSessionHas('status', 'Published in the database.');
        $this->assertSame($before, $this->sorted());

        // From a page that still had the select: one of its topics keeps them all too.
        $this->post('/admin/database/queue/'.$c->id.'/undo');
        $this->publish($c, ['topic' => 'toxicity'])->assertSessionHasNoErrors();
        $this->assertSame([$before, Publication::PUBLISHED], [$this->sorted(), Publication::sole()->status]);
    }

    public function test_a_short_publish_with_another_topic_never_replaces_the_topics(): void
    {
        $c = $this->undone();
        $before = $this->sorted();

        foreach (['education' => 'This entry has topics already. Check them, then publish.', '' => 'Choose a topic.', 'Psychology' => 'Choose a topic.'] as $topic => $message) {
            $this->publish($c, ['topic' => $topic])->assertRedirect('/admin/database/queue/'.$c->id)->assertSessionHasErrors(['topics' => $message]);
            $this->followingRedirects();
            $page = (string) $this->publish($c, ['topic' => $topic])->assertOk()->assertSee($message)->getContent();
            foreach (['mental-health' => 1, 'toxicity' => 1, 'integrity' => 1, 'education' => 0] as $key => $ticked) {
                $this->assertSame($ticked, preg_match('/id="f-topic-'.$key.'"[^>]* checked/', $page), $key);
            }
            $this->assertSame([$before, Publication::HIDDEN], [$this->sorted(), Publication::sole()->status]);
        }
    }

    public function test_an_old_check_page_does_not_overwrite_changed_topics(): void
    {
        $c = $this->undone();
        $page = (string) $this->get('/admin/database/queue/'.$c->id)->getContent();
        preg_match('/name="seen" value="([0-9a-f]{64})"/', $page, $m);
        Publication::sole()->setTopics(['education']);

        $form = ['title' => 'A title (example)', 'topics' => ['mental-health'], 'seen' => $m[1]];
        $this->publish($c, $form)->assertSessionHasErrors(['seen' => SeenStamp::STALE]);
        $this->assertSame(['education'], Publication::sole()->topicKeys());
    }

    public function test_the_queue_list_makes_no_query_per_article(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->lead)->get('/admin/database/queue')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $add = function (): void {
            $entry = Publication::factory()->hidden()->create();
            $entry->setTopics(['mental-health']);
            $this->candidate(['publication_id' => $entry->id]);
        };
        $add();
        $count();
        $before = $count();
        array_map(fn () => $add(), range(1, 8));
        $this->assertSame($before, $count());
    }

    /** R9-06: the first suggested topic stands in the select, all of them are ticked on the check page. */
    public function test_the_suggested_topics_are_preselected(): void
    {
        $c = $this->candidate(['esports' => true, 'suggested_topics' => 'toxicity;education;integrity']);

        $page = (string) $this->actingAs($this->lead)->get('/admin/database/queue')->assertOk()
            ->assertSee('Suggested: esports. '.implode('; ', array_map(Topics::label(...), ['toxicity', 'education', 'integrity'])))->getContent();
        $this->assertSame(1, substr_count($page, ' selected>'));
        $this->assertStringContainsString('<option value="toxicity" selected>', $page);

        $page = (string) $this->get('/admin/database/queue/'.$c->id)->assertOk()->getContent();
        preg_match_all('/id="f-topic-([a-z-]+)"[^>]* checked/', $page, $ticked);
        $this->assertEqualsCanonicalizing(['toxicity', 'education', 'integrity'], $ticked[1]);
        // Nothing is saved before a person presses "Publish".
        $this->assertSame(0, Publication::count());
        $this->assertDatabaseCount('work_topics', 0);
    }

    public function test_a_suggestion_never_overrules_a_person(): void
    {
        $c = $this->undone();
        $c->forceFill(['esports' => true, 'suggested_topics' => 'education'])->save();
        $this->get('/admin/database/queue')->assertDontSee('id="q-topic-'.$c->id.'"', false);
        $page = (string) $this->get('/admin/database/queue/'.$c->id)->assertOk()->getContent();
        $this->assertSame(0, preg_match('/id="f-topic-education"[^>]* checked/', $page));
        $this->assertSame(1, preg_match('/id="f-topic-mental-health"[^>]* checked/', $page));

        // Everything unticked by the person stays unticked after a refused "Publish".
        $new = $this->candidate(['esports' => true, 'suggested_topics' => 'education']);
        $this->followingRedirects();
        $page = (string) $this->publish($new, ['title' => 'A title (example)', 'topics' => ['']])->assertOk()->assertSee('Choose a topic.')->getContent();
        $this->assertSame(0, preg_match('/id="f-topic-[a-z-]+"[^>]* checked/', $page));
    }

    public function test_no_topic_is_suggested_for_an_article_that_is_not_esports_or_with_an_unknown_key(): void
    {
        $this->candidate(['esports' => false, 'suggested_topics' => 'education']);
        $this->candidate(['esports' => true, 'suggested_topics' => 'cooking;Psychology']);

        $this->actingAs($this->lead)->get('/admin/database/queue')->assertOk()->assertDontSee(' selected>', false)->assertDontSee('cooking');
    }

    public function test_after_a_refused_short_publish_the_choice_of_the_person_stands_not_the_suggestion(): void
    {
        $ticked = function (PublicationCandidate $c, string $topic): array {
            $this->followingRedirects();
            $page = (string) $this->publish($c, ['topic' => $topic])->assertOk()->assertSee('Check before publishing')->getContent();
            preg_match_all('/id="f-topic-([a-z-]+)"[^>]* checked/', $page, $m);

            return $m[1];
        };
        $suggestion = ['esports' => true, 'suggested_topics' => 'toxicity;education'];

        // A new article whose year is wrong.
        $new = $this->candidate($suggestion + ['year' => 1200]);
        $this->assertSame(['integrity'], $ticked($new, 'integrity'));
        $this->assertSame([], $ticked($new, ''));

        // Published once, undone, and the topics removed under Entries.
        $entry = Publication::factory()->hidden()->create(['year' => 1200]);
        $undone = $this->candidate($suggestion + ['publication_id' => $entry->id, 'year' => 1200]);
        $this->assertSame(['integrity'], $ticked($undone, 'integrity'));
        $this->assertSame([], $ticked($undone, ''));
        $this->assertDatabaseCount('work_topics', 0);
    }

    // ----- R1-95: the same page after a decision, and a hint to an entry with the same title

    public function test_after_every_decision_the_same_page_of_the_list_opens(): void
    {
        PublicationCandidate::factory()->count(65)->create();
        $ids = CandidateQueue::waiting()->pluck('id')->all();
        $html = $this->actingAs($this->lead)->get('/admin/database/queue?page=2')->assertOk()->assertSee('65 articles wait for a check, page 2 of 3')->getContent();
        foreach (['publish', 'reject'] as $do) {
            $this->assertStringContainsString('action="'.url('/admin/database/queue/'.$ids[30].'/'.$do).'?page=2"', $html);
        }
        $this->assertStringContainsString('href="'.url('/admin/database/queue/'.$ids[30]).'?page=2"', $html);

        $this->post('/admin/database/queue/'.$ids[30].'/reject?page=2')->assertRedirect('/admin/database/queue?page=2');
        $this->post('/admin/database/queue/'.$ids[31].'/publish?page=2', ['topic' => 'mental-health'])->assertRedirect('/admin/database/queue?page=2');
        $this->post('/admin/database/queue/'.$ids[30].'/undo?page=2')->assertRedirect('/admin/database/queue?page=2');
        // Without a topic: to the check page and from there back to the same page.
        $this->post('/admin/database/queue/'.$ids[32].'/publish?page=2')->assertRedirect('/admin/database/queue/'.$ids[32].'?page=2');
        $check = $this->get('/admin/database/queue/'.$ids[32].'?page=2')->assertOk()->getContent();
        $this->assertStringContainsString('href="'.route('admin.database.queue', ['page' => 2]).'"', $check);
        $this->assertStringContainsString('/publish?page=2"', $check);
        $this->assertStringContainsString('/reject?page=2"', $check);
        $this->get('/admin/database/queue/'.$ids[31].'?page=2')->assertRedirect('/admin/database/queue?page=2');
    }

    public function test_when_the_last_page_becomes_empty_the_one_before_opens_with_the_message(): void
    {
        PublicationCandidate::factory()->count(31)->create();
        $last = CandidateQueue::waiting()->pluck('id')->last();

        $this->actingAs($this->lead)->followingRedirects()->post('/admin/database/queue/'.$last.'/reject?page=2')->assertOk()
            ->assertSee('30 articles wait for a check')->assertSee('Discarded.');
        $this->assertStringNotContainsString('page=', url()->current());
        $this->actingAs($this->lead)->get('/admin/database/queue?page=2')->assertRedirect('/admin/database/queue');
        // The list of decided articles has its own number, alone and together with the other one.
        $this->candidate();
        $this->actingAs($this->lead)->get('/admin/database/queue?decided=5')->assertRedirect('/admin/database/queue');
        $this->actingAs($this->lead)->get('/admin/database/queue?page=2&decided=5')->assertRedirect('/admin/database/queue?page=2');
    }

    public function test_a_page_from_the_address_is_checked_and_nothing_else_is_passed_on(): void
    {
        foreach (['page=1', 'page=0', 'page=-3', 'page=x', 'page[]=2', 'page=2"><b>', 'next=https://evil.example', 'page=99999999'] as $query) {
            $c = $this->candidate();
            $this->actingAs($this->lead)->post('/admin/database/queue/'.$c->id.'/reject?'.$query)->assertRedirect('/admin/database/queue');
        }
        $this->actingAs($this->lead)->post('/admin/database/queue/'.$this->candidate()->id.'/reject?page=3&decided=2')->assertRedirect('/admin/database/queue?page=3&decided=2');
    }

    public function test_an_entry_with_the_same_title_and_year_is_named_and_publishing_still_works(): void
    {
        $entry = Publication::factory()->create(['title' => 'Coaching in Esports: an Invented Study', 'year' => 2026, 'doi' => null]);
        $same = $this->candidate(['title' => 'Coaching in esports – an invented study', 'year' => 2026]);
        $otherYear = $this->candidate(['title' => 'Coaching in esports: an invented study', 'year' => 2025]);
        $hint = 'The database has an entry with this title and year.';

        $html = $this->actingAs($this->lead)->get('/admin/database/queue')->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, $hint));
        $this->assertStringContainsString('href="'.route('admin.database.edit', $entry->id).'"', $html);
        $this->get('/admin/database/queue/'.$same->id)->assertOk()->assertSee($hint);
        $this->get('/admin/database/queue/'.$otherYear->id)->assertOk()->assertDontSee($hint);

        $this->publish($same)->assertRedirect('/admin/database/queue');
        $this->assertSame(PublicationCandidate::PUBLISHED, $same->refresh()->status);

        // Undone: its own entry is no second one, but the older one still is.
        $this->post('/admin/database/queue/'.$same->id.'/undo');
        $this->get('/admin/database/queue/'.$same->id)->assertOk()->assertSee($hint)->assertSee(route('admin.database.edit', $entry->id), false);
        // Also when the other entry is the newer one.
        $newer = Publication::factory()->create(['title' => 'Coaching in Esports: an Invented Study', 'year' => 2026, 'doi' => null]);
        $entry->forceFill(['status' => Publication::MERGED])->saveQuietly();
        $this->get('/admin/database/queue/'.$same->id)->assertOk()->assertSee(route('admin.database.edit', $newer->id), false);
        $newer->forceFill(['status' => Publication::MERGED])->saveQuietly();
        $this->get('/admin/database/queue/'.$same->id)->assertOk()->assertDontSee($hint);
    }
}
