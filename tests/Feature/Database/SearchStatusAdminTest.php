<?php

namespace Tests\Feature\Database;

use App\Database\SearchStatus;
use App\Enums\Role;
use App\Models\Publication;
use App\Models\PublicationCandidate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R2-16: the status card in the Database tab, the attention line, and that no candidate is public. */
class SearchStatusAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.sources' => ['contact_email' => 'ern-test@example.test', 'openalex_key' => null, 'ncbi_key' => null]]);
    }

    private function lead(): User
    {
        return User::factory()->withRoles(Role::DatabaseLead)->create();
    }

    public function test_database_lead_sees_the_status_per_source(): void
    {
        SearchStatus::put('crossref', 'last_success', '2026-12-08T04:10:05+00:00');
        SearchStatus::put('crossref', 'last_found', '4');
        SearchStatus::put('openalex', 'last_error', 'OpenAlex did not answer in time.');

        $this->actingAs($this->lead())->get('/admin/database/entries')->assertOk()
            ->assertSee('Search for new articles')
            ->assertSee('Every night at 04:10 UTC, Crossref, OpenAlex and PubMed are searched for new esports articles.')
            ->assertSee('Crossref')->assertSee('OpenAlex')->assertSee('PubMed')
            ->assertSee('8 December 2026, 04:10 UTC')
            ->assertSee('Never')->assertSee('Nothing yet')
            ->assertSee('OpenAlex did not answer in time.')
            ->assertDontSee('The search is off until');
    }

    public function test_admin_sees_the_status(): void
    {
        $this->actingAs(User::factory()->withRoles(Role::Admin)->create())->get('/admin/database/entries')
            ->assertOk()->assertSee('Search for new articles');
    }

    public function test_member_is_refused_with_403(): void
    {
        $this->actingAs(User::factory()->withRoles(Role::Member)->create())->get('/admin/database/entries')->assertForbidden();
    }

    public function test_editor_is_refused_with_403(): void
    {
        $this->actingAs(User::factory()->withRoles(Role::Editor)->create())->get('/admin/database/entries')->assertForbidden();
    }

    public function test_guest_is_sent_to_sign_in(): void
    {
        $this->get('/admin/database/entries')->assertRedirect(route('login'));
    }

    public function test_status_says_off_without_contact_address(): void
    {
        config(['services.sources.contact_email' => null]);

        $this->actingAs($this->lead())->get('/admin/database/entries')
            ->assertSee('The search is off until the contact address for the public sources is set in the server');
    }

    public function test_attention_line_appears_after_three_failing_days(): void
    {
        SearchStatus::put('pubmed', 'failures', '3');

        $this->actingAs($this->lead())->get('/admin')->assertOk()
            ->assertSee('The search for new articles has failed for 3 days')->assertSee('Open the queue');
        $this->actingAs(User::factory()->withRoles(Role::Admin)->create())->get('/admin')
            ->assertSee('The search for new articles has failed for 3 days');
    }

    public function test_no_attention_line_after_two_failing_days(): void
    {
        SearchStatus::put('pubmed', 'failures', '2');

        $this->actingAs($this->lead())->get('/admin')->assertOk()->assertDontSee('search for new articles');
    }

    public function test_attention_line_not_shown_to_an_editor(): void
    {
        SearchStatus::put('crossref', 'failures', '5');

        $this->actingAs(User::factory()->withRoles(Role::Editor)->create())->get('/admin')->assertOk()
            ->assertDontSee('search for new articles');
    }

    public function test_status_text_is_escaped(): void
    {
        SearchStatus::put('crossref', 'last_error', '<b>bold</b> & <script>x</script>');

        $this->actingAs($this->lead())->get('/admin/database/entries')
            ->assertSee('&lt;b&gt;bold&lt;/b&gt;', false)->assertDontSee('<script>x', false);
    }

    public function test_no_candidate_is_ever_public(): void
    {
        $candidate = new PublicationCandidate;
        $candidate->forceFill([
            'source' => 'crossref', 'source_id' => 'secret-1', 'doi' => '10.5555/zzqx.1', 'type' => 'article',
            'title' => 'Zzqxunique esports candidate (example)', 'authors' => 'Invented, A.', 'year' => 2026, 'venue' => 'Journal (example)',
            'status' => PublicationCandidate::NEW,
        ])->save();
        $published = new PublicationCandidate;
        $published->forceFill([
            'source' => 'crossref', 'source_id' => 'secret-2', 'type' => 'article', 'title' => 'Zzqxunique decided candidate (example)',
            'authors' => 'Invented, A.', 'year' => 2026, 'venue' => 'Journal (example)', 'status' => PublicationCandidate::PUBLISHED,
        ])->save();
        Publication::factory()->create(['slug' => 'real-2026', 'title' => 'A real entry about esports']);

        $this->get('/database?q=Zzqxunique')->assertOk()->assertSee('Nothing found')->assertDontSee('candidate (example)')->assertDontSee('zzqx');
        $this->get('/feed/database.xml')->assertOk()->assertDontSee('candidate (example)')->assertDontSee('zzqx');
        $this->get('/feed/database.xml?q=Zzqxunique')->assertDontSee('candidate (example)')->assertDontSee('zzqx');
        $this->get('/database/zzqx-1')->assertNotFound();
        $this->get('/database/invented-2026')->assertNotFound();
        $this->get('/database')->assertOk()->assertDontSee('candidate (example)');
    }
}
