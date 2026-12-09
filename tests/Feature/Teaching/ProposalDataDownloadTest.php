<?php

namespace Tests\Feature\Teaching;

use App\Models\LectureProposal;
use App\Models\LectureSeries;
use App\Models\ProposalFeedback;
use App\Models\SeriesLecture;
use App\Models\User;
use App\Teaching\ProposalLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** R3-16: "Download my data" holds the member's proposals from a fixed list of fields, never the lecture team's side. */
class ProposalDataDownloadTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->member = User::factory()->create(['email' => 'maja@example.test']);
    }

    private function download(?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->member)->get('/members/profile/data')->assertOk();
    }

    private function fullProposal(array $override = []): LectureProposal
    {
        $series = LectureSeries::factory()->create(['year' => 2027]);
        $proposal = LectureProposal::factory()->create($override + [
            'user_id' => $this->member->id, 'lecture_series_id' => $series->id,
            'title' => 'An invented lecture on pacing', 'description' => 'Invented description.', 'level' => 'Master', 'format' => 'Other',
            'outcomes' => 'Invented outcomes.', 'name' => 'Maja Invented', 'email' => 'maja@example.test', 'expertise' => 'Invented expertise.',
            'availability' => 'Wednesdays', 'timezone_note' => 'Eastern Time', 'materials_offer' => 'Invented materials.', 'support_wish' => 'Invented support.',
            'step' => 3, 'internal_notes' => 'SECRETNOTE about the speaker', 'owner_id' => User::factory()->create(['first_name' => 'Ownerperson'])->id,
            'perm_recording' => true, 'perm_slides_share' => false, 'perm_slides_adapt' => false, 'permissions_at' => '2027-03-01 10:00:00',
            'permissions_text_version' => 'v1', 'mat_reading' => 'Invented reading.', 'mat_questions' => 'Invented questions.', 'mat_activity' => 'Invented activity.',
            'slides_path' => 'teaching/proposals/1/slides-SECRETPATH.pdf', 'slides_ext' => 'pdf', 'slides_uploaded_at' => '2027-04-01 10:00:00',
            'created_at' => '2027-01-03 12:00:00', 'publish_agreed_at' => '2027-01-03 12:00:00',
        ]);
        ProposalLink::issue($proposal);

        return $proposal;
    }

    public function test_the_download_holds_the_members_proposals_with_texts_status_dates_and_feedback(): void
    {
        $proposal = $this->fullProposal();
        $sender = User::factory()->create(['first_name' => 'Senderperson']);
        $feedback = new ProposalFeedback;
        $feedback->forceFill(['lecture_proposal_id' => $proposal->id, 'body' => 'Invented feedback text.', 'sent_by' => $sender->id, 'created_at' => '2027-02-01 09:00:00'])->save();
        $lecture = SeriesLecture::factory()->create(['lecture_series_id' => $proposal->lecture_series_id, 'starts_at' => '2027-10-06 14:00:00']);
        $lecture->forceFill(['proposal_id' => $proposal->id])->save();

        $list = $this->download()->json('lecture_proposals');

        $this->assertCount(1, $list);
        $p = $list[0];
        $this->assertSame('2027-01-03T12:00:00+00:00', $p['sent_at']);
        $this->assertSame('Autumn 2027', $p['series']);
        $this->assertSame('Scheduled', $p['status']);
        $this->assertNull($p['status_changed_at']);
        $this->assertSame('2027-10-06T14:00:00+00:00', $p['lecture_date']);
        $this->assertSame('An invented lecture on pacing', $p['title']);
        $this->assertSame('Invented description.', $p['short_description']);
        $this->assertSame('Master', $p['intended_students']);
        $this->assertSame('Other', $p['format_and_length']);
        $this->assertSame('Invented outcomes.', $p['what_students_can_do_afterwards']);
        $this->assertSame(['Maja Invented', 'maja@example.test'], [$p['name'], $p['email']]);
        $this->assertSame(['Invented expertise.', 'Wednesdays', 'Eastern Time', 'Invented materials.', 'Invented support.'],
            [$p['your_expertise'], $p['availability_in_autumn'], $p['your_time_zone'], $p['materials_you_offer'], $p['support_you_wish']]);
        $this->assertTrue($p['permissions']['recording_allowed']);
        $this->assertFalse($p['permissions']['sharing_slides_allowed']);
        $this->assertSame('v1', $p['permissions']['text_version']);
        $this->assertSame(['Invented reading.', 'Invented questions.', 'Invented activity.'],
            [$p['materials']['reading_list'], $p['materials']['two_questions_to_prepare'], $p['materials']['idea_for_the_activity']]);
        $this->assertSame('2027-04-01T10:00:00+00:00', $p['materials']['slides_uploaded_at']);
        $this->assertSame([['date' => '2027-02-01T09:00:00+00:00', 'text' => 'Invented feedback text.']], $p['feedback']);
    }

    public function test_the_download_holds_no_internal_notes_owner_feedback_sender_token_hash_or_ids(): void
    {
        $proposal = $this->fullProposal(['outcome' => 'declined', 'outcome_at' => '2027-03-05 10:00:00']);
        $sender = User::factory()->create(['first_name' => 'Senderperson']);
        (new ProposalFeedback)->forceFill(['lecture_proposal_id' => $proposal->id, 'body' => 'Invented feedback text.', 'sent_by' => $sender->id])->save();

        $response = $this->download();
        $raw = $response->getContent();

        foreach (['SECRETNOTE', 'Ownerperson', 'Senderperson', 'SECRETPATH', $proposal->fresh()->token_hash, 'token_hash', 'internal_notes', 'owner', 'sent_by', 'slides_path', 'user_id', 'source', '"id"', 'lecture_series_id'] as $never) {
            $this->assertStringNotContainsString($never, $raw, $never);
        }
        $p = $response->json('lecture_proposals.0');
        $this->assertSame('Declined', $p['status']);
        $this->assertSame('2027-01-03T12:00:00+00:00', $p['agreed_to_publish_at']);
        $this->assertSame('2027-03-05T10:00:00+00:00', $p['status_changed_at']);
        $this->assertSame(['sent_at', 'series', 'status', 'status_changed_at', 'lecture_date', 'title', 'short_description', 'intended_students',
            'format_and_length', 'what_students_can_do_afterwards', 'name', 'agreed_to_publish_at', 'email', 'your_expertise', 'availability_in_autumn', 'your_time_zone',
            'materials_you_offer', 'support_you_wish', 'permissions', 'materials', 'last_changed_at', 'feedback'], array_keys($p));
    }

    public function test_the_download_holds_no_other_members_proposal_and_no_guest_proposal_with_the_same_address(): void
    {
        $other = User::factory()->create();
        LectureProposal::factory()->create(['user_id' => $other->id, 'title' => 'Other member lecture', 'email' => 'other@example.test']);
        LectureProposal::factory()->create(['user_id' => null, 'title' => 'Guest lecture same address', 'email' => 'maja@example.test']);
        LectureProposal::factory()->create(['user_id' => $this->member->id, 'title' => 'My own lecture', 'email' => 'old-address@example.test']);

        $response = $this->download();

        $this->assertSame(['My own lecture'], array_column($response->json('lecture_proposals'), 'title'));
        $this->assertStringNotContainsString('Other member lecture', $response->getContent());
        $this->assertStringNotContainsString('Guest lecture same address', $response->getContent());
    }

    public function test_the_proposals_come_oldest_first(): void
    {
        LectureProposal::factory()->create(['user_id' => $this->member->id, 'title' => 'Newer', 'created_at' => '2027-02-01 00:00:00']);
        LectureProposal::factory()->create(['user_id' => $this->member->id, 'title' => 'Older', 'created_at' => '2027-01-01 00:00:00']);

        $this->assertSame(['Older', 'Newer'], array_column($this->download()->json('lecture_proposals'), 'title'));
    }

    public function test_a_member_without_proposals_gets_an_empty_list(): void
    {
        $this->assertSame([], $this->download()->json('lecture_proposals'));
    }

    public function test_a_proposal_without_a_series_or_date_gives_empty_values(): void
    {
        LectureProposal::factory()->create(['user_id' => $this->member->id]);

        $p = $this->download()->json('lecture_proposals.0');

        $this->assertNull($p['series']);
        $this->assertNull($p['lecture_date']);
        $this->assertSame('Proposed', $p['status']);
        $this->assertSame([], $p['feedback']);
    }
}
