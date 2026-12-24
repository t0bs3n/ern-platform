<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\DatabaseLog;
use App\Models\Publication;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/** R2-19: add a publication by DOI or by hand. No test reaches the internet. */
class DatabaseAddTest extends TestCase
{
    use RefreshDatabase;

    private User $lead;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        config(['services.sources' => ['contact_email' => 'ern-test@example.test', 'openalex_key' => null, 'ncbi_key' => null]]);
        $this->lead = User::factory()->withRoles(Role::DatabaseLead)->create();
    }

    private function fakeCrossref(): void
    {
        Http::fake(['api.crossref.org/works/*' => json_decode((string) file_get_contents(base_path('tests/fixtures/sources/crossref-work.json')), true)]);
    }

    /** @return array<string, mixed> */
    private function form(array $changes = []): array
    {
        return $changes + [
            'type' => 'article', 'title' => 'Toxicity in team chat', 'authors' => 'Lindqvist, S., & Haddad, O.', 'year' => 2026,
            'venue' => 'Example Games Review, 4, 10-25', 'doi' => '10.5555/example.2026.010', 'url' => '', 'language' => 'en', 'summary' => '',
        ];
    }

    public function test_the_page_has_the_doi_field_and_the_empty_form(): void
    {
        $this->actingAs($this->lead)->get('/admin/database/entries')->assertSee('href="'.route('admin.database.create').'"', false);

        $this->actingAs($this->lead)->get('/admin/database/entries/new')->assertOk()
            ->assertSee('Add a publication')
            ->assertSee('Enter a DOI. The details are filled in.')
            ->assertSee('Fill in the details')
            ->assertSee('Add to the database')
            ->assertSee('<option value="en" selected', false);
    }

    public function test_a_fetched_doi_fills_the_form_and_is_saved_as_from_crossref(): void
    {
        $this->fakeCrossref();

        $this->actingAs($this->lead)->post('/admin/database/entries/new/fetch', ['fetch_doi' => 'https://doi.org/10.5555/EXAMPLE.2026.010'])
            ->assertRedirect(route('admin.database.create'));
        $this->actingAs($this->lead)->get('/admin/database/entries/new')->assertOk()
            ->assertSee('The details are filled in from Crossref. Check them, then add the entry.')
            ->assertSee('Check the details')
            ->assertSee('Toxicity in team chat')
            ->assertSee('Lindqvist, S., &amp; Haddad, O.', false)
            ->assertSee('value="Example Games Review, 4, 10-25"', false);

        // A first try with a mistake keeps the Crossref mark for the second try.
        $this->actingAs($this->lead)->post('/admin/database/entries', $this->form(['year' => '']))->assertSessionHasErrors('year');
        $this->actingAs($this->lead)->post('/admin/database/entries', $this->form())->assertRedirect();

        $entry = Publication::sole();
        $this->assertSame('crossref', $entry->source);
        $this->assertSame('10.5555/example.2026.010', $entry->source_id);
        $this->assertSame(Publication::PUBLISHED, $entry->status);
        $this->assertSame('lindqvist-2026', $entry->slug);
        $this->assertNotNull($entry->added_at);
        $this->assertNotNull($entry->checked_at);
        $this->assertSame(DatabaseLog::ADDED, DatabaseLog::sole()->action);
        $this->assertSame($this->lead->id, DatabaseLog::sole()->actor_id);
        $this->assertNull(session('database_fetched'));
        $this->get('/database/lindqvist-2026')->assertOk()->assertSee('Toxicity in team chat');
    }

    public function test_changing_the_doi_after_fetching_makes_it_an_entry_by_hand(): void
    {
        $this->fakeCrossref();
        $this->actingAs($this->lead)->post('/admin/database/entries/new/fetch', ['fetch_doi' => '10.5555/example.2026.010']);

        $this->actingAs($this->lead)->post('/admin/database/entries', $this->form(['doi' => '10.5555/other']))->assertRedirect();

        $this->assertSame('manual', Publication::sole()->source);
        $this->assertNull(Publication::sole()->source_id);
    }

    public function test_an_unknown_doi_opens_the_empty_form_with_a_message(): void
    {
        Http::fake(['api.crossref.org/*' => Http::response('Resource not found.', 404)]);

        $this->actingAs($this->lead)->followingRedirects()->post('/admin/database/entries/new/fetch', ['fetch_doi' => '10.5555/unknown'])
            ->assertOk()
            ->assertSee('The details could not be fetched. Enter them by hand.')
            ->assertSee('value="10.5555/unknown"', false)
            ->assertDontSee('Check the details');
        $this->assertDatabaseCount('publications', 0);
    }

    public function test_a_timeout_or_a_missing_contact_address_opens_the_empty_form(): void
    {
        Http::fake(['api.crossref.org/*' => Http::failedConnection()]);
        $this->actingAs($this->lead)->followingRedirects()->post('/admin/database/entries/new/fetch', ['fetch_doi' => '10.5555/slow'])
            ->assertSee('The details could not be fetched. Enter them by hand.');
        Http::assertSentCount(1);

        config(['services.sources.contact_email' => null]);
        $this->actingAs($this->lead)->followingRedirects()->post('/admin/database/entries/new/fetch', ['fetch_doi' => '10.5555/other'])
            ->assertSee('The details could not be fetched. Enter them by hand.');
        Http::assertSentCount(1);
    }

    public function test_an_empty_doi_asks_for_one(): void
    {
        Http::fake();

        $this->actingAs($this->lead)->post('/admin/database/entries/new/fetch', ['fetch_doi' => ' '])->assertSessionHasErrors('fetch_doi');
        $this->actingAs($this->lead)->post('/admin/database/entries/new/fetch', ['fetch_doi' => ['x']])->assertSessionHasErrors('fetch_doi');
        Http::assertNothingSent();
    }

    public function test_a_doi_already_in_the_database_links_to_that_entry(): void
    {
        $existing = Publication::factory()->create(['doi' => '10.5555/example.2026.010', 'title' => 'Already here']);
        Http::fake();

        $this->actingAs($this->lead)->followingRedirects()->post('/admin/database/entries/new/fetch', ['fetch_doi' => 'doi:10.5555/EXAMPLE.2026.010'])
            ->assertSee('This DOI is in the database already:')
            ->assertSee('href="'.route('admin.database.edit', $existing).'"', false);
        Http::assertNothingSent();

        $this->actingAs($this->lead)->post('/admin/database/entries', $this->form())->assertSessionHasErrors(['doi' => 'Another entry has this DOI already.']);
        $this->assertDatabaseCount('publications', 1);
    }

    public function test_an_entry_by_hand_without_doi(): void
    {
        $this->actingAs($this->lead)->post('/admin/database/entries', $this->form(['doi' => '', 'url' => 'https://report.example.test/esports', 'type' => 'report', 'authors' => 'Example Ministry (example)']))
            ->assertRedirect()->assertSessionHas('status', 'Added to the database.');

        $entry = Publication::sole();
        $this->assertSame('manual', $entry->source);
        $this->assertNull($entry->doi);
        $this->assertSame('https://report.example.test/esports', $entry->url);
    }

    public function test_the_form_is_validated_like_the_edit_form(): void
    {
        $this->actingAs($this->lead)->post('/admin/database/entries', $this->form(['title' => '', 'url' => 'javascript:alert(1)', 'year' => 1800]))
            ->assertSessionHasErrors(['title', 'url', 'year']);
        $this->assertDatabaseCount('publications', 0);
    }

    public function test_other_roles_and_guests_are_refused(): void
    {
        Http::fake();
        foreach ([Role::Member, Role::Editor, Role::Reviewer, Role::FinalEditor, Role::LectureTeam, Role::ConferenceTeam] as $role) {
            $user = User::factory()->withRoles($role)->create();
            $this->actingAs($user)->get('/admin/database/entries/new')->assertForbidden();
            $this->actingAs($user)->post('/admin/database/entries/new/fetch', ['fetch_doi' => '10.5555/x'])->assertForbidden();
            $this->actingAs($user)->post('/admin/database/entries', $this->form())->assertForbidden();
        }
        auth()->logout();

        $this->get('/admin/database/entries/new')->assertRedirect(route('login'));
        $this->post('/admin/database/entries/new/fetch', ['fetch_doi' => '10.5555/x'])->assertRedirect(route('login'));
        $this->post('/admin/database/entries', $this->form())->assertRedirect(route('login'));
        Http::assertNothingSent();
        $this->assertDatabaseCount('publications', 0);
    }

    public function test_an_admin_may_add_too(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create();

        $this->actingAs($admin)->get('/admin/database/entries/new')->assertOk();
        $this->actingAs($admin)->post('/admin/database/entries', $this->form())->assertRedirect();
        $this->assertDatabaseCount('publications', 1);
    }

    public function test_the_21st_fetch_in_a_minute_is_refused(): void
    {
        Http::fake(['api.crossref.org/*' => Http::response('', 404)]);

        for ($i = 1; $i <= 20; $i++) {
            $this->actingAs($this->lead)->post('/admin/database/entries/new/fetch', ['fetch_doi' => '10.5555/n'.$i])->assertRedirect();
        }
        $this->actingAs($this->lead)->post('/admin/database/entries/new/fetch', ['fetch_doi' => '10.5555/n21'])->assertStatus(429);
    }

    public function test_the_limits_have_their_own_counters(): void
    {
        Http::fake(['api.crossref.org/*' => Http::response('', 404)]);
        $this->lead->giveRole(Role::Member);
        $entry = Publication::factory()->create(['slug' => 'kept-2024']);

        // Saving publications in the member area has its own limit (60 a minute) ...
        for ($i = 1; $i <= 20; $i++) {
            $this->actingAs($this->lead)->post('/saved/publications/kept-2024');
        }
        // ... and so have fetching and adding: neither uses up the other.
        for ($i = 1; $i <= 15; $i++) {
            $this->actingAs($this->lead)->post('/admin/database/entries/new/fetch', ['fetch_doi' => '10.5555/n'.$i])->assertRedirect();
        }
        for ($i = 1; $i <= 15; $i++) {
            $this->actingAs($this->lead)->post('/admin/database/entries', $this->form(['doi' => '10.5555/add'.$i, 'title' => 'Entry '.$i]))->assertRedirect();
        }
        $this->assertSame(16, Publication::count());
        $this->assertSame(1, $this->lead->savedPublications()->whereKey($entry->id)->count());
    }

    /** Two people add works of the same surname and year at once: the address is made again, never "this DOI". */
    public function test_an_address_taken_at_the_same_moment_is_made_again(): void
    {
        $clash = fn (string $slug) => DB::table('publications')->insert([
            'slug' => $slug, 'type' => 'article', 'title' => 'Raced', 'authors' => 'Lindqvist, S.', 'year' => 2026, 'venue' => 'V', 'language' => 'en', 'status' => 'published', 'source' => 'manual',
        ]);
        $times = 1;
        // The entry gets its address first, then somebody else takes it.
        new Publication;
        Publication::creating(function (Publication $entry) use (&$times, $clash): void {
            if ($times-- > 0) {
                $clash($entry->slug);
            }
        });
        $lead = User::factory()->withRoles(Role::DatabaseLead)->create();

        $this->actingAs($lead)->post('/admin/database/entries', $this->form())->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('lindqvist-2026-b', Publication::where('title', 'Toxicity in team chat')->sole()->slug);

        // Three clashes in a row: nothing is saved, and the message does not speak of the DOI.
        $times = 3;
        $this->post('/admin/database/entries', $this->form(['title' => 'Another one', 'doi' => '']))
            ->assertSessionHasErrors(['title' => 'Not added, because somebody else added an entry at the same moment. Please try again.'])->assertSessionDoesntHaveErrors('doi');
        $this->assertSame(0, Publication::where('title', 'Another one')->count());
    }
}
