<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\DatabaseLog;
use App\Models\Publication;
use App\Models\PublicationReport;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R2-14: the problem reports in the Database tab, and their clean-up. */
class DatabaseReportsTest extends TestCase
{
    use RefreshDatabase;

    private Publication $entry;

    private PublicationReport $report;

    protected function setUp(): void
    {
        parent::setUp();
        $this->entry = Publication::factory()->create(['slug' => 'scholz-2022', 'title' => 'Esports psychology and stress']);
        $this->report = $this->note('The year is <b>2021</b>.');
    }

    private function note(string $text, ?Publication $publication = null): PublicationReport
    {
        $report = new PublicationReport;
        $report->forceFill(['publication_id' => ($publication ?? $this->entry)->id, 'note' => $text, 'status' => PublicationReport::OPEN])->save();

        return $report;
    }

    private function lead(): User
    {
        return User::factory()->withRoles(Role::DatabaseLead)->create();
    }

    public function test_the_database_lead_reads_the_open_notes_oldest_first(): void
    {
        $this->travel(1)->minutes();
        $this->note('A second note.');
        $closed = $this->note('Already done.');
        $closed->forceFill(['status' => PublicationReport::DONE, 'closed_at' => now()])->save();

        $this->actingAs($this->lead())->get('/admin/database/reports')->assertOk()
            ->assertSee('Problem reports')
            ->assertSee('aria-current="page">Reports</a>', false)
            ->assertSeeInOrder(['The year is &lt;b&gt;2021&lt;/b&gt;.', 'A second note.'], false)
            ->assertDontSee('<b>2021</b>', false)
            ->assertDontSee('Already done.')
            ->assertSee('href="'.route('admin.database.edit', $this->entry).'"', false)
            ->assertSee('Mark as done');
    }

    public function test_an_empty_list_says_so(): void
    {
        $this->report->delete();

        $this->actingAs($this->lead())->get('/admin/database/reports')->assertOk()->assertSee('No open problem reports.');
    }

    public function test_marking_as_done_closes_the_note_and_logs_without_the_text(): void
    {
        $lead = $this->lead();

        $this->actingAs($lead)->from('/admin/database/reports')->post('/admin/database/reports/'.$this->report->id.'/done')
            ->assertRedirect('/admin/database/reports')->assertSessionHas('status', 'Marked as done.');

        $this->report->refresh();
        $this->assertSame(PublicationReport::DONE, $this->report->status);
        $this->assertSame($lead->id, $this->report->closed_by);
        $this->assertNotNull($this->report->closed_at);

        $log = DatabaseLog::sole();
        $this->assertSame(DatabaseLog::REPORT_CLOSED, $log->action);
        $this->assertSame($this->entry->id, $log->publication_id);
        // Only this column can hold a word of a person. The ids are left out: one may hold the digits of the year.
        $this->assertStringNotContainsString('2021', (string) $log->detail);

        $this->actingAs($lead)->post('/admin/database/reports/'.$this->report->id.'/done')
            ->assertSessionHas('status', 'Nothing changed: the note was already done.');
        $this->assertSame(1, DatabaseLog::count());
    }

    public function test_an_admin_may_close_notes_too(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create();

        $this->actingAs($admin)->get('/admin/database/reports')->assertOk();
        $this->actingAs($admin)->post('/admin/database/reports/'.$this->report->id.'/done')->assertRedirect();
        $this->assertSame(PublicationReport::DONE, $this->report->refresh()->status);
    }

    public function test_other_roles_and_guests_are_refused(): void
    {
        foreach ([Role::Member, Role::Editor] as $role) {
            $user = User::factory()->withRoles($role)->create();
            $this->actingAs($user)->get('/admin/database/reports')->assertForbidden();
            $this->actingAs($user)->post('/admin/database/reports/'.$this->report->id.'/done')->assertForbidden();
        }
        auth()->logout();

        $this->get('/admin/database/reports')->assertRedirect(route('login'));
        $this->post('/admin/database/reports/'.$this->report->id.'/done')->assertRedirect(route('login'));
        $this->assertSame(PublicationReport::OPEN, $this->report->refresh()->status);
    }

    public function test_the_attention_line_counts_open_notes_for_the_database_lead_only(): void
    {
        $this->actingAs($this->lead())->get('/admin')->assertOk()
            ->assertSee('1 problem report waits')->assertSee('Read the notes');

        $this->note('Another one.');
        $this->actingAs(User::factory()->withRoles(Role::Admin)->create())->get('/admin')
            ->assertSee('2 problem reports wait');

        $this->actingAs(User::factory()->withRoles(Role::Editor)->create())->get('/admin')->assertOk()
            ->assertDontSee('problem report');
    }

    public function test_the_command_deletes_notes_done_more_than_30_days_ago(): void
    {
        $old = $this->note('Old and done.');
        $old->forceFill(['status' => PublicationReport::DONE, 'closed_at' => now()->subDays(31)])->save();
        $recent = $this->note('Recently done.');
        $recent->forceFill(['status' => PublicationReport::DONE, 'closed_at' => now()->subDays(29)])->save();
        $this->report->forceFill(['created_at' => now()->subDays(90)])->save();

        $this->artisan('ern:delete-closed-reports')->expectsOutput('Deleted 1 closed problem report(s).')->assertSuccessful();

        $this->assertModelMissing($old);
        $this->assertModelExists($recent);
        $this->assertModelExists($this->report);
    }

    public function test_the_deletion_job_is_scheduled_daily(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command ?? '', 'ern:delete-closed-reports'));

        $this->assertNotNull($event);
        $this->assertSame('0 0 * * *', $event->expression);
    }

    public function test_a_note_on_an_entry_that_is_no_longer_public_has_no_public_link(): void
    {
        $hidden = Publication::factory()->hidden()->create(['slug' => 'hidden-2020', 'title' => 'A hidden entry']);
        $this->note('Wrong title.', $hidden);

        $this->actingAs($this->lead())->get('/admin/database/reports')->assertOk()
            ->assertSee('A hidden entry (not public)')
            ->assertDontSee('href="'.route('database.show', 'hidden-2020').'"', false)
            ->assertSee('href="'.route('admin.database.edit', $hidden).'"', false);
    }

    public function test_a_closed_note_keeps_its_state_when_the_lead_leaves(): void
    {
        $lead = $this->lead();
        $this->actingAs($lead)->post('/admin/database/reports/'.$this->report->id.'/done');

        $lead->delete();

        $this->assertNull($this->report->refresh()->closed_by);
        $this->assertSame(PublicationReport::DONE, $this->report->status);
    }
}
