<?php

namespace Tests\Feature\Database;

use App\Models\Publication;
use App\Models\PublicationReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** R2-14: "Report a problem with this entry" on a publication page. */
class PublicationReportTest extends TestCase
{
    use RefreshDatabase;

    private Publication $entry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->entry = Publication::factory()->create(['slug' => 'scholz-2022', 'title' => 'Esports psychology and stress']);
    }

    public function test_the_page_shows_the_form(): void
    {
        $this->get('/database/scholz-2022')->assertOk()
            ->assertSee('Report a problem with this entry')
            ->assertSee('What is wrong?')
            ->assertSee('For example a wrong year, a broken link, a missing author.')
            ->assertSee('Send the note')
            ->assertSee('action="'.route('database.report', 'scholz-2022').'"', false)
            ->assertSee('name="website"', false);
    }

    public function test_a_guest_sends_a_note_and_only_the_note_is_stored(): void
    {
        $this->post('/database/scholz-2022/report', ['note' => '  The year is 2021, not 2022.  '])
            ->assertRedirect(route('database.show', 'scholz-2022').'#report');

        $report = PublicationReport::sole();
        $this->assertSame($this->entry->id, $report->publication_id);
        $this->assertSame('The year is 2021, not 2022.', $report->note);
        $this->assertSame(PublicationReport::OPEN, $report->status);
        $this->assertEqualsCanonicalizing(['id', 'publication_id', 'about', 'researcher_id', 'note', 'status', 'closed_by', 'closed_at', 'created_at'], Schema::getColumnListing('publication_reports'));

        $this->followingRedirects()->post('/database/scholz-2022/report', ['note' => 'The link is broken.'])
            ->assertSee('Thank you. The Database Lead reads your note.');
    }

    public function test_a_member_sends_a_note_and_no_user_is_stored(): void
    {
        $member = User::factory()->create();

        $this->actingAs($member)->post('/database/scholz-2022/report', ['note' => 'An author is missing.'])->assertRedirect();

        $this->assertSame([null], PublicationReport::pluck('closed_by')->all());
        $this->assertStringNotContainsString((string) $member->email, json_encode(PublicationReport::sole()->getAttributes()));
    }

    public function test_the_note_is_checked(): void
    {
        foreach (['' => 'Say in a few words what is wrong.', 'abc' => 'Say in a few words what is wrong.', str_repeat('a', 1001) => 'This is too long.'] as $note => $message) {
            $this->post('/database/scholz-2022/report', ['note' => (string) $note])
                ->assertRedirect(route('database.show', 'scholz-2022').'#report')
                ->assertSessionHasErrors(['note' => $message], null, 'report');
        }
        $this->post('/database/scholz-2022/report', ['note' => ['an', 'array']])->assertSessionHasErrors('note', null, 'report');
        $this->assertDatabaseCount('publication_reports', 0);

        foreach (['abcde', str_repeat('a', 1000)] as $note) {
            // From another address: the five tries above already used this address's hourly limit.
            $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.3'])->post('/database/scholz-2022/report', ['note' => $note])
                ->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->assertDatabaseCount('publication_reports', 2);
        PublicationReport::query()->delete();

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.4'])->followingRedirects()->post('/database/scholz-2022/report', ['note' => 'abc'])
            ->assertSee('<details class="x-details" open>', false)
            ->assertSee('aria-invalid="true"', false)
            ->assertSee('Say in a few words what is wrong.')
            ->assertSee('>abc</textarea>', false);
    }

    public function test_a_filled_hidden_field_stores_nothing_but_answers_the_same(): void
    {
        $this->post('/database/scholz-2022/report', ['note' => 'Buy cheap things here.', 'website' => 'https://spam.example'])
            ->assertRedirect(route('database.show', 'scholz-2022').'#report')
            ->assertSessionHas('reported');

        $this->assertDatabaseCount('publication_reports', 0);
    }

    public function test_the_sixth_note_in_an_hour_is_refused(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->post('/database/scholz-2022/report', ['note' => 'Note number '.$i])->assertRedirect();
        }

        $this->post('/database/scholz-2022/report', ['note' => 'Note number 6'])->assertStatus(429);
        $this->assertDatabaseCount('publication_reports', 5);

        // The limit counts per internet address: another address may still send.
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])->post('/database/scholz-2022/report', ['note' => 'From elsewhere'])->assertRedirect();
        $this->assertDatabaseCount('publication_reports', 6);
    }

    public function test_hidden_merged_and_unknown_entries_take_no_note(): void
    {
        Publication::factory()->hidden()->create(['slug' => 'hidden-2020']);
        Publication::factory()->create(['slug' => 'merged-2019'])->forceFill(['status' => Publication::MERGED])->save();

        foreach (['hidden-2020', 'merged-2019', 'nothing-here'] as $slug) {
            $this->post('/database/'.$slug.'/report', ['note' => 'Something is wrong.'])->assertNotFound();
        }
        $this->assertDatabaseCount('publication_reports', 0);
    }

    public function test_sending_needs_the_csrf_token(): void
    {
        $this->app->instance('env', 'staging');

        $this->post('/database/scholz-2022/report', ['note' => 'The year is wrong.'])->assertStatus(419);
        $this->assertDatabaseCount('publication_reports', 0);
    }

    public function test_notes_go_when_their_entry_goes(): void
    {
        $this->post('/database/scholz-2022/report', ['note' => 'The year is wrong.']);

        $this->entry->delete();

        $this->assertDatabaseCount('publication_reports', 0);
    }
}
