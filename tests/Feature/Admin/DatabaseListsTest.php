<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\DatabaseLog;
use App\Models\Publication;
use App\Models\ReadingList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R2-09: reading lists in the Database tab. */
class DatabaseListsTest extends TestCase
{
    use RefreshDatabase;

    private ReadingList $list;

    private Publication $entry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->entry = Publication::factory()->create(['title' => 'Esports psychology and stress', 'authors' => 'Scholz, T.', 'year' => 2022]);
        $this->list = new ReadingList(['slug' => 'basics', 'name' => 'Basics', 'note' => 'A start.', 'order' => ReadingList::NEWEST_FIRST, 'position' => 10]);
        $this->list->forceFill(['status' => ReadingList::DRAFT])->save();
    }

    private function lead(): User
    {
        return User::factory()->withRoles(Role::DatabaseLead)->create();
    }

    /** @return array<string, array{string, string}> */
    public static function addresses(): array
    {
        return [
            'overview' => ['get', '/admin/database/lists'],
            'new' => ['get', '/admin/database/lists/new'],
            'store' => ['post', '/admin/database/lists'],
            'edit' => ['get', 'list'],
            'update' => ['put', 'list'],
            'add' => ['post', 'list/publications'],
            'remove' => ['delete', 'list/publications/entry'],
            'publish' => ['post', 'list/publish'],
            'draft' => ['post', 'list/draft'],
            'confirm delete' => ['get', 'list/delete'],
            'delete' => ['delete', 'list'],
        ];
    }

    private function resolve(string $url): string
    {
        if (str_starts_with($url, '/')) {
            return $url;
        }

        // "list..." stands for this list, "entry" for the publication.
        return '/admin/database/lists/'.$this->list->id.str_replace('entry', (string) $this->entry->id, substr($url, 4));
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        return ['name' => 'Changed', 'note' => 'Changed note.', 'order' => 'oldest_first', 'position' => '5', 'publication_id' => $this->entry->id];
    }

    #[DataProvider('addresses')]
    public function test_a_guest_is_sent_to_sign_in(string $method, string $url): void
    {
        $this->list->publications()->attach($this->entry->id);
        $this->{$method}($this->resolve($url), $this->payload())->assertRedirect('/members/sign-in');
        $this->assertSame('Basics', $this->list->fresh()->name);
        $this->assertSame(1, ReadingList::count());
        $this->assertDatabaseCount('reading_list_publication', 1);
        $this->assertDatabaseCount('database_log', 0);
    }

    #[DataProvider('addresses')]
    public function test_members_and_editors_are_refused(string $method, string $url): void
    {
        $this->list->publications()->attach($this->entry->id);
        foreach ([User::factory()->create(), User::factory()->withRoles(Role::Editor)->create()] as $user) {
            $this->actingAs($user)->{$method}($this->resolve($url), $this->payload())->assertForbidden();
        }
        $this->assertSame('Basics', $this->list->fresh()->name);
        $this->assertSame(ReadingList::DRAFT, $this->list->fresh()->status);
        $this->assertSame(1, ReadingList::count());
        $this->assertDatabaseCount('reading_list_publication', 1);
        $this->assertDatabaseCount('database_log', 0);
    }

    public function test_the_lead_creates_fills_publishes_and_unpublishes_a_list(): void
    {
        $lead = $this->lead();

        $this->actingAs($lead)->get('/admin/database/lists')->assertOk()->assertSee('Basics')->assertSee('Draft')->assertSee('New list');
        $this->actingAs($lead)->post('/admin/database/lists', ['name' => 'Esports and health', 'note' => 'On the health of players.', 'order' => 'oldest_first', 'position' => ''])
            ->assertSessionHas('status', 'The list is saved as a draft. Now choose its publications.');
        $list = ReadingList::where('slug', 'esports-and-health')->sole();
        $this->assertSame(ReadingList::DRAFT, $list->status);
        $this->assertSame(20, $list->position);

        $this->actingAs($lead)->get('/admin/database/lists/'.$list->id.'?q=stress')->assertSee('Esports psychology and stress')->assertSee('>Add<', false);
        $this->actingAs($lead)->post('/admin/database/lists/'.$list->id.'/publications', ['publication_id' => $this->entry->id])->assertSessionHas('status', 'Added to the list.');
        $this->actingAs($lead)->get('/admin/database/lists/'.$list->id.'?q=stress')->assertSee('Publications in the list (1)')->assertSee('No published entry found, or all matches are in the list already.');

        $this->get('/database/lists/esports-and-health')->assertNotFound();
        $this->actingAs($lead)->post('/admin/database/lists/'.$list->id.'/publish')->assertSessionHas('status', 'Published. Everyone can read the list now.');
        auth()->logout();
        $this->get('/database/lists/esports-and-health')->assertOk()->assertSee('Esports psychology and stress');

        $this->actingAs($lead)->post('/admin/database/lists/'.$list->id.'/draft');
        auth()->logout();
        $this->get('/database/lists/esports-and-health')->assertNotFound();

        $this->assertSame(['list '.$list->id.' created', 'list '.$list->id.' added '.$this->entry->id, 'list '.$list->id.' published', 'list '.$list->id.' back to draft'],
            DatabaseLog::where('action', DatabaseLog::LIST_CHANGED)->orderBy('id')->pluck('detail')->all());
        $this->assertSame([$lead->id], DatabaseLog::distinct()->pluck('actor_id')->all());
    }

    public function test_the_lead_edits_and_removes(): void
    {
        $lead = $this->lead();
        $this->list->publications()->attach($this->entry->id);

        $this->actingAs($lead)->put('/admin/database/lists/'.$this->list->id, ['name' => 'Basics, revised', 'note' => 'A better start.', 'order' => 'oldest_first', 'position' => '30'])
            ->assertSessionHas('status', 'Saved.');
        $list = $this->list->fresh();
        $this->assertSame(['Basics, revised', 'A better start.', 'oldest_first', 30, 'basics'], [$list->name, $list->note, $list->order, $list->position, $list->slug]);

        $this->actingAs($lead)->delete('/admin/database/lists/'.$this->list->id.'/publications/'.$this->entry->id)->assertSessionHas('status', 'Removed from the list.');
        $this->assertDatabaseCount('reading_list_publication', 0);
        $this->assertTrue($this->entry->fresh()->exists);
    }

    public function test_search_wildcards_are_plain_letters_and_adding_twice_changes_nothing(): void
    {
        Publication::factory()->create(['title' => 'A 50% study']);
        $lead = $this->lead();

        $this->actingAs($lead)->get('/admin/database/lists/'.$this->list->id.'?q=%25')->assertSee('A 50% study')->assertDontSee('Esports psychology and stress');

        $this->actingAs($lead)->post('/admin/database/lists/'.$this->list->id.'/publications', ['publication_id' => $this->entry->id]);
        $this->actingAs($lead)->post('/admin/database/lists/'.$this->list->id.'/publications', ['publication_id' => $this->entry->id])->assertSessionHas('status', 'It is in the list already.');
        $this->actingAs($lead)->delete('/admin/database/lists/'.$this->list->id.'/publications/'.$this->entry->id);
        $this->actingAs($lead)->delete('/admin/database/lists/'.$this->list->id.'/publications/'.$this->entry->id);
        $this->assertSame(2, DatabaseLog::count(), 'Only real changes are logged.');
    }

    public function test_hidden_entries_cannot_be_added(): void
    {
        $hidden = Publication::factory()->hidden()->create(['title' => 'Hidden stress study']);

        $this->actingAs($this->lead())->get('/admin/database/lists/'.$this->list->id.'?q=stress')->assertDontSee('Hidden stress study');
        $this->actingAs($this->lead())->post('/admin/database/lists/'.$this->list->id.'/publications', ['publication_id' => $hidden->id])->assertNotFound();
        $this->assertDatabaseCount('reading_list_publication', 0);
    }

    public function test_deleting_a_list_asks_first_and_keeps_its_publications(): void
    {
        $lead = $this->lead();
        $this->list->publications()->attach($this->entry->id);

        $this->actingAs($lead)->get('/admin/database/lists/'.$this->list->id.'/delete')->assertOk()
            ->assertSee('Delete the list "Basics"?', false)->assertSee('Its publications stay in the database.')->assertSee('Keep the list');
        $this->assertNotNull($this->list->fresh());

        $this->actingAs($lead)->delete('/admin/database/lists/'.$this->list->id)->assertRedirect('/admin/database/lists')
            ->assertSessionHas('status', 'The list "Basics" is deleted. Its publications stay in the database.');
        $this->assertNull($this->list->fresh());
        $this->assertDatabaseCount('reading_list_publication', 0);
        $this->assertSame(1, Publication::count());
        $this->assertSame('list '.$this->list->id.' deleted', DatabaseLog::latest('id')->value('detail'));
    }

    public function test_an_admin_manages_lists_too(): void
    {
        $this->actingAs(User::factory()->withRoles(Role::Admin)->create())->post('/admin/database/lists/'.$this->list->id.'/publish');

        $this->assertSame(ReadingList::PUBLISHED, $this->list->fresh()->status);
    }

    public function test_wrong_input_is_refused_and_tied_to_its_field(): void
    {
        $this->actingAs($this->lead())->from('/admin/database/lists/new')->followingRedirects()
            ->post('/admin/database/lists', ['name' => '', 'note' => '', 'order' => 'sideways', 'position' => 'x'])
            ->assertSee('id="f-name-err">Enter the name of the list.</span>', false)
            ->assertSee('id="f-note-err">Enter the line under the name.</span>', false)
            ->assertSee('id="f-order-err">Please choose one.</span>', false)
            ->assertSee('id="f-position-err">Enter a number from 0 to 9999, or leave it empty.</span>', false);
        $this->assertSame(1, ReadingList::count());
    }

    public function test_two_lists_with_the_same_name_get_different_addresses(): void
    {
        $lead = $this->lead();
        $this->actingAs($lead)->post('/admin/database/lists', ['name' => 'Basics', 'note' => 'Again.', 'order' => 'newest_first']);

        $this->assertSame(['basics', 'basics-2'], ReadingList::orderBy('id')->pluck('slug')->all());
    }
}
