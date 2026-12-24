<?php

namespace Tests\Feature\Database;

use App\Database\ReviewList;
use App\Enums\Role;
use App\Members\AnonymizeMember;
use App\Models\Publication;
use App\Models\PublicationCandidate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R9-03: an entry put in by a person counts as reviewed; an unreviewed one never claims a review. */
class PublicationReviewTest extends TestCase
{
    use RefreshDatabase;

    private const FORM = [
        'type' => 'article', 'title' => 'An invented study added by hand', 'authors' => 'Example, A.', 'year' => 2024, 'venue' => 'Invented Journal (example)',
        'doi' => '', 'url' => '', 'language' => 'en', 'topics' => ['mental-health'], 'open_access' => '0', 'summary' => '', 'abstract' => '', 'keywords' => '',
    ];

    private User $lead;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lead = User::factory()->withRoles(Role::DatabaseLead)->create();
    }

    public function test_publishing_from_the_queue_and_publishing_again_set_reviewed(): void
    {
        $candidate = PublicationCandidate::factory()->create();
        $this->actingAs($this->lead)->post('/admin/database/queue/'.$candidate->id.'/publish', ['topic' => 'mental-health']);

        $entry = Publication::sole();
        $this->assertSame(['reviewed', $this->lead->id], [$entry->review, $entry->reviewed_by]);
        $this->assertNotNull($entry->reviewed_at);

        // Undone, and the entry (for the test) back at "open": publishing again is a review.
        $candidate->refresh()->forceFill(['status' => PublicationCandidate::NEW, 'decided_at' => null])->save();
        $entry->forceFill(['status' => Publication::HIDDEN, 'review' => Publication::OPEN, 'reviewed_by' => null, 'reviewed_at' => null])->save();
        $this->post('/admin/database/queue/'.$candidate->id.'/publish', ['topic' => 'mental-health']);
        $this->assertSame(['published', 'reviewed', $this->lead->id], [$entry->fresh()->status, $entry->fresh()->review, $entry->fresh()->reviewed_by]);
    }

    public function test_adding_by_hand_sets_reviewed_and_the_form_cannot_set_the_review(): void
    {
        $other = User::factory()->create();
        $this->actingAs($this->lead)->post(route('admin.database.store'), self::FORM + ['review' => 'out', 'reviewed_by' => $other->id, 'literature_id' => 'w1', 'citations' => 99, 'topic' => 'Psychology'])
            ->assertSessionHasNoErrors();

        $entry = Publication::sole();
        $this->assertSame(['reviewed', $this->lead->id, null, null, null], [$entry->review, $entry->reviewed_by, $entry->literature_id, $entry->citations, $entry->topic]);
    }

    public function test_a_guest_and_every_other_role_cannot_add_an_entry(): void
    {
        $this->post(route('admin.database.store'), self::FORM)->assertRedirect();
        foreach ([Role::Member, Role::Editor, Role::Reviewer, Role::LectureTeam, Role::ConferenceTeam, Role::FinalEditor] as $role) {
            $status = $this->actingAs(User::factory()->withRoles($role)->create())->post(route('admin.database.store'), self::FORM)->getStatusCode();
            $this->assertContains($status, [403, 404], $role->value);
        }
        $this->assertDatabaseCount('publications', 0);
    }

    public function test_the_first_review_stays(): void
    {
        $entry = Publication::factory()->create();
        $entry->forceFill(['reviewed_by' => $this->lead->id, 'reviewed_at' => '2026-05-01 10:00:00'])->save();
        $entry->markReviewed(User::factory()->create()->id);

        $this->assertFalse($entry->isDirty());
        $this->assertSame($this->lead->id, $entry->reviewer->id);
    }

    public function test_the_literature_id_and_the_reviewer_never_leave_through_json(): void
    {
        $entry = Publication::factory()->literature()->create();
        $entry->forceFill(['reviewed_by' => $this->lead->id])->save();

        $this->assertArrayNotHasKey('reviewed_by', $entry->fresh()->toArray());
        $this->assertArrayNotHasKey('literature_id', $entry->fresh()->toArray());
    }

    public function test_unclear_and_out_works_answer_404_to_a_guest_and_a_member(): void
    {
        foreach ([Publication::factory()->unclear()->create(), Publication::factory()->out()->create()] as $entry) {
            $this->get('/database/'.$entry->slug)->assertNotFound();
        }
        $this->actingAs(User::factory()->create());
        foreach (Publication::all() as $entry) {
            $this->get('/database/'.$entry->slug)->assertNotFound();
        }
    }

    public function test_ending_a_membership_keeps_the_review_and_the_entry_public(): void
    {
        $entry = Publication::factory()->create();
        $entry->forceFill(['reviewed_by' => $this->lead->id, 'reviewed_at' => now()])->save();

        app(AnonymizeMember::class)($this->lead, now());

        $this->assertSame('keep', AnonymizeMember::REFERENCES['publications.reviewed_by']);
        $this->assertSame([$this->lead->id, 'reviewed'], [$entry->fresh()->reviewed_by, $entry->fresh()->review]);
        $this->get('/database/'.$entry->slug)->assertOk();
    }

    public function test_showing_an_unclear_or_out_work_reviews_it_and_an_open_one_stays_open(): void
    {
        $lead = User::factory()->withRoles(Role::DatabaseLead)->create();
        foreach ([Publication::UNCLEAR => true, Publication::OUT => true, Publication::OPEN => false] as $review => $reviewed) {
            $entry = Publication::factory()->create();
            $entry->forceFill(['status' => Publication::HIDDEN, 'review' => $review, 'reviewed_by' => null, 'reviewed_at' => null])->save();

            $this->actingAs($lead)->post('/admin/database/entries/'.$entry->id.'/show', ['seen_review' => ReviewList::stamp($entry->fresh())])->assertSessionHas('status', 'Shown in the database again.');

            $entry->refresh();
            $this->assertSame([Publication::PUBLISHED, $reviewed ? Publication::REVIEWED : Publication::OPEN, $reviewed ? $lead->id : null], [$entry->status, $entry->review, $entry->reviewed_by]);
        }
    }
}
