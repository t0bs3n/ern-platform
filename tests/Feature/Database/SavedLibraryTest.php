<?php

namespace Tests\Feature\Database;

use App\Database\MoveRows;
use App\Database\SavedLibrary;
use App\Models\Publication;
use App\Models\ReadingList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** R2-10: the saved library for members. */
class SavedLibraryTest extends TestCase
{
    use RefreshDatabase;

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

    public function test_a_member_saves_and_removes_and_returns_to_the_same_place(): void
    {
        $this->actingAs($this->member)->from('/database/scholz-2022')->post('/saved/publications/scholz-2022', ['at' => 'page'])
            ->assertRedirect(url('/database/scholz-2022').'#keep')->assertSessionHas('status', 'Saved to your library.');
        $this->assertSame(1, $this->rows());

        $this->actingAs($this->member)->from('/database?q=stress')->post('/saved/publications/scholz-2022', ['at' => 'row'])
            ->assertRedirect(url('/database?q=stress').'#pub-'.$this->entry->id);
        $this->assertSame(1, $this->rows(), 'Saving twice keeps one row.');

        $this->actingAs($this->member)->from('/saved')->delete('/saved/publications/scholz-2022', ['at' => 'saved'])
            ->assertRedirect(url('/saved').'#publications')->assertSessionHas('status', 'Removed from your library.');
        $this->assertSame(0, $this->rows());
    }

    public function test_a_foreign_or_missing_previous_address_leads_back_to_the_publication(): void
    {
        foreach (['https://evil.example/x', url('/').'.evil.com/x', url('/').'@evil.com/x'] as $referer) {
            $this->actingAs($this->member)->withHeader('referer', $referer)->post('/saved/publications/scholz-2022')
                ->assertRedirect(route('database.show', 'scholz-2022'));
        }
        $this->flushSession();
        $this->actingAs($this->member)->withHeaders(['referer' => ''])->delete('/saved/publications/scholz-2022')
            ->assertRedirect(route('database.show', 'scholz-2022'));
    }

    public function test_removing_never_tells_whether_a_hidden_entry_exists(): void
    {
        Publication::factory()->hidden()->create(['authors' => 'Secret, A.', 'year' => 2021]);

        $this->actingAs($this->member)->delete('/saved/publications/secret-2021')->assertNotFound();
        $this->actingAs($this->member)->delete('/saved/publications/never-existed-2021')->assertNotFound();
    }

    public function test_the_answer_is_shown_after_saving(): void
    {
        $this->actingAs($this->member)->from('/database/scholz-2022')->followingRedirects()->post('/saved/publications/scholz-2022', ['at' => 'page'])
            ->assertSee('Saved to your library.')
            ->assertDontSee('data-message', false);
    }

    public function test_the_buttons_show_whether_an_entry_is_saved(): void
    {
        $list = new ReadingList(['slug' => 'basics', 'name' => 'Basics', 'note' => 'N.', 'order' => 'newest_first']);
        $list->forceFill(['status' => ReadingList::PUBLISHED])->save();
        $list->publications()->attach($this->entry->id);

        $title = e($this->entry->title);
        $this->actingAs($this->member)->get('/database')->assertDontSee('aria-pressed', false)
            ->assertSee('Save<span class="x-vh"> '.$title.'</span></button>', false);
        $this->actingAs($this->member)->get('/database/scholz-2022')->assertSee('Save to my library');
        $this->actingAs($this->member)->post('/saved/publications/scholz-2022');
        $this->app->forgetScopedInstances();
        // Saved: the button says so, and tells screen readers that pressing it removes the entry.
        $this->actingAs($this->member)->get('/database')->assertSee('Saved<span class="x-vh">: remove from my library '.$title.'</span></button>', false);
        $this->actingAs($this->member)->get('/database/scholz-2022')->assertSee('Saved in my library<span class="x-vh">: remove from my library</span>', false);
        $this->actingAs($this->member)->get('/database/lists/basics')->assertSee(': remove from my library', false);
    }

    public function test_the_501st_save_is_refused(): void
    {
        foreach (range(1, SavedLibrary::LIMIT) as $i) {
            $id = DB::table('publications')->insertGetId(['slug' => 'many-'.$i, 'type' => 'article', 'title' => 'Entry '.$i, 'authors' => 'Many, A.', 'year' => 2020, 'venue' => 'V', 'source' => 'manual', 'status' => 'published']);
            DB::table('saved_publications')->insert(['user_id' => $this->member->id, 'publication_id' => $id, 'created_at' => now()]);
        }

        $this->actingAs($this->member)->post('/saved/publications/scholz-2022')
            ->assertSessionHas('status', 'Your library is full at 500 publications. Remove one to save another.');
        $this->assertSame(500, $this->rows());
    }

    public function test_hidden_and_merged_entries_cannot_be_saved_but_can_be_removed(): void
    {
        $this->actingAs($this->member)->post('/saved/publications/scholz-2022');
        $this->entry->forceFill(['status' => Publication::HIDDEN])->save();

        $this->actingAs($this->member)->post('/saved/publications/scholz-2022')->assertNotFound();
        $this->actingAs($this->member)->get('/saved')->assertDontSee('Esports psychology and stress')->assertSee('Publications (0)');
        $this->actingAs($this->member)->delete('/saved/publications/scholz-2022')->assertRedirect();
        $this->assertSame(0, $this->rows());
    }

