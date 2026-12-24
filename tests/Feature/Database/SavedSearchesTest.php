<?php

namespace Tests\Feature\Database;

use App\Database\SavedSearches;
use App\Models\DatabaseLog;
use App\Models\MemberAdminLog;
use App\Models\Publication;
use App\Models\SavedSearch;
use App\Models\User;
use App\Search\PublicationQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/** R2-12: saved searches for members. The browser part for visitors is in BrowserListTest. */
class SavedSearchesTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->member = User::factory()->create();
        Publication::factory()->create(['title' => 'Esports psychology and stress', 'authors' => 'Scholz, T.', 'year' => 2022, 'venue' => 'V', 'doi' => null]);
    }

    private function rows(?User $user = null): int
    {
        return DB::table('saved_searches')->where('user_id', ($user ?? $this->member)->id)->count();
    }

    /** @param array<string, string> $params */
    private function save(array $params, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->member)->post('/saved/searches', $params);
    }

    private function saveMany(User $user, int $n): void
    {
        for ($i = 1; $i <= $n; $i++) {
            app(SavedSearches::class)->add($user, PublicationQuery::fromArray(['q' => 'word'.$i]));
        }
    }

    public function test_a_member_saves_a_search_from_the_search_page(): void
    {
        $this->from('/database?q=stress&type=article')->actingAs($this->member)
            ->post('/saved/searches', ['q' => 'stress', 'type' => 'article'])
            ->assertRedirect(url('/database?q=stress&type=article').'#save-search')
            ->assertSessionHas('status', 'Search saved in your library. You get an e-mail when new entries match.')
            ->assertSessionHas('search_status', true);

        $row = SavedSearch::firstOrFail();
        $this->assertSame($this->member->id, $row->user_id);
        $this->assertSame(['q' => 'stress', 'type' => 'article'], $row->params);
        $this->assertSame(SavedSearches::hash(['q' => 'stress', 'type' => 'article']), $row->params_hash);
    }

    public function test_the_status_line_shows_on_the_search_page(): void
    {
        $this->from('/database?q=stress')->actingAs($this->member)->post('/saved/searches', ['q' => 'stress']);

        $this->actingAs($this->member)->get('/database?q=stress')
            ->assertSee('id="save-search"', false)->assertSee('Search saved in your library.');
        $this->actingAs($this->member)->get('/database?q=stress')->assertDontSee('id="save-search"', false);
    }

    public function test_saving_the_same_search_again_keeps_one_row(): void
    {
        $this->save(['q' => 'stress', 'type' => 'article', 'oa' => '1']);
        $this->save(['oa' => 'true', 'type' => 'article', 'q' => '  stress  '])
            ->assertSessionHas('status', 'This search is already in your library.');

        $this->assertSame(1, $this->rows());
    }

    public function test_the_51st_search_is_refused(): void
    {
        $this->saveMany($this->member, 50);

        $this->save(['q' => 'one more'])->assertSessionHas('status', 'Your library is full at 50 searches. Remove one to save another.');
        $this->assertSame(50, $this->rows());
        // A search that is there already is still "already", also when full.
        $this->save(['q' => 'word1'])->assertSessionHas('status', 'This search is already in your library.');
    }

    public function test_an_empty_search_is_not_saved(): void
    {
        $this->save([])->assertSessionHas('status', 'Choose a word or a filter first, then save the search.');
        $this->save(['q' => '   ', 'type' => 'nonsense'])->assertSessionHas('status', 'Choose a word or a filter first, then save the search.');

        $this->assertSame(0, $this->rows());
    }

    public function test_new_sort_and_paging_are_never_stored(): void
    {
        $this->save(['q' => 'stress', 'new' => '1', 'sort' => 'old', 'more' => '2', 'page' => '3']);
        $this->save(['new' => '1', 'sort' => 'old']);

        $this->assertSame(1, $this->rows());
        $this->assertSame(['q' => 'stress'], SavedSearch::firstOrFail()->params);
    }

    public function test_unknown_and_overlong_values_are_dropped_before_saving(): void
    {
        $this->save(['q' => str_repeat('a', 300), 'topic' => 'Not a topic', 'years' => 'later', 'lang' => 'xx', 'author' => str_repeat('b', 120), 'evil' => 'x', 'q2' => 'y']);

        $params = SavedSearch::firstOrFail()->params;
        $this->assertSame(['q', 'author'], array_keys($params));
        $this->assertSame(PublicationQuery::MAX_WORDS_LENGTH, mb_strlen($params['q']));
        $this->assertSame(PublicationQuery::MAX_AUTHOR_LENGTH, mb_strlen($params['author']));
    }

    public function test_the_save_form_shows_only_when_a_word_or_filter_is_set(): void
    {
        $action = 'action="'.route('saved.searches.store').'"';

        $this->actingAs($this->member)->get('/database')->assertDontSee('Save this search');
        $this->actingAs($this->member)->get('/database?new=1')->assertDontSee('Save this search');
        $this->actingAs($this->member)->get('/database?sort=old')->assertDontSee('Save this search');
        $this->actingAs($this->member)->get('/database?q=stress')->assertSee('Save this search')->assertSee($action, false);
        $this->actingAs($this->member)->get('/database?oa=1')->assertSee($action, false);
    }

    public function test_the_save_form_carries_the_search_in_hidden_fields_escaped(): void
    {
        $html = $this->actingAs($this->member)->get('/database?'.http_build_query(['q' => '"><script>alert(1)</script>', 'new' => '1']))->getContent();

        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertMatchesRegularExpression('/<input type="hidden" name="q" value="&quot;&gt;&lt;script&gt;alert\(1\)&lt;\/script&gt;">/', $html);
        $this->assertStringNotContainsString('type="hidden" name="new"', $html);
        $this->assertStringContainsString('name="_token"', $html);
    }

    public function test_the_saved_library_lists_searches_with_run_feed_and_remove(): void
    {
        $this->save(['q' => 'stress', 'type' => 'article']);
        $search = SavedSearch::firstOrFail();

        $this->actingAs($this->member)->get('/saved')->assertOk()
            ->assertSee('Saved searches (1)')
            ->assertSee('Search in the database')
            ->assertSee('“stress” · Journal articles')
            ->assertSee('You get an e-mail when new entries match.')
            ->assertSee('href="'.url('/database?q=stress&amp;type=article').'"', false)
            ->assertSee('href="'.url('/feed/database.xml?q=stress&amp;type=article').'"', false)
            ->assertSee('Follow with a feed')
            ->assertSee('action="'.url('/saved/searches/'.$search->id).'"', false)
            ->assertSee('aria-label="Remove the search “stress” · Journal articles from my library"', false)
            ->assertSee('The publications and searches you want to come back to.');
    }

    public function test_the_saved_library_shows_the_empty_text_for_searches(): void
    {
        $this->actingAs($this->member)->get('/saved')
            ->assertSee('Saved searches (0)')
            ->assertSee('No saved search yet. Search or filter the')
            ->assertSee('then choose “Save this search”.');
    }

    public function test_run_it_finds_what_the_search_found(): void
    {
        // A filter, not a word: MySQL's full-text index sees only committed rows, and these tests run in a transaction.
        $this->save(['years' => 'y20']);
        $params = SavedSearch::firstOrFail()->toQuery()->toParams();

        $this->get(route('database.index', $params))->assertOk()->assertSee('Esports psychology and stress')->assertSee('1 of 1 entries');
        $this->get(route('feed.database', $params))->assertOk()->assertSee('Esports psychology and stress');
    }

    public function test_a_member_removes_a_search(): void
    {
        $this->save(['q' => 'stress']);
        $this->save(['q' => 'other']);
        $id = SavedSearch::where('params_hash', SavedSearches::hash(['q' => 'stress']))->value('id');

        $this->actingAs($this->member)->delete('/saved/searches/'.$id)
            ->assertRedirect(url('/saved').'#searches')
            ->assertSessionHas('searches_status', 'Search removed from your library.');

        $this->assertSame(1, $this->rows());
        $this->assertNull(SavedSearch::find($id));
    }

    public function test_the_redirect_after_saving_never_leads_to_another_site(): void
    {
        foreach (['https://evil.example/database?q=x', 'https://evil.example.attacker/'.url('/')] as $referer) {
            $this->actingAs($this->member)->withHeader('referer', $referer)->post('/saved/searches', ['q' => 'stress'])
                ->assertRedirect(route('database.index', ['q' => 'stress']).'#save-search');
        }
        $this->actingAs($this->member)->withHeaders(['referer' => ''])->post('/saved/searches', ['q' => 'stress', 'type' => 'book'])
            ->assertRedirect(route('database.index', ['q' => 'stress', 'type' => 'book']).'#save-search');
    }

    public function test_a_guest_saving_is_sent_to_sign_in_and_nothing_is_stored(): void
    {
        $this->post('/saved/searches', ['q' => 'stress'])->assertRedirect('/members/sign-in');
        $this->assertDatabaseCount('saved_searches', 0);
    }

    public function test_a_guest_removing_is_sent_to_sign_in(): void
    {
        $this->saveMany($this->member, 1);

        $this->delete('/saved/searches/'.SavedSearch::firstOrFail()->id)->assertRedirect('/members/sign-in');
        $this->assertSame(1, $this->rows());
    }

    public function test_a_user_without_the_member_role_cannot_save(): void
    {
        $this->save(['q' => 'stress'], User::factory()->unapproved()->create())->assertForbidden();
        $this->assertDatabaseCount('saved_searches', 0);
    }

    public function test_a_user_without_the_member_role_cannot_remove(): void
    {
        $this->saveMany($this->member, 1);

        $this->actingAs(User::factory()->unapproved()->create())->delete('/saved/searches/'.SavedSearch::firstOrFail()->id)->assertForbidden();
        $this->assertSame(1, $this->rows());
    }

    public function test_another_members_search_answers_404_and_stays(): void
    {
        $other = User::factory()->create();
        $this->saveMany($other, 1);
        $id = SavedSearch::firstOrFail()->id;

        $this->actingAs($this->member)->delete('/saved/searches/'.$id)->assertNotFound();
        $this->actingAs($this->member)->delete('/saved/searches/999999')->assertNotFound();
        $this->assertSame(1, $this->rows($other));
    }

    public function test_a_non_numeric_id_answers_404(): void
    {
        $this->actingAs($this->member)->delete('/saved/searches/abc')->assertNotFound();
        $this->actingAs($this->member)->delete('/saved/searches/1.5')->assertNotFound();
    }

    public function test_a_member_sees_only_their_own_searches(): void
    {
        $other = User::factory()->create();
        app(SavedSearches::class)->add($other, PublicationQuery::fromArray(['q' => 'secret interest']));
        $this->save(['q' => 'my interest']);

        $this->actingAs($this->member)->get('/saved')->assertSee('my interest')->assertDontSee('secret interest')->assertSee('Saved searches (1)');
    }

    public function test_saving_and_removing_need_the_csrf_token(): void
    {
        $this->saveMany($this->member, 1);
        // The test run switches the check off; switch it back on for these requests.
        $this->app->instance('env', 'staging');

        $this->actingAs($this->member)->post('/saved/searches', ['q' => 'stress'])->assertStatus(419);
        $this->actingAs($this->member)->delete('/saved/searches/'.SavedSearch::firstOrFail()->id)->assertStatus(419);
        $this->assertSame(1, $this->rows());
    }

    public function test_saving_is_throttled(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->save(['q' => 'stress'])->assertRedirect();
        }

        $this->save(['q' => 'stress'])->assertStatus(429);
    }

    public function test_saving_and_removing_write_no_log_line(): void
    {
        Log::spy();
        $logs = [DatabaseLog::count(), MemberAdminLog::count()];

        $this->save(['q' => 'secret words']);
        $this->actingAs($this->member)->delete('/saved/searches/'.SavedSearch::firstOrFail()->id);
        $this->actingAs($this->member)->get('/saved');

        foreach (['info', 'debug', 'notice', 'warning', 'error'] as $level) {
            Log::shouldNotHaveReceived($level);
        }
        $this->assertSame($logs, [DatabaseLog::count(), MemberAdminLog::count()]);
    }

    public function test_a_rejected_save_flashes_no_old_input(): void
    {
        // Really refused: the library is full.
        $this->saveMany($this->member, 50);
        $this->save(['q' => 'secret words', 'topic' => 'nonsense', 'new' => '1'])
            ->assertSessionHas('status', 'Your library is full at 50 searches. Remove one to save another.')->assertSessionMissing('_old_input');
        $this->assertSame(50, $this->rows());
        $this->save([])->assertSessionMissing('_old_input')->assertSessionHasNoErrors();
        $this->save(['q' => 'secret words'], User::factory()->unapproved()->create())->assertSessionMissing('_old_input');
    }

    public function test_the_saved_page_is_not_stored_in_shared_caches(): void
    {
        $this->save(['q' => 'stress']);

        $this->actingAs($this->member)->get('/saved')->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_the_data_download_holds_the_saved_searches(): void
    {
        $this->save(['q' => 'stress', 'type' => 'article']);
        $this->save(['author' => 'Scholz']);
        $other = User::factory()->create();
        app(SavedSearches::class)->add($other, PublicationQuery::fromArray(['q' => 'not mine']));

        $data = $this->actingAs($this->member)->get('/members/profile/data')->assertOk()->json('saved_searches');

        $this->assertCount(2, $data);
        $this->assertSame('“stress” · Journal articles', $data[0]['label']);
        $this->assertSame(['q' => 'stress', 'type' => 'article'], $data[0]['params']);
        $this->assertNotEmpty($data[0]['saved_at']);
        $this->assertStringNotContainsString('not mine', json_encode($data));
    }

    public function test_deleting_a_user_deletes_their_saved_searches(): void
    {
        $other = User::factory()->create();
        $this->saveMany($this->member, 2);
        $this->saveMany($other, 1);

        $this->member->delete();

        $this->assertSame(0, $this->rows($this->member));
        $this->assertSame(1, $this->rows($other));
    }

    public function test_the_same_search_in_another_key_order_has_the_same_hash(): void
    {
        $a = PublicationQuery::fromArray(['q' => 'x', 'type' => 'book', 'oa' => '1']);
        $b = PublicationQuery::fromArray(['oa' => '1', 'type' => 'book', 'q' => 'x']);

        $this->assertSame(SavedSearches::hash($a->toParams()), SavedSearches::hash($b->toParams()));
        $this->assertSame(1, preg_match('/\A[0-9a-f]{64}\z/', SavedSearches::hash($a->toParams())));
    }

    public function test_letters_of_other_scripts_are_stored_and_read_back(): void
    {
        $this->save(['q' => 'Киберспорт', 'author' => 'Müller']);

        $row = SavedSearch::firstOrFail();
        $this->assertSame(['q' => 'Киберспорт', 'author' => 'Müller'], $row->params);
        $this->assertSame(['q' => 'Киберспорт', 'author' => 'Müller'], $row->toQuery()->toParams());
    }

    public function test_theme_and_reviewed_are_saved(): void
    {
        $this->save(['topic' => 'mental-health', 'theme' => 'burnout', 'reviewed' => '1']);

        $this->assertEquals(['topic' => 'mental-health', 'theme' => 'burnout', 'reviewed' => '1'], SavedSearch::sole()->params);
    }

    public function test_a_guest_and_an_account_without_the_member_role_cannot_save_a_topic_search(): void
    {
        $this->post('/saved/searches', ['topic' => 'mental-health'])->assertRedirect('/members/sign-in');
        $this->save(['topic' => 'mental-health'], User::factory()->unapproved()->create())->assertForbidden();
        $this->assertDatabaseCount('saved_searches', 0);
    }
}
