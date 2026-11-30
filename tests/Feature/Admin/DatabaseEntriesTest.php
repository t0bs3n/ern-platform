<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\DatabaseLog;
use App\Models\Publication;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R2-08: the Database tab, entries. */
class DatabaseEntriesTest extends TestCase
{
    use RefreshDatabase;

    private Publication $entry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->entry = Publication::factory()->create([
            'title' => 'Esports psychology and stress', 'authors' => 'Scholz, T. M.', 'year' => 2022, 'type' => 'article',
            'venue' => 'Journal of Invented Studies, 3(1)', 'doi' => '10.9999/stress', 'topic' => 'Psychology', 'checked_at' => null,
        ]);
    }

    /** @return array<string, mixed> */
    private function form(array $override = []): array
    {
        return $override + [
            'type' => 'article', 'title' => 'Esports psychology and stress, corrected', 'authors' => 'Scholz, T. M., & Brandt, L.',
            'year' => '2022', 'venue' => 'Journal of Invented Studies, 3(1)', 'doi' => 'https://doi.org/10.9999/STRESS',
            'url' => '', 'language' => 'en', 'topic' => 'Psychology', 'open_access' => '1', 'summary' => 'Stress among players.',
        ];
    }

    private function lead(): User
    {
        return User::factory()->withRoles(Role::DatabaseLead)->create();
    }

    /** @return array<string, array{string, string}> */
    public static function addresses(): array
    {
        return [
            'tab' => ['get', '/admin/database'],
            'entries' => ['get', '/admin/database/entries'],
            'edit' => ['get', 'edit'],
            'save' => ['put', 'edit'],
            'hide' => ['post', 'hide'],
            'show' => ['post', 'show'],
        ];
    }

    private function resolve(string $url): string
    {
        return match ($url) {
            'edit' => '/admin/database/entries/'.$this->entry->id,
            'hide' => '/admin/database/entries/'.$this->entry->id.'/hide',
            'show' => '/admin/database/entries/'.$this->entry->id.'/show',
            default => $url,
        };
    }

    #[DataProvider('addresses')]
    public function test_a_guest_is_sent_to_sign_in(string $method, string $url): void
    {
        $this->{$method}($this->resolve($url), $method === 'put' ? $this->form() : [])->assertRedirect('/members/sign-in');
        $this->assertSame(Publication::PUBLISHED, $this->entry->fresh()->status);
        $this->assertDatabaseCount('database_log', 0);
    }

    #[DataProvider('addresses')]
    public function test_members_editors_reviewers_and_unapproved_leads_are_refused(string $method, string $url): void
    {
        $users = [
            User::factory()->create(),
            User::factory()->withRoles(Role::Editor)->create(),
            User::factory()->withRoles(Role::Reviewer)->create(),
            User::factory()->withRoles(Role::DatabaseLead)->create(['approved_at' => null]),
        ];
        foreach ($users as $user) {
            $this->actingAs($user)->{$method}($this->resolve($url), $method === 'put' ? $this->form() : [])->assertForbidden();
        }

        $this->assertSame('Esports psychology and stress', $this->entry->fresh()->title);
        $this->assertSame(Publication::PUBLISHED, $this->entry->fresh()->status);
        $this->assertDatabaseCount('database_log', 0);
    }

    public function test_the_tab_leads_to_the_entries_and_lists_hidden_ones_too(): void
    {
        $this->entry->forceFill(['status' => Publication::HIDDEN])->save();
        $lead = $this->lead();

        $this->actingAs($lead)->get('/admin')->assertSee('href="'.route('admin.database.entries').'"', false);
        $this->actingAs($lead)->get('/admin/database')->assertRedirect('/admin/database/entries');
        $this->actingAs($lead)->get('/admin/database/entries')->assertOk()
            ->assertSee('Entries')->assertSee('Esports psychology and stress')->assertSee('Hidden');
        $this->actingAs($lead)->get('/admin/database/entries?q=stress&status=hidden')->assertSee('1 entry');
        $this->actingAs($lead)->get('/admin/database/entries?q=nothing')->assertSee('No entry matches.');
        $this->actingAs($lead)->get('/admin/database/entries?q=10.9999')->assertSee('Esports psychology and stress');
        $this->actingAs($lead)->get('/admin/database/entries?q=Scholz')->assertSee('Esports psychology and stress');
        // "z-2022" appears only in the address (scholz-2022), in no other field.
        $this->actingAs($lead)->get('/admin/database/entries?q=z-2022')->assertSee('Esports psychology and stress');
        $this->actingAs($lead)->get('/admin/database/entries?status=published')->assertSee('0 entries');
    }

    public function test_the_list_is_split_into_pages_of_30(): void
    {
        Publication::factory()->count(35)->create();

        $this->actingAs($this->lead())->get('/admin/database/entries')->assertSee('36 entries')->assertSee('rel="next"', false);
        $this->assertSame(6, substr_count((string) $this->actingAs($this->lead())->get('/admin/database/entries?page=2')->getContent(), 'class="x-item x-slim"'));
    }

    public function test_a_database_lead_and_an_admin_correct_an_entry(): void
    {
        foreach ([$this->lead(), User::factory()->withRoles(Role::Admin)->create()] as $i => $user) {
            $this->actingAs($user)->get('/admin/database/entries/'.$this->entry->id)->assertOk()->assertSee('Edit entry');
            $this->actingAs($user)->put('/admin/database/entries/'.$this->entry->id, $this->form(['summary' => 'Version '.$i]))
                ->assertRedirect('/admin/database/entries/'.$this->entry->id)->assertSessionHas('status', 'Saved.');
        }

        $entry = $this->entry->fresh();
        $this->assertSame('Esports psychology and stress, corrected', $entry->title);
        $this->assertSame('10.9999/stress', $entry->doi);
        $this->assertTrue($entry->open_access);
        $this->assertSame('Version 1', $entry->summary);
        $this->assertNotNull($entry->checked_at);
        $this->assertSame('scholz-2022', $entry->slug, 'The address never changes.');
        $this->assertSame(2, DatabaseLog::where('action', DatabaseLog::EDITED)->where('publication_id', $entry->id)->count());
    }

    public function test_an_admin_hides_and_shows_too(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create();

        $this->actingAs($admin)->post('/admin/database/entries/'.$this->entry->id.'/hide');
        $this->assertSame(Publication::HIDDEN, $this->entry->fresh()->status);
        $this->actingAs($admin)->post('/admin/database/entries/'.$this->entry->id.'/show');
        $this->assertSame(Publication::PUBLISHED, $this->entry->fresh()->status);
    }

    public function test_hiding_and_showing_again(): void
    {
        $lead = $this->lead();
        $this->get('/database')->assertSee('Esports psychology and stress');

        $this->actingAs($lead)->post('/admin/database/entries/'.$this->entry->id.'/hide')->assertSessionHas('status', 'Hidden from the database.');
        $this->assertSame(Publication::HIDDEN, $this->entry->fresh()->status);
        $this->get('/database')->assertDontSee('Esports psychology and stress');
        $this->get('/database/scholz-2022')->assertNotFound();

        $this->actingAs($lead)->post('/admin/database/entries/'.$this->entry->id.'/hide')->assertSessionHas('status', 'Nothing changed: the entry was already hidden.');

        $this->actingAs($lead)->post('/admin/database/entries/'.$this->entry->id.'/show')->assertSessionHas('status', 'Shown in the database again.');
        $this->assertSame(Publication::PUBLISHED, $this->entry->fresh()->status);
        $this->get('/database/scholz-2022')->assertOk();

        $this->assertSame([DatabaseLog::HIDDEN, DatabaseLog::SHOWN], DatabaseLog::orderBy('id')->pluck('action')->all());
        $this->assertSame([$lead->id], DatabaseLog::distinct()->pluck('actor_id')->all());
    }

    public function test_wrong_input_is_refused_and_tied_to_its_field(): void
    {
        $other = Publication::factory()->create(['doi' => '10.9999/taken']);
        $lead = $this->lead();
        $cases = [
            'title' => [['title' => ''], 'Enter the title.'],
            'authors' => [['authors' => ''], 'Enter the authors, as in the citation: Surname, A., & Surname, B.'],
            'year' => [['year' => '1949'], 'Enter a year from 1950 to '.(now()->year + 1).'.'],
            'doi' => [['doi' => 'not-a-doi'], 'Enter the DOI as it starts with 10., for example 10.1186/s40798-026-01134-6.'],
            'url' => [['url' => 'http://example.org/paper'], 'Enter an address that starts with https://.'],
            'venue' => [['venue' => ''], 'Enter the journal, publisher or book.'],
            'type' => [['type' => 'video'], 'Please choose one.'],
            'language' => [['language' => 'xx'], 'Please choose one.'],
            'topic' => [['topic' => 'Cooking'], 'Please choose one.'],
            'summary' => [['summary' => str_repeat('x', 1501)], 'Keep the summary to 1,500 characters.'],
        ];

        foreach ($cases as $field => [$input, $message]) {
            $this->actingAs($lead)->from('/admin/database/entries/'.$this->entry->id)->followingRedirects()
                ->put('/admin/database/entries/'.$this->entry->id, $this->form($input))
                ->assertSee('aria-invalid="true"', false)
                ->assertSee('id="f-'.$field.'-err">'.e($message).'</span>', false);
        }

        $this->actingAs($lead)->put('/admin/database/entries/'.$this->entry->id, $this->form(['doi' => '10.9999/TAKEN']))->assertSessionHasErrors(['doi' => 'Another entry has this DOI already.']);
        $this->actingAs($lead)->put('/admin/database/entries/'.$this->entry->id, $this->form(['url' => 'javascript:alert(1)']))->assertSessionHasErrors('url');
        $this->actingAs($lead)->put('/admin/database/entries/'.$this->entry->id, $this->form(['year' => (string) (now()->year + 2)]))->assertSessionHasErrors('year');
        $this->actingAs($lead)->from('/admin/database/entries/'.$this->entry->id)->followingRedirects()
            ->put('/admin/database/entries/'.$this->entry->id, $this->form(['type' => ['x'], 'language' => ['y']]))->assertOk();
        $this->assertSame('Esports psychology and stress', $this->entry->fresh()->title);
        $this->assertDatabaseCount('database_log', 0);
    }

    public function test_a_merged_entry_cannot_be_edited(): void
    {
        $kept = Publication::factory()->create();
        $this->entry->forceFill(['status' => Publication::MERGED, 'merged_into_id' => $kept->id])->save();
        $lead = $this->lead();

        $this->actingAs($lead)->get('/admin/database/entries/'.$this->entry->id)->assertSee('It cannot be edited.')->assertDontSee('method="POST" novalidate', false);
        $this->actingAs($lead)->put('/admin/database/entries/'.$this->entry->id, $this->form())->assertNotFound();
        $this->actingAs($lead)->post('/admin/database/entries/'.$this->entry->id.'/show')->assertNotFound();
        $this->actingAs($lead)->post('/admin/database/entries/'.$this->entry->id.'/hide')->assertNotFound();
        $this->assertSame(Publication::MERGED, $this->entry->fresh()->status);
    }

    public function test_the_log_holds_ids_and_words_only(): void
    {
        $lead = $this->lead();
        $this->actingAs($lead)->put('/admin/database/entries/'.$this->entry->id, $this->form());

        $row = DatabaseLog::sole();
        $this->assertSame([$lead->id, 'edited', $this->entry->id, null], [$row->actor_id, $row->action, $row->publication_id, $row->detail]);
    }
}