    public function test_a_guest_is_sent_to_sign_in_and_nothing_is_stored(): void
    {
        $this->post('/saved/publications/scholz-2022')->assertRedirect('/members/sign-in');
        $this->delete('/saved/publications/scholz-2022')->assertRedirect('/members/sign-in');
        $this->assertDatabaseCount('saved_publications', 0);

        $this->get('/saved')->assertOk()->assertSee('Sign in to save')->assertDontSee('Kept in your account');
        $this->get('/database/scholz-2022')->assertSee('Sign in to save');
        $this->get('/database/lists')->assertSee('Open my saved library');
        $this->get('/database')->assertSee('data-save-guest', false)->assertDontSee('action="'.route('saved.store', 'scholz-2022').'"', false);
        $this->assertSame([config('session.cookie')], array_map(fn ($c) => $c->getName(), $this->get('/saved')->headers->getCookies()));
    }

    public function test_a_user_who_is_not_approved_is_refused(): void
    {
        $unapproved = User::factory()->unapproved()->create();

        $this->actingAs($unapproved)->post('/saved/publications/scholz-2022')->assertForbidden();
        $this->actingAs($unapproved)->delete('/saved/publications/scholz-2022')->assertForbidden();
        $this->actingAs($unapproved)->get('/saved')->assertForbidden();
        $this->assertDatabaseCount('saved_publications', 0);
    }

    public function test_a_member_sees_only_their_own_library(): void
    {
        $other = User::factory()->create();
        $this->actingAs($other)->post('/saved/publications/scholz-2022');

        $this->actingAs($this->member)->get('/saved')->assertOk()
            ->assertSee('Kept in your account')->assertSee('Publications (0)')->assertDontSee('Esports psychology and stress')
            ->assertSee('Nothing saved yet.')
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->actingAs($this->member)->delete('/saved/publications/scholz-2022');
        $this->assertSame(1, $this->rows($other), 'Removing touches only the own row.');
    }

    public function test_the_library_lists_its_publications_with_references(): void
    {
        $this->actingAs($this->member)->post('/saved/publications/scholz-2022');

        $this->actingAs($this->member)->get('/saved')
            ->assertSee('Publications (1)')
            ->assertSee('aria-label="Remove Esports psychology and stress from my library"', false)
            ->assertSee('Copy as references')
            ->assertSee('Scholz, T. (2022). Esports psychology and stress. V.');
    }

    public function test_the_header_the_overview_and_the_lists_show_the_count(): void
    {
        $this->actingAs($this->member)->post('/saved/publications/scholz-2022');
        $hidden = Publication::factory()->hidden()->create();
        DB::table('saved_publications')->insert(['user_id' => $this->member->id, 'publication_id' => $hidden->id, 'created_at' => now()]);
        $this->app->forgetScopedInstances();

        $this->actingAs($this->member)->get('/')->assertSee('<span class="x-count">1</span>', false)->assertSee('Saved library, 1 item');
        $this->actingAs($this->member)->get('/members')->assertSee('Items in my saved library')->assertSee('<b>1</b>', false);
        $this->actingAs($this->member)->get('/database/lists')->assertSee('1 saved');
        auth()->logout();
        $this->get('/')->assertDontSee('<span class="x-count">', false);
    }

    public function test_the_header_count_takes_one_query(): void
    {
        $this->actingAs($this->member)->post('/saved/publications/scholz-2022');
        DB::enableQueryLog();
        $this->actingAs($this->member)->get('/members');
        $counts = array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'saved_publications') && str_contains($q['query'], 'count'));

        $this->assertCount(1, $counts);
    }

    public function test_the_data_download_holds_the_saved_publications(): void
    {
        $this->actingAs($this->member)->post('/saved/publications/scholz-2022');

        $data = $this->actingAs($this->member)->get('/members/profile/data')->json('saved_publications');
        $this->assertSame('scholz-2022', $data[0]['slug']);
        $this->assertSame('Esports psychology and stress', $data[0]['title']);
        $this->assertNotNull($data[0]['saved_at']);
    }

    public function test_deleting_a_member_deletes_their_saved_rows(): void
    {
        $this->actingAs($this->member)->post('/saved/publications/scholz-2022');
        $this->member->delete();

        $this->assertDatabaseCount('saved_publications', 0);
    }

    public function test_a_merge_moves_saved_rows_without_duplicates(): void
    {
        $kept = Publication::factory()->create();
        $other = User::factory()->create();
        $library = app(SavedLibrary::class);
        $library->add($this->member, $this->entry);
        $library->add($this->member, $kept);
        $library->add($other, $this->entry);

        MoveRows::move('saved_publications', 'user_id', $this->entry->id, $kept->id);

        $this->assertSame(0, DB::table('saved_publications')->where('publication_id', $this->entry->id)->count());
        $this->assertSame(1, DB::table('saved_publications')->where('user_id', $this->member->id)->count());
        $this->assertSame(1, DB::table('saved_publications')->where('user_id', $other->id)->where('publication_id', $kept->id)->count());
    }

    public function test_saving_needs_the_csrf_token(): void
    {
        $this->app->instance('env', 'staging');

        $this->actingAs($this->member)->post('/saved/publications/scholz-2022')->assertStatus(419);
        $this->assertDatabaseCount('saved_publications', 0);
    }
}
