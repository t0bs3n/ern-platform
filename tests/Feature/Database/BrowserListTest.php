<?php

namespace Tests\Feature\Database;

use App\Database\SavedLibrary;
use App\Models\Publication;
use App\Models\ReadingList;
use App\Models\User;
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
            ->assertSessionHas('browser_forget', ['scholz-2022', 'berg-2021']);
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
            ->assertSessionHas('status', 'Your saved item is now in your account. 4 were no longer in the database and were left out.');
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
            ->assertSessionHas('status', 'Nothing was moved. 1 was no longer in the database and was left out.');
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
        $response->assertSessionHas('browser_forget', ['scholz-2022']);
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
        $html = $this->actingAs($this->member)->withSession(['browser_forget' => ['a"><script>alert(1)</script>']])->get('/saved')->getContent();

        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringContainsString('data-browser-forget="', $html);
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

        Log::shouldNotHaveReceived('info');
        Log::shouldNotHaveReceived('debug');
        Log::shouldNotHaveReceived('notice');
        Log::shouldNotHaveReceived('warning');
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

    public function test_the_script_keeps_its_promises(): void
    {
        $script = file_get_contents(public_path('js/ern.js'));

        $this->assertStringContainsString('ern.saved.v1', $script);
        foreach (['document.cookie', 'sessionStorage', 'fetch(', 'XMLHttpRequest', 'sendBeacon', 'eval(', 'insertAdjacentHTML'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $script, $forbidden);
        }
        // Stored text is never put through innerHTML: the one use is the existing Twitch block.
        $this->assertSame(1, substr_count($script, 'innerHTML'));
        $this->assertStringContainsString("player.innerHTML = ''", $script);
    }
}
