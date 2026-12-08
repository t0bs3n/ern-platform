<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Mail\ProposalNews;
use App\Models\LectureProposal;
use App\Models\ProposalFeedback;
use App\Models\TeachingLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** R3-19: feedback to the speaker, the list "Sent to the speaker" and where the speaker reads it. All people are invented. */
class ProposalFeedbackTest extends TestCase
{
    use MakesMyLectures;
    use RefreshDatabase;

    private User $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->team = User::factory()->withRoles(Role::LectureTeam)->create();
        Mail::fake();
    }

    private function send(LectureProposal $proposal, mixed $text)
    {
        return $this->actingAs($this->team)->post('/admin/teaching/proposals/'.$proposal->id.'/feedback', ['feedback' => $text]);
    }

    private function detail(LectureProposal $proposal): string
    {
        return (string) $this->actingAs($this->team)->get('/admin/teaching/proposals/'.$proposal->id)->assertOk()->getContent();
    }

    public function test_feedback_is_stored_with_sender_and_logged_without_text(): void
    {
        $proposal = LectureProposal::factory()->create();

        $this->send($proposal, 'Invented-Feedback-X, please shorten.')->assertRedirect('/admin/teaching/proposals/'.$proposal->id)
            ->assertSessionHas('status', 'Feedback recorded. The speaker reads it in “My lectures”. Internal notes are never sent.');

        $row = ProposalFeedback::firstOrFail();
        $this->assertSame($proposal->id, (int) $row->lecture_proposal_id);
        $this->assertSame('Invented-Feedback-X, please shorten.', $row->body);
        $this->assertSame($this->team->id, (int) $row->sent_by);
        $this->assertNotNull($row->created_at);
        $line = TeachingLog::firstOrFail();
        $this->assertSame('feedback', $line->action);
        $this->assertSame($this->team->id, (int) $line->actor_id);
        $this->assertSame($proposal->id, (int) $line->lecture_proposal_id);
        $this->assertNull($line->detail);
        $this->assertStringNotContainsString('Invented-Feedback-X', (string) json_encode(DB::table('teaching_log')->get()));
    }

    public function test_feedback_shows_in_my_lectures_through_the_link_and_the_member_route_with_its_date(): void
    {
        $member = User::factory()->create();
        [$proposal, $token] = $this->proposalWithToken(['user_id' => $member->id, 'email' => $member->email]);
        $this->send($proposal, 'Invented-Feedback-Y');
        ProposalFeedback::query()->update(['created_at' => '2027-02-01 09:00:00']);

        $this->get('/teaching/my-lectures/'.$token)->assertOk()->assertSee('Invented-Feedback-Y')->assertSee('1 February 2027');
        $this->actingAs($member)->get('/teaching/my-lectures')->assertOk()->assertSee('Invented-Feedback-Y')->assertSee('1 February 2027');
    }

    public function test_feedback_is_in_the_data_download_without_the_sender(): void
    {
        $member = User::factory()->create();
        $proposal = LectureProposal::factory()->create(['user_id' => $member->id]);
        $this->send($proposal, 'Invented-Feedback-Z');

        $json = (string) $this->actingAs($member)->get('/members/profile/data')->assertOk()->getContent();

        $this->assertStringContainsString('Invented-Feedback-Z', $json);
        $this->assertStringNotContainsString('sent_by', $json);
        $this->assertStringNotContainsString($this->team->email, $json);
    }

    public function test_sent_to_the_speaker_lists_feedback_oldest_first_and_escapes_markup(): void
    {
        [$proposal, $token] = $this->proposalWithToken();
        $this->assertStringNotContainsString('Sent to the speaker', $this->detail($proposal));
        $this->send($proposal, '<script>alert(1)</script> first');
        ProposalFeedback::query()->update(['created_at' => '2027-02-01 09:00:00']);
        $this->send($proposal, 'second text');

        $html = $this->detail($proposal);
        $this->assertStringContainsString('Sent to the speaker', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; first', $html);
        $this->assertLessThan(strpos($html, 'second text'), strpos($html, 'first'));
        $this->assertStringContainsString('1 February 2027:', $html);
        $page = (string) $this->get('/teaching/my-lectures/'.$token)->getContent();
        $this->assertStringNotContainsString('<script>alert(1)</script>', $page);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; first', $page);
    }

    public function test_empty_or_blank_feedback_gives_write_the_feedback_first(): void
    {
        $proposal = LectureProposal::factory()->create();

        foreach ([null, '', "  \n \r\n "] as $text) {
            $this->send($proposal, $text)->assertRedirect('/admin/teaching/proposals/'.$proposal->id)
                ->assertSessionHasErrors(['feedback' => 'Write the feedback first.']);
        }
        $this->assertSame(0, ProposalFeedback::count());
        $this->assertSame(0, TeachingLog::count());
        Mail::assertNothingSent();
    }

    public function test_a_list_instead_of_text_gives_the_error_not_an_error_page(): void
    {
        $proposal = LectureProposal::factory()->create();

        $this->send($proposal, ['a', 'b'])->assertRedirect('/admin/teaching/proposals/'.$proposal->id)
            ->assertSessionHasErrors(['feedback' => 'Write the feedback first.']);
        $this->followingRedirects()->actingAs($this->team)->from('/x')->post('/admin/teaching/proposals/'.$proposal->id.'/feedback', ['feedback' => ['a']])->assertOk();
        $this->assertSame(0, ProposalFeedback::count());
    }

    public function test_feedback_over_3000_characters_is_refused_and_the_text_is_kept(): void
    {
        $proposal = LectureProposal::factory()->create();
        $text = str_repeat('é', 3001);

        $this->send($proposal, $text)->assertSessionHasErrors(['feedback' => 'This is too long. At most 3,000 characters.'])
            ->assertSessionHasInput('feedback', $text);

        $this->assertSame(0, ProposalFeedback::count());
        Mail::assertNothingSent();
    }

    public function test_3000_characters_with_line_breaks_pass(): void
    {
        $proposal = LectureProposal::factory()->create();
        // Typed as CRLF, 3000 characters once each line break counts as one.
        $text = str_replace("\n", "\r\n", str_repeat(str_repeat('a', 99)."\n", 29).str_repeat('b', 100));
        $this->assertSame(3000, mb_strlen(str_replace("\r\n", "\n", $text)));

        $this->send($proposal, $text)->assertSessionHasNoErrors();

        $this->assertSame(str_replace("\r\n", "\n", $text), ProposalFeedback::firstOrFail()->body);
    }

    public function test_the_same_feedback_twice_is_stored_once_and_mailed_once(): void
    {
        $proposal = LectureProposal::factory()->create();

        $this->send($proposal, 'Invented double click.')->assertSessionHas('status');
        $this->send($proposal, 'Invented double click.')->assertSessionHas('status', 'Feedback recorded. The speaker reads it in “My lectures”. Internal notes are never sent.');

        $this->assertSame(1, ProposalFeedback::count());
        $this->assertSame(1, TeachingLog::count());
        Mail::assertSent(ProposalNews::class, 1);
        // A different text afterwards is new feedback.
        $this->send($proposal, 'Another invented text.');
        $this->assertSame(2, ProposalFeedback::count());
    }

    public function test_a_posted_proposal_id_or_sent_by_is_ignored(): void
    {
        $proposal = LectureProposal::factory()->create();
        $other = LectureProposal::factory()->create();
        $stranger = User::factory()->create();

        $this->actingAs($this->team)->post('/admin/teaching/proposals/'.$proposal->id.'/feedback', [
            'feedback' => 'Invented text.', 'lecture_proposal_id' => $other->id, 'sent_by' => $stranger->id, 'id' => 999, 'created_at' => '2001-01-01',
        ]);

        $row = ProposalFeedback::firstOrFail();
        $this->assertSame($proposal->id, (int) $row->lecture_proposal_id);
        $this->assertSame($this->team->id, (int) $row->sent_by);
        $this->assertNotSame(999, (int) $row->id);
        $this->assertStringNotContainsString('2001', (string) $row->created_at);
        $this->assertSame(0, ProposalFeedback::where('lecture_proposal_id', $other->id)->count());
    }

    public function test_feedback_works_at_every_step_and_after_an_outcome(): void
    {
        foreach ([[0, null], [5, null], [7, null], [2, 'declined'], [3, 'withdrawn']] as [$step, $outcome]) {
            $proposal = LectureProposal::factory()->create(['step' => $step, 'outcome' => $outcome, 'outcome_at' => $outcome ? now() : null]);
            $this->send($proposal, 'Invented text at '.$step)->assertSessionHas('status');
            $this->assertSame($step, (int) $proposal->fresh()->step);
            $this->assertSame($outcome, $proposal->fresh()->outcome);
        }
        $this->assertSame(5, ProposalFeedback::count());
    }

    public function test_internal_notes_never_appear_in_the_feedback_list_mail_or_download(): void
    {
        $member = User::factory()->create();
        [$proposal, $token] = $this->proposalWithToken(['user_id' => $member->id, 'internal_notes' => 'SECRET-INTERNAL-NOTE']);
        $this->send($proposal, 'Invented public feedback.');

        $this->assertStringNotContainsString('SECRET-INTERNAL-NOTE', (string) $this->get('/teaching/my-lectures/'.$token)->getContent());
        $this->assertStringNotContainsString('SECRET-INTERNAL-NOTE', (string) $this->actingAs($member)->get('/members/profile/data')->getContent());
        Mail::assertSent(ProposalNews::class, function ($mail) {
            return ! str_contains($mail->render(), 'SECRET-INTERNAL-NOTE') && ! str_contains($mail->render(), 'Invented public feedback.');
        });
    }

    public function test_the_help_lines_and_the_form_are_on_the_detail_page(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 1]);

        $html = $this->detail($proposal);

        foreach (['Feedback to the speaker', 'Send the feedback', 'maxlength="3000"',
            'The speaker gets an e-mail that there is news. The text is read in “My lectures”, never sent by e-mail.',
            'Moving to Selected and every outcome except Withdrawn send the speaker an e-mail.'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
    }

    public function test_the_new_admin_view_has_no_raw_output(): void
    {
        $this->assertStringNotContainsString('{!!', (string) file_get_contents(resource_path('views/admin/teaching/proposal.blade.php')));
    }
}
