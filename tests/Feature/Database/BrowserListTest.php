<?php

namespace Tests\Feature\Database;

use App\Atlas\Topics;
use App\Database\SavedLibrary;
use App\Database\SavedSearches;
use App\Models\Publication;
use App\Models\ReadingList;
use App\Models\SavedSearch;
use App\Models\User;
use App\Search\PublicationQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * R2-11: the saved library for visitors, kept in the browser. The script itself is checked by hand;
 * these tests cover what the server renders for it, the move, and the promises the script must keep.
 */
class BrowserListTest extends TestCase
{
    use RefreshDatabase;

    private const NOTE = 'Saving keeps publications in this browser only.';

    private User $member;

    private Publication $entry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->member = User::factory()->create();
        $this->entry = Publication::factory()->create(['title' => 'Esports psychology and stress', 'authors' => 'Scholz, T.', 'year' => 2022, 'venue' => 'V', 'doi' => null]);
    }

    private function rows(?User $user = null): int
    {
        return DB::table('saved_publications')->where('user_id', ($user ?? $this->member)->id)->count();
    }

    private function readingList(): ReadingList
    {
        $list = new ReadingList(['slug' => 'basics', 'name' => 'Basics', 'note' => 'N.', 'order' => 'newest_first']);
        $list->forceFill(['status' => ReadingList::PUBLISHED])->save();
        $list->publications()->attach($this->entry->id);

        return $list;
    }

    public function test_the_guest_saved_page_shows_the_browser_notice(): void
    {
        $html = $this->get('/saved')->assertOk()
            ->assertSee('Kept in this browser only')
            ->assertSee('Sign in</a> and move it into your account.', false)
            ->assertSee('works only with scripts switched on in this browser')
            ->assertSee('Nothing saved yet.')
            ->assertSee('<template', false)
            ->getContent();

        $this->assertMatchesRegularExpression('/<section[^>]*data-browser-list[^>]*\shidden/', $html);
        $this->assertStringNotContainsString('it moves', $html);
    }

    public function test_the_guest_saved_page_has_no_member_parts(): void
    {
        $this->get('/saved')->assertDontSee('Kept in your account')
            ->assertDontSee('data-browser-move', false)
            ->assertDontSee('action="'.route('saved.move').'"', false)
            ->assertDontSee('/saved/publications/', false);
    }

    public function test_guest_save_controls_carry_public_data(): void
    {
        $this->readingList();
        $apa = 'Scholz, T. (2022). Esports psychology and stress. V.';

        foreach (['/database', '/database/scholz-2022', '/database/lists/basics'] as $address) {
            $this->get($address)->assertOk()
                ->assertSee('Sign in to save')
                ->assertSee('data-save-guest', false)
                ->assertSee('data-browser-save', false)
                ->assertSee('data-slug="scholz-2022"', false)
                ->assertSee('data-title="Esports psychology and stress"', false)
                ->assertSee('data-reference="'.$apa.'"', false)
                ->assertSee('aria-describedby="browser-note"', false);
        }
    }

    public function test_the_browser_note_appears_once_per_page(): void
    {
        $this->readingList();
        Publication::factory()->count(3)->create();

        foreach (['/database', '/database/lists/basics', '/database/scholz-2022'] as $address) {
            $html = $this->get($address)->assertOk()->getContent();
            $this->assertSame(1, substr_count($html, self::NOTE), $address);
            $this->assertMatchesRegularExpression('/<p[^>]*id="browser-note"[^>]*\shidden/', $html);
            $this->assertStringNotContainsString('data-browser-note', $this->actingAs($this->member)->get($address)->getContent());
            $this->flushSession();
            auth()->logout();
        }
    }

    public function test_guest_save_data_is_escaped(): void
    {
        Publication::factory()->create(['title' => 'Bad "><script>alert(1)</script> title', 'authors' => 'Evil, E.', 'year' => 2020]);

        $html = $this->get('/database/evil-2020')->assertOk()->getContent();

        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringContainsString('data-title="Bad &quot;&gt;&lt;script&gt;alert(1)', $html);
    }

    public function test_members_get_no_browser_save_controls(): void
    {
        $this->readingList();

        foreach (['/database', '/database/scholz-2022', '/database/lists/basics', '/saved'] as $address) {
            $page = $this->actingAs($this->member)->get($address)->assertOk();
            foreach (['data-browser-save', 'data-browser-note', 'browser-list-text', 'data-browser-count', 'data-browser-list', 'browser-note'] as $hook) {
                $page->assertDontSee($hook, false);
            }
        }
        $this->actingAs($this->member)->get('/database/scholz-2022')->assertSee(route('saved.store', 'scholz-2022'), false);
    }

    public function test_a_signed_in_user_without_the_member_role_gets_no_browser_controls(): void
    {
        $unapproved = User::factory()->unapproved()->create();

        $page = $this->actingAs($unapproved)->get('/database/scholz-2022')->assertOk();
        foreach (['data-browser-save', 'data-browser-note', 'data-save-guest', 'browser-list-text'] as $hook) {
            $page->assertDontSee($hook, false);
        }
        $this->actingAs($unapproved)->get('/saved')->assertForbidden();
    }

    public function test_the_guest_header_has_the_browser_count_hook(): void
    {
        $this->get('/')->assertSee('data-browser-count="badge"', false)
            ->assertSee('data-browser-count="label"', false)
            ->assertSee('data-browser-count="menu"', false)
            ->assertSee('id="browser-list-text"', false)
            ->assertSee('Saved to your library. It is kept in this browser. Sign in to keep it in your account.')
            ->assertSee('Your browser keeps at most 200 publications.');
    }

    public function test_the_move_form_is_offered_hidden_to_members_on_saved_and_members(): void
    {
        foreach (['/saved', '/members'] as $address) {
            $html = $this->actingAs($this->member)->get($address)->assertOk()->getContent();
            $this->assertMatchesRegularExpression('/<form[^>]*action="[^"]*saved\/move"[^>]*data-browser-move[^>]*\shidden/', $html, $address);
            $this->assertStringContainsString('name="_token"', $html);
            $this->assertStringContainsString('Move the :n items saved in this browser into your account', $html);
        }
    }

    public function test_move_saves_published_entries(): void
    {
        Publication::factory()->create(['authors' => 'Berg, A.', 'year' => 2021]);

        $this->actingAs($this->member)->from('/saved')->post('/saved/move', ['slugs' => ['scholz-2022', 'berg-2021']])
            ->assertRedirect(url('/saved').'#publications')
            ->assertSessionHas('status', 'Your 2 saved items are now in your account.')
            ->assertSessionHas('browser_forget', ['slugs' => ['scholz-2022', 'berg-2021'], 'searches' => []]);
        $this->assertSame(2, $this->rows());

        $this->actingAs($this->member)->get('/saved')->assertSee('Publications (2)');
    }

    public function test_move_says_item_for_one(): void
    {
        $this->actingAs($this->member)->post('/saved/move', ['slugs' => ['scholz-2022']])
            ->assertSessionHas('status', 'Your saved item is now in your account.');
    }

    public function test_move_ignores_unknown_hidden_and_malformed_slugs(): void
    {
        Publication::factory()->hidden()->create(['authors' => 'Secret, A.', 'year' => 2021]);

        $this->actingAs($this->member)->post('/saved/move', ['slugs' => ['scholz-2022', 'secret-2021', 'never-existed-2020', 'Bad Slug/../x', 'UPPER-2020']])
            ->assertSessionHas('status', 'Your saved item is now in your account. 4 were no longer in the database and were left out and removed from this browser.');
        $this->assertSame(1, $this->rows());
        $this->assertDatabaseMissing('saved_publications', ['publication_id' => Publication::where('slug', 'secret-2021')->value('id')]);
    }

    public function test_move_resolves_a_merged_entry_to_the_kept_one(): void
    {
        $old = Publication::factory()->create(['authors' => 'Old, A.', 'year' => 2019]);
        $old->forceFill(['status' => Publication::MERGED, 'merged_into_id' => $this->entry->id])->save();

        $this->actingAs($this->member)->post('/saved/move', ['slugs' => ['old-2019']])
            ->assertSessionHas('status', 'Your saved item is now in your account.');

        $this->assertDatabaseHas('saved_publications', ['user_id' => $this->member->id, 'publication_id' => $this->entry->id]);
        $this->assertSame(1, $this->rows());
    }

    public function test_a_merged_entry_whose_kept_entry_is_hidden_is_left_out(): void
    {
        $kept = Publication::factory()->hidden()->create(['authors' => 'Kept, A.', 'year' => 2018]);
        $old = Publication::factory()->create(['authors' => 'Old, A.', 'year' => 2019]);
        $old->forceFill(['status' => Publication::MERGED, 'merged_into_id' => $kept->id])->save();

        $this->actingAs($this->member)->post('/saved/move', ['slugs' => ['old-2019']])
            ->assertSessionHas('status', 'Nothing was moved. 1 was no longer in the database and was left out and removed from this browser.');
        $this->assertSame(0, $this->rows());
    }

    public function test_moving_twice_keeps_one_row_each(): void
    {
        $this->actingAs($this->member)->post('/saved/move', ['slugs' => ['scholz-2022']]);
        $this->actingAs($this->member)->post('/saved/move', ['slugs' => ['scholz-2022', 'scholz-2022']]);

        $this->assertSame(1, $this->rows());
    }

    public function test_move_keeps_existing_saved_items(): void
    {
        $other = Publication::factory()->create(['authors' => 'Berg, A.', 'year' => 2021]);
        app(SavedLibrary::class)->add($this->member, $other);

        $this->actingAs($this->member)->post('/saved/move', ['slugs' => ['scholz-2022']]);

        $this->assertSame(2, $this->rows());
        $this->assertDatabaseHas('saved_publications', ['user_id' => $this->member->id, 'publication_id' => $other->id]);
    }

    public function test_move_respects_the_library_limit_and_keeps_the_rest_in_the_browser(): void
    {
        $template = collect($this->entry->getAttributes())->except('id')->all();
        for ($i = 0; $i < SavedLibrary::LIMIT - 1; $i++) {
            $id = DB::table('publications')->insertGetId([...$template, 'slug' => 'filler-'.$i, 'doi' => null]);
            DB::table('saved_publications')->insert(['user_id' => $this->member->id, 'publication_id' => $id, 'created_at' => now()]);
        }
        Publication::factory()->create(['authors' => 'Berg, A.', 'year' => 2021]);
        Publication::factory()->create(['authors' => 'Cole, A.', 'year' => 2020]);

        $response = $this->actingAs($this->member)->post('/saved/move', ['slugs' => ['scholz-2022', 'berg-2021', 'cole-2020']]);

        $this->assertSame(SavedLibrary::LIMIT, $this->rows());
        $response->assertSessionHas('status', 'Your saved item is now in your account. Your library is full at 500 publications. 2 stay in this browser.');
        $response->assertSessionHas('browser_forget', ['slugs' => ['scholz-2022'], 'searches' => []]);
    }

    public function test_move_refuses_more_than_200_slugs_and_saves_nothing(): void
    {
        $slugs = array_map(fn ($i) => 'slug-'.$i, range(1, 201));

        $this->actingAs($this->member)->from('/saved')->followingRedirects()->post('/saved/move', ['slugs' => $slugs])
            ->assertSee('Not saved.')
            ->assertSee('The list in this browser holds more than 200 publications. Nothing was moved.');
        $this->assertSame(0, $this->rows());
    }

    public function test_move_refuses_a_slug_that_is_too_long(): void
    {
        $this->actingAs($this->member)->from('/saved')->post('/saved/move', ['slugs' => ['scholz-2022', str_repeat('a', 121)]])->assertSessionHasErrors();
        $this->assertSame(0, $this->rows());
    }

    public function test_move_refuses_a_missing_or_wrong_shaped_list(): void
    {
        foreach ([[], ['slugs' => []], ['slugs' => 'scholz-2022'], ['slugs' => [['x']]], ['slugs' => ['']]] as $body) {
            $this->actingAs($this->member)->from('/saved')->post('/saved/move', $body)->assertRedirect('/saved')->assertSessionHasErrors();
        }
        $this->actingAs($this->member)->from('/saved')->followingRedirects()->post('/saved/move', [])
            ->assertSee('There was nothing to move.');
        $this->assertSame(0, $this->rows());
    }

    public function test_the_forget_list_is_escaped(): void
    {
        $html = $this->actingAs($this->member)->withSession(['browser_forget' => ['slugs' => ['a"><script>alert(1)</script>'], 'searches' => []]])->get('/saved')->getContent();

        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringContainsString('data-browser-forget="', $html);
    }

    public function test_after_a_real_move_the_saved_page_names_exactly_what_the_browser_forgets(): void
    {
        $this->actingAs($this->member)->post('/saved/move', ['slugs' => ['scholz-2022', 'nobody-2000']]);

        $html = $this->actingAs($this->member)->get('/saved')->getContent();
        preg_match('/data-browser-forget="([^"]*)"/', $html, $found);
        $this->assertSame(['slugs' => ['scholz-2022', 'nobody-2000'], 'searches' => []], json_decode(html_entity_decode($found[1]), true));

        // Shown once: the next visit carries no marker.
        $this->assertStringNotContainsString('data-browser-forget', $this->actingAs($this->member)->get('/saved')->getContent());
    }

    public function test_left_out_slugs_are_forgotten_and_refused_ones_stay_when_the_library_is_full(): void
    {
        $template = collect($this->entry->getAttributes())->except('id')->all();
        for ($i = 0; $i < SavedLibrary::LIMIT - 1; $i++) {
            $id = DB::table('publications')->insertGetId([...$template, 'slug' => 'filler-'.$i, 'doi' => null]);
            DB::table('saved_publications')->insert(['user_id' => $this->member->id, 'publication_id' => $id, 'created_at' => now()]);
        }
        Publication::factory()->create(['authors' => 'Berg, A.', 'year' => 2021]);

        $response = $this->actingAs($this->member)->post('/saved/move', ['slugs' => ['scholz-2022', 'berg-2021', 'nobody-2000']]);

        $response->assertSessionHas('status', 'Your saved item is now in your account. 1 was no longer in the database and was left out and removed from this browser. Your library is full at 500 publications. 1 stay in this browser.');
        $response->assertSessionHas('browser_forget', ['slugs' => ['scholz-2022', 'nobody-2000'], 'searches' => []]);
        $html = $this->actingAs($this->member)->get('/saved')->getContent();
        preg_match('/data-browser-forget="([^"]*)"/', $html, $found);
        $this->assertSame(['slugs' => ['scholz-2022', 'nobody-2000'], 'searches' => []], json_decode(html_entity_decode($found[1]), true));
    }

    public function test_move_sends_a_guest_to_sign_in_and_stores_nothing(): void
    {
        $this->post('/saved/move', ['slugs' => ['scholz-2022']])->assertRedirect('/members/sign-in');
        $this->assertDatabaseCount('saved_publications', 0);
    }

    public function test_move_refuses_a_user_without_the_member_role(): void
    {
        $unapproved = User::factory()->unapproved()->create();

        $this->actingAs($unapproved)->post('/saved/move', ['slugs' => ['scholz-2022']])->assertForbidden();
        $this->assertDatabaseCount('saved_publications', 0);
    }

    public function test_move_needs_the_csrf_token(): void
    {
        // The test run switches the check off; switch it back on for this request.
        $this->app->instance('env', 'staging');

        $this->actingAs($this->member)->post('/saved/move', ['slugs' => ['scholz-2022']])->assertStatus(419);
        $this->assertSame(0, $this->rows());
    }

    public function test_move_is_throttled(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->actingAs($this->member)->post('/saved/move', ['slugs' => ['scholz-2022']])->assertRedirect();
        }

        $this->actingAs($this->member)->post('/saved/move', ['slugs' => ['scholz-2022']])->assertStatus(429);
    }

    public function test_move_writes_no_log_line(): void
    {
        Log::spy();

        $this->actingAs($this->member)->post('/saved/move', ['slugs' => ['scholz-2022', 'nobody-2000']]);

        foreach (['info', 'debug', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'] as $level) {
            Log::shouldNotHaveReceived($level);
        }
        Log::shouldNotHaveReceived('log');
    }

    public function test_guest_pages_set_only_the_session_cookie(): void
    {
        foreach (['/saved', '/database', '/database/scholz-2022'] as $address) {
            $names = array_map(fn ($c) => $c->getName(), $this->get($address)->headers->getCookies());
            $this->assertSame([config('session.cookie')], $names, $address);
        }
    }

    public function test_the_saved_pages_carry_no_inline_script_and_the_csp_is_unchanged(): void
    {
        foreach (['/saved', '/database', '/database/scholz-2022'] as $address) {
            $response = $this->get($address);
            $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)/i', $response->getContent(), $address);
            $this->assertDoesNotMatchRegularExpression('/\son[a-z]+="/i', $response->getContent(), $address);
            $this->assertStringContainsString("script-src 'self';", (string) $response->headers->get('Content-Security-Policy'));
        }
        $this->assertSame(
            (string) $this->get('/')->headers->get('Content-Security-Policy'),
            (string) $this->get('/saved')->headers->get('Content-Security-Policy')
        );
    }

    /** What the browser sends for one search: [key => address parameters as text]. @param array<string, string> $params */
    private function entry(array $params): array
    {
        return [SavedSearches::hash($params) => http_build_query($params)];
    }

    private function searchRows(?User $user = null): int
    {
        return DB::table('saved_searches')->where('user_id', ($user ?? $this->member)->id)->count();
    }

    public function test_guest_search_control_carries_key_label_and_params(): void
    {
        $key = SavedSearches::hash(['q' => 'stress', 'type' => 'article']);

        $this->get('/database?q=stress&type=article&new=1&sort=old')->assertOk()
            ->assertSee('Sign in to save this search')
            ->assertSee('data-search-guest', false)
            ->assertSee('data-browser-search', false)
            ->assertSee('data-key="'.$key.'"', false)
            ->assertSee('data-label="“stress” · Journal articles"', false)
            ->assertSee('data-params="{&quot;q&quot;:&quot;stress&quot;,&quot;type&quot;:&quot;article&quot;}"', false);
        $this->get('/database')->assertDontSee('data-browser-search', false)->assertDontSee('Sign in to save this search');
        $this->get('/database?sort=old')->assertDontSee('data-browser-search', false);
        $this->actingAs($this->member)->get('/database?q=stress')->assertDontSee('data-browser-search', false)->assertDontSee('data-search-guest', false);
        $this->actingAs(User::factory()->unapproved()->create())->get('/database?q=stress')
            ->assertDontSee('data-browser-search', false)->assertDontSee('Save this search');
    }

    public function test_guest_search_data_is_escaped(): void
    {
        $html = $this->get('/database?'.http_build_query(['q' => '"><script>alert(1)</script>']))->assertOk()->getContent();

        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringContainsString('data-label="“&quot;&gt;&lt;script&gt;alert(1)', $html);
    }

    public function test_the_guest_saved_page_has_the_hidden_searches_section_and_template(): void
    {
        $html = $this->get('/saved')->assertOk()
            ->assertSee('Saved searches (<span data-browser-search-count>0</span>)', false)
            ->assertSee('No saved search yet.')
            ->assertSee('Sign in to get an e-mail when new entries match.')
            ->assertSee('data-run-base="'.route('database.index').'"', false)
            ->assertSee('data-feed-base="'.route('feed.database').'"', false)
            ->assertSee('data-aria="Remove the search :label from my library"', false)
            ->assertSee('Follow with a feed')
            ->getContent();

        $this->assertMatchesRegularExpression('/<section[^>]*data-browser-searches[^>]*\shidden/', $html);
        $this->assertStringContainsString('data-search-saved="Search saved in your library. It is kept in this browser. Sign in to keep it in your account."', $html);
        $this->get('/saved')->assertDontSee('action="'.route('saved.searches.store').'"', false);
    }

    public function test_move_saves_searches_from_the_browser(): void
    {
        $response = $this->actingAs($this->member)->post('/saved/move', [
            'searches' => $this->entry(['q' => 'stress', 'type' => 'article']) + $this->entry(['author' => 'Scholz']),
        ]);

        $this->assertSame(2, $this->searchRows());
        $this->assertSame(['q' => 'stress', 'type' => 'article'], SavedSearch::where('params_hash', SavedSearches::hash(['q' => 'stress', 'type' => 'article']))->firstOrFail()->params);
        $response->assertSessionHas('status', 'Your 2 saved items are now in your account.');
        $response->assertSessionHas('browser_forget', ['slugs' => [], 'searches' => [...array_keys($this->entry(['q' => 'stress', 'type' => 'article'])), ...array_keys($this->entry(['author' => 'Scholz']))]]);
    }

    public function test_move_with_only_searches_is_accepted_and_with_both_counts_both(): void
    {
        $this->actingAs($this->member)->from('/saved')->post('/saved/move', ['searches' => $this->entry(['q' => 'stress'])])
            ->assertRedirect(route('saved').'#publications')->assertSessionHasNoErrors()->assertSessionHas('status', 'Your saved item is now in your account.');

        $this->actingAs($this->member)->post('/saved/move', ['slugs' => ['scholz-2022'], 'searches' => $this->entry(['q' => 'other'])])
            ->assertSessionHas('status', 'Your 2 saved items are now in your account.');
        $this->assertSame(1, $this->rows());
        $this->assertSame(2, $this->searchRows());
    }

    public function test_move_refuses_a_list_with_nothing_in_it(): void
    {
        $this->actingAs($this->member)->from('/saved')->post('/saved/move', ['searches' => []])->assertSessionHasErrors();
        $this->actingAs($this->member)->from('/saved')->post('/saved/move', ['searches' => 'x'])->assertSessionHasErrors();
    }

    public function test_move_drops_bad_keys_and_empty_searches(): void
    {
        $good = $this->entry(['q' => 'stress']);
        $empty = [str_repeat('a', 64) => 'sort=old&new=1&more=3'];
        $junk = [str_repeat('A', 64) => 'q=x', 'not-a-hash' => 'q=y', str_repeat('b', 63) => 'q=z'];

        $response = $this->actingAs($this->member)->post('/saved/move', ['searches' => $good + $empty + $junk]);

        $this->assertSame(1, $this->searchRows());
        // Nothing is refused for lack of room, so everything that was sent goes. A key that is no key is dropped by the script itself.
        $response->assertSessionHas('browser_forget', ['slugs' => [], 'searches' => [...array_keys($good), ...array_keys($empty)]]);
        $response->assertSessionHas('status', 'Your saved item is now in your account.');
    }

    public function test_move_cleans_what_it_stores(): void
    {
        $key = str_repeat('c', 64);
        $this->actingAs($this->member)->post('/saved/move', ['searches' => [$key => 'q=stress&new=1&sort=old&topic=Nope&evil=1&type=book']]);

        $this->assertSame(['q' => 'stress', 'type' => 'book'], SavedSearch::firstOrFail()->params);
    }

    public function test_move_accepts_long_searches_in_other_scripts(): void
    {
        $params = ['q' => str_repeat('Ж', 200), 'author' => str_repeat('ü', 80)];

        $this->actingAs($this->member)->post('/saved/move', ['searches' => $this->entry($params)])->assertSessionHasNoErrors();

        $this->assertSame($params, SavedSearch::firstOrFail()->params);
    }

    public function test_move_twice_keeps_one_row_per_search(): void
    {
        $body = ['searches' => $this->entry(['q' => 'stress']) + $this->entry(['q' => 'other'])];

        $this->actingAs($this->member)->post('/saved/move', $body);
        $second = $this->actingAs($this->member)->post('/saved/move', $body);

        $this->assertSame(2, $this->searchRows());
        $second->assertSessionHas('browser_forget', ['slugs' => [], 'searches' => array_keys($body['searches'])]);
    }

    public function test_move_keeps_one_row_for_the_same_search_under_two_keys(): void
    {
        $this->actingAs($this->member)->post('/saved/move', ['searches' => [str_repeat('1', 64) => 'q=stress&type=book', str_repeat('2', 64) => 'type=book&q=stress']]);

        $this->assertSame(1, $this->searchRows());
    }

    public function test_move_keeps_existing_searches_and_gives_the_newest_the_highest_id(): void
    {
        app(SavedSearches::class)->add($this->member, PublicationQuery::fromArray(['q' => 'old one']));
        // The browser lists the newest first.
        $this->actingAs($this->member)->post('/saved/move', ['searches' => $this->entry(['q' => 'newest']) + $this->entry(['q' => 'older'])]);

        $this->assertSame(3, $this->searchRows());
        $ids = SavedSearch::pluck('id', 'params_hash');
        $this->assertGreaterThan($ids[SavedSearches::hash(['q' => 'older'])], $ids[SavedSearches::hash(['q' => 'newest'])]);
    }

    public function test_move_respects_the_limit_of_50_searches_and_keeps_the_rest_in_the_browser(): void
    {
        for ($i = 1; $i <= 49; $i++) {
            app(SavedSearches::class)->add($this->member, PublicationQuery::fromArray(['q' => 'word'.$i]));
        }
        $first = $this->entry(['q' => 'new one']);
        $second = $this->entry(['q' => 'new two']);
        $third = $this->entry(['q' => 'word1']);

        $response = $this->actingAs($this->member)->post('/saved/move', ['searches' => $first + $second + $third]);

        $this->assertSame(50, $this->searchRows());
        $this->assertDatabaseHas('saved_searches', ['params_hash' => array_key_first($first)]);
        $this->assertDatabaseMissing('saved_searches', ['params_hash' => array_key_first($second)]);
        $response->assertSessionHas('status', 'Your 2 saved items are now in your account. Your library is full at 50 searches. 1 stay in this browser.');
        $response->assertSessionHas('browser_forget', ['slugs' => [], 'searches' => [array_key_first($first), array_key_first($third)]]);
    }

    public function test_move_refuses_more_than_50_searches_and_saves_nothing(): void
    {
        $searches = [];
        for ($i = 1; $i <= 51; $i++) {
            $searches += $this->entry(['q' => 'word'.$i]);
        }

        $this->actingAs($this->member)->from('/saved')->followingRedirects()->post('/saved/move', ['searches' => $searches])
            ->assertSee('The list in this browser holds more than 50 searches. Nothing was moved.');
        // The refused words and slugs are never kept as old input in the session (it stays empty).
        $this->actingAs($this->member)->from('/saved')->post('/saved/move', ['searches' => $searches, 'slugs' => ['scholz-2022']])
            ->assertSessionHasErrors()->assertSessionHas('_old_input', []);
        $this->assertSame(0, $this->searchRows());
    }

    public function test_move_refuses_a_search_that_is_too_long_or_not_text(): void
    {
        $this->actingAs($this->member)->from('/saved')->post('/saved/move', ['searches' => [str_repeat('d', 64) => str_repeat('q', 4001)]])
            ->assertSessionHasErrors()->assertSessionHas('_old_input', []);
        $this->actingAs($this->member)->from('/saved')->post('/saved/move', ['searches' => [str_repeat('d', 64) => ['q' => 'x']]])
            ->assertSessionHasErrors()->assertSessionHas('_old_input', []);
        $this->assertSame(0, $this->searchRows());
    }

    public function test_move_skips_a_search_with_too_many_parameters(): void
    {
        $many = 'q=stress'.str_repeat('&x=1', 25);
        $good = $this->entry(['q' => 'fine']);

        $response = $this->actingAs($this->member)->post('/saved/move', ['searches' => [str_repeat('e', 64) => $many] + $good]);

        $response->assertRedirect(route('saved').'#publications');
        $this->assertSame(1, $this->searchRows());
        $this->assertDatabaseHas('saved_searches', ['params_hash' => array_key_first($good)]);
    }

    public function test_move_with_searches_sends_a_guest_to_sign_in_and_refuses_a_non_member(): void
    {
        $body = ['searches' => $this->entry(['q' => 'stress'])];

        $this->post('/saved/move', $body)->assertRedirect('/members/sign-in');
        $this->actingAs(User::factory()->unapproved()->create())->post('/saved/move', $body)->assertForbidden();
        $this->assertDatabaseCount('saved_searches', 0);
    }

    public function test_move_with_searches_writes_no_log_line(): void
    {
        Log::spy();

        $this->actingAs($this->member)->post('/saved/move', ['searches' => $this->entry(['q' => 'secret words'])]);

        foreach (['info', 'debug', 'notice', 'warning', 'error'] as $level) {
            Log::shouldNotHaveReceived($level);
        }
    }

    public function test_the_search_forget_list_is_escaped(): void
    {
        $html = $this->actingAs($this->member)->withSession(['browser_forget' => ['slugs' => [], 'searches' => ['a"><script>alert(1)</script>']]])->get('/saved')->getContent();

        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringContainsString('data-browser-forget="', $html);
    }

    public function test_the_script_keeps_its_search_promises(): void
    {
        $script = file_get_contents(public_path('js/ern.js'));

        foreach (['searches', 'HASH', 'URLSearchParams', 'SEARCH_LIMIT = 50'] as $needle) {
            $this->assertStringContainsString($needle, $script, $needle);
        }
    }

    public function test_the_script_keeps_its_promises(): void
    {
        $script = file_get_contents(public_path('js/ern.js'));

        // The one place that talks to the server is the General Assembly page block (R8-09): it reads a number from the
        // member's own session and sends nothing. Everything else must stay free of network calls.
        $start = strpos($script, '// General Assembly page (R8-09)');
        $end = strpos($script, '// End of the General Assembly page block.');
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);
        $this->assertGreaterThan($start, $end);
        $block = substr($script, $start, $end - $start);
        $this->assertLessThan(3000, strlen($block), 'the exception must stay small');
        $script = substr($script, 0, $start).substr($script, $end);

        // The second exception (R4-14): the plus button of the personal agenda posts the member's own form (the same address and
        // fields the page would post without scripts), asks for JSON and shows the answer as text. It reads and writes no storage.
        $agendaStart = strpos($script, '// Personal agenda (R4-14)');
        $agendaEnd = strpos($script, '// End of the personal agenda block.');
        $this->assertNotFalse($agendaStart);
        $this->assertNotFalse($agendaEnd);
        $this->assertGreaterThan($agendaStart, $agendaEnd);
        $agenda = substr($script, $agendaStart, $agendaEnd - $agendaStart);
        $this->assertLessThan(8000, strlen($agenda), 'the exception must stay small');
        $script = substr($script, 0, $agendaStart).substr($script, $agendaEnd);
        $this->assertSame(1, substr_count($agenda, 'fetch('));
        $this->assertStringContainsString('fetch(form.action, {', $agenda);
        $this->assertStringContainsString('body: new FormData(form)', $agenda);
        $this->assertStringContainsString("credentials: 'same-origin'", $agenda);
        $this->assertStringContainsString("headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }", $agenda);
        $this->assertStringContainsString('data-agenda-form', $agenda);
        $this->assertStringContainsString('form.submit()', $agenda);
        foreach (['localStorage', 'sessionStorage', 'document.cookie', 'sendBeacon', 'eval(', 'insertAdjacentHTML', 'innerHTML', 'WebSocket', 'EventSource'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $agenda, $forbidden);
        }

        $this->assertSame(1, substr_count($block, 'fetch('));
        $this->assertSame(1, substr_count($block, 'XMLHttpRequest'), 'the name appears once, in the header');
        $this->assertStringContainsString("headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }", $block);
        $this->assertStringContainsString('data-assembly-state', $block);
        foreach (['localStorage', 'sessionStorage', 'document.cookie', 'sendBeacon', 'method:', 'FormData', 'body:', 'eval(', 'insertAdjacentHTML', 'innerHTML', 'WebSocket', 'EventSource'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $block, $forbidden);
        }

        // The ballot reset (R8-13) sits outside the exempt block and touches only the ballot forms.
        $this->assertStringNotContainsString('data-ballot', $block);
        $this->assertStringContainsString('form[data-ballot] input[type="checkbox"]', $script);
        $this->assertStringContainsString('form[data-ballot] input[type="radio"]', $script);
        $this->assertStringContainsString('.checked = false', $script);
        $this->assertStringNotContainsString('.reset()', $script);
        $this->assertSame(1, substr_count($script, "querySelectorAll('form[data-ballot] "));

        $this->assertStringContainsString('ern.saved.v1', $script);
        foreach (['document.cookie', 'sessionStorage', 'fetch(', 'XMLHttpRequest', 'sendBeacon', 'eval(', 'insertAdjacentHTML'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $script, $forbidden);
        }
        // Stored text is never put through innerHTML: the one use is the existing Twitch block.
        $this->assertSame(1, substr_count($script, 'innerHTML'));
        $this->assertStringContainsString("player.innerHTML = ''", $script);
    }

    public function test_an_old_topic_search_moves_into_the_account_once(): void
    {
        $params = ['topic' => 'Business and management'];
        $send = ['searches' => [SavedSearches::hash($params) => http_build_query($params)]];

        $this->actingAs($this->member)->post('/saved/move', $send);
        $this->post('/saved/move', $send);

        $row = SavedSearch::sole();
        $this->assertSame([$params, '12e0d5c1c4031015c0396bdab4847f7b7d0ac9ebd90edfd60b3d43f10d1560fa'], [$row->params, $row->params_hash]);
    }

    public function test_a_guest_and_an_account_without_the_member_role_cannot_move_a_topic_search(): void
    {
        $send = ['searches' => [SavedSearches::hash(['topic' => 'mental-health']) => 'topic=mental-health']];

        $this->post('/saved/move', $send)->assertRedirect('/members/sign-in');
        $this->actingAs(User::factory()->unapproved()->create())->post('/saved/move', $send)->assertForbidden();
        $this->assertDatabaseCount('saved_searches', 0);
    }

    /** A value longer than the script allows makes it drop the saved search without a word. */
    public function test_the_script_accepts_every_topic_and_theme(): void
    {
        $this->assertSame(1, preg_match('/var PARAMS = \{([^}]+)\}/', (string) file_get_contents(public_path('js/ern.js')), $found));
        preg_match_all('/(\w+): (\d+)/', $found[1], $pairs);
        $limits = array_combine($pairs[1], array_map('intval', $pairs[2]));

        $this->assertGreaterThanOrEqual(max(array_map('strlen', [...Topics::keys(), ...array_keys(Topics::EARLIER)])), $limits['topic']);
        $this->assertGreaterThanOrEqual(max(array_map('strlen', Topics::themeKeys())), $limits['theme']);
        $all = PublicationQuery::fromArray(['q' => 'x', 'type' => 'book', 'topic' => 'mental-health', 'years' => 'y20', 'oa' => '1', 'author' => 'x', 'lang' => 'en', 'theme' => 'burnout', 'reviewed' => '1'])->toParams();
        $this->assertSame(array_keys($all), array_keys($limits));
    }
}
