<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\LectureProposal;
use App\Models\LectureSeries;
use App\Models\ProposalFeedback;
use App\Models\SeriesLecture;
use App\Models\User;
use App\Teaching\ProposalStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R3-15: what "My lectures" shows. All people and texts are invented. */
class MyLecturesPageTest extends TestCase
{
    use MakesMyLectures;
    use RefreshDatabase;

    private function page(string $token): string
    {
        return $this->get('/teaching/my-lectures/'.$token)->assertOk()->getContent();
    }

    private function series(array $attrs = []): LectureSeries
    {
        return LectureSeries::factory()->published()->create($attrs + ['year' => 2031, 'timezone' => 'Europe/Oslo']);
    }

    public function test_each_outcome_label_and_sentence(): void
    {
        foreach (ProposalStatus::OUTCOME_LABELS as $outcome => $label) {
            [, $token] = $this->proposalWithToken(['step' => 1, 'outcome' => $outcome, 'outcome_at' => now()]);

            $html = $this->page($token);

            $this->assertStringContainsString('<strong>'.$label.'</strong>', $html);
            $this->assertStringContainsString(e(ProposalStatus::OUTCOME_MESSAGES[$outcome]), $html);
        }
        $this->assertSame([
            'needs_changes' => 'The lecture team asks you to revise the proposal. See the feedback below, then send it again.',
            'declined' => 'The proposal was not selected for this autumn. Thank you for offering it. The feedback below says why.',
            'deferred' => 'The lecture team would like the lecture in the next autumn series. You do not need to propose it again.',
            'withdrawn' => 'You withdrew this proposal.',
            'canceled' => 'The lecture was canceled. The lecture team will be in touch about a new date.',
        ], ProposalStatus::OUTCOME_MESSAGES);
        $this->assertSame('Deferred to next autumn', ProposalStatus::OUTCOME_LABELS['deferred']);
    }

    public function test_each_step_label_and_sentence_with_series_dates(): void
    {
        $series = $this->series(['call_closes_on' => '2031-03-31', 'selection_period' => 'April', 'answer_by' => '2031-05-15', 'dates_agreed_by' => 'the end of June']);
        $expected = [
            0 => 'Proposals are collected until 31 March 2031.',
            1 => 'Selection is in April. You get an answer by 15 May 2031.',
            2 => 'We agree a date with you by the end of June.',
            3 => 'Your slides are due two weeks before the lecture.',
            4 => 'Your slides are due two weeks before the lecture.',
            5 => 'The stream test is in the week before the lecture.',
            6 => 'Please check the recording and the transcript within two weeks.',
            7 => 'Your unit is in the library. You can send updates at any time.',
        ];
        foreach ($expected as $step => $sentence) {
            [, $token] = $this->proposalWithToken(['step' => $step, 'lecture_series_id' => $series->id]);

            $html = $this->page($token);

            $this->assertStringContainsString('<strong>'.LectureProposal::STEPS[$step].'</strong>', $html);
            $this->assertStringContainsString($sentence, $html);
        }
    }

    public function test_sentences_without_series_or_dates(): void
    {
        $bare = $this->series();
        $cases = [[0, 'Proposals are collected.'], [1, 'You get an answer by e-mail.'], [2, 'We agree a date with you.']];
        foreach ([null, $bare->id] as $seriesId) {
            foreach ($cases as [$step, $sentence]) {
                [, $token] = $this->proposalWithToken(['step' => $step, 'lecture_series_id' => $seriesId]);
                $this->assertStringContainsString($sentence, $this->page($token));
            }
        }
        // Each part of the step 1 sentence stays out without its value.
        $half = $this->series(['year' => 2032, 'selection_period' => 'April']);
        [, $token] = $this->proposalWithToken(['step' => 1, 'lecture_series_id' => $half->id]);
        $this->assertStringContainsString('Selection is in April.', $this->page($token));
        $this->assertStringNotContainsString('You get an answer by', $this->page($token));
    }

    public function test_your_date_line_not_public_yet_and_public(): void
    {
        $series = $this->series();
        [$proposal, $token] = $this->proposalWithToken(['step' => 3, 'lecture_series_id' => $series->id]);
        $lecture = SeriesLecture::factory()->create(['lecture_series_id' => $series->id, 'number' => 1, 'starts_at' => '2031-09-10 14:00:00']);
        $lecture->forceFill(['proposal_id' => $proposal->id])->save();

        $this->assertStringContainsString('Your date: Wednesday 10 September 2031, 16:00 (Oslo time), not public yet.', $this->page($token));

        $lecture->forceFill(['public_proposal_id' => $proposal->id])->save();
        $this->assertStringContainsString('Your date: Wednesday 10 September 2031, 16:00 (Oslo time).', $this->page($token));

        $series->forceFill(['status' => LectureSeries::DRAFT])->save();
        $this->assertStringContainsString('(Oslo time), not public yet.', $this->page($token));

        // Not from below step 3, and not with an outcome.
        $proposal->forceFill(['step' => 2])->save();
        $this->assertStringNotContainsString('Your date:', $this->page($token));
        $proposal->forceFill(['step' => 3, 'outcome' => 'canceled', 'outcome_at' => now()])->save();
        $this->assertStringNotContainsString('Your date:', $this->page($token));
    }

    public function test_feedback_shows_date_and_escaped_text_and_none_yet(): void
    {
        $series = $this->series(['timezone' => 'America/New_York']);
        [$proposal, $token] = $this->proposalWithToken(['lecture_series_id' => $series->id]);
        $this->assertStringContainsString('None yet.', $this->page($token));

        $row = new ProposalFeedback;
        $row->forceFill(['lecture_proposal_id' => $proposal->id, 'body' => "Line one <b>bold</b>\nLine two", 'created_at' => '2031-04-02 02:30:00'])->save();

        $html = $this->page($token);
        $this->assertStringNotContainsString('None yet.', $html);
        // 02:30 UTC is still 1 April in New York.
        $this->assertStringContainsString('<span class="x-muted">1 April 2031:</span> Line one &lt;b&gt;bold&lt;/b&gt;'."\n".'Line two', $html);
        $this->assertStringContainsString('white-space:pre-line', $html);
        $this->assertStringNotContainsString('<b>bold</b>', $html);

        $proposal->forceFill(['lecture_series_id' => null])->save();
        $this->assertStringContainsString('<span class="x-muted">2 April 2031:</span>', $this->page($token));
    }

    public function test_internal_notes_owner_and_sender_are_absent(): void
    {
        $owner = User::factory()->withRoles(Role::LectureTeam)->create(['first_name' => 'Ownerfirst', 'last_name' => 'Ownerlast']);
        [$proposal, $token] = $this->proposalWithToken(['internal_notes' => 'SECRET team opinion', 'owner_id' => $owner->id, 'step' => 1, 'user_id' => $owner->id]);
        $sender = User::factory()->withRoles(Role::LectureTeam)->create(['first_name' => 'Senderfirst', 'last_name' => 'Senderlast']);
        $row = new ProposalFeedback;
        $row->forceFill(['lecture_proposal_id' => $proposal->id, 'body' => 'Visible words.', 'sent_by' => $sender->id])->save();

        $html = $this->page($token);

        foreach (['SECRET team opinion', 'Ownerfirst', 'Ownerlast', 'Senderfirst', 'Senderlast', $owner->email, $sender->email, 'internal', $proposal->token_hash] as $hidden) {
            $this->assertStringNotContainsString($hidden, $html, $hidden);
        }
        $this->assertStringContainsString('Visible words.', $html);
    }

    public function test_title_level_and_feedback_are_escaped(): void
    {
        [$proposal, $token] = $this->proposalWithToken(['title' => '<script>alert(1)</script>', 'level' => 'Master']);

        $html = $this->page($token);
        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringContainsString('Proposal · Master', $html);
    }

    public function test_the_questions_aside_uses_the_configured_address(): void
    {
        config(['ern.lecture_team_email' => 'lectures@example.test']);
        [, $token] = $this->proposalWithToken();

        $this->assertStringContainsString('Write to the lecture team at <strong>lectures@example.test</strong>.', $this->page($token));
        $this->assertStringContainsString('<h3>Questions?</h3>', $this->page($token));
        $this->assertStringNotContainsString('The speaker template', $this->page($token));
    }

    public function test_the_uploads_note_only_without_outcome_below_step_3(): void
    {
        [$proposal, $token] = $this->proposalWithToken(['step' => 2]);
        $this->assertStringContainsString('Uploads open once your lecture is scheduled.', $this->page($token));

        $proposal->forceFill(['step' => 3])->save();
        $this->assertStringNotContainsString('Uploads open once', $this->page($token));
        $proposal->forceFill(['step' => 1, 'outcome' => 'declined', 'outcome_at' => now()])->save();
        $this->assertStringNotContainsString('Uploads open once', $this->page($token));
    }

    public function test_the_guest_page_text_and_propose_button(): void
    {
        $html = $this->get('/teaching/my-lectures')->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertStringContainsString('Your proposals, the feedback of the lecture team and your teaching materials.', $html);
        $this->assertStringContainsString('This page opens from the link in your confirmation e-mail, or from the member area.', $html);
        $this->assertStringContainsString('href="'.route('teaching.propose').'" class="btn btn-primary">Propose a lecture</a>', $html);
        $this->assertStringContainsString('<form method="post" action="'.route('teaching.my-lectures.link').'"', $html);
        $this->assertStringContainsString('Send me my link again</button>', $html);
        $this->assertStringContainsString('<li><a href="'.route('teaching.index').'">Teaching library</a></li>', $html);
    }

    public function test_a_signed_in_non_member_sees_the_guest_text(): void
    {
        $user = $this->withoutMemberRole(Role::LectureTeam);
        LectureProposal::factory()->create(['user_id' => $user->id, 'title' => 'Never shown']);

        $this->actingAs($user)->get('/teaching/my-lectures')->assertOk()
            ->assertSee('This page opens from the link in your confirmation e-mail, or from the member area.')->assertDontSee('Never shown');
    }

    public function test_a_member_sees_their_own_proposals_newest_first(): void
    {
        $member = User::factory()->create();
        $old = LectureProposal::factory()->create(['user_id' => $member->id, 'title' => 'The older one', 'created_at' => now()->subDays(3)]);
        $new = LectureProposal::factory()->create(['user_id' => $member->id, 'title' => 'The newer one', 'created_at' => now()->subDay()]);

        $html = $this->actingAs($member)->get('/teaching/my-lectures')->assertOk()->getContent();

        $this->assertLessThan(strpos($html, 'The older one'), strpos($html, 'The newer one'));
        $this->assertStringContainsString('id="proposal-'.$new->id.'"', $html);
        $this->assertStringContainsString('id="proposal-'.$old->id.'"', $html);
        $this->assertStringNotContainsString('This page opens from the link', $html);
        $this->assertStringNotContainsString('Anyone with this link', $html);
    }

    public function test_a_member_with_none_sees_the_text_without_form(): void
    {
        $html = $this->actingAs(User::factory()->create())->get('/teaching/my-lectures')->assertOk()->getContent();

        $this->assertStringContainsString('This page opens from the link in your confirmation e-mail, or from the member area.', $html);
        $this->assertStringContainsString('Propose a lecture</a>', $html);
        $this->assertStringNotContainsString('Send me my link again', $html);
        $this->assertStringNotContainsString('<form method="POST" class', $html);
    }

    public function test_a_member_does_not_see_a_guest_proposal_with_the_same_address(): void
    {
        $member = User::factory()->create();
        LectureProposal::factory()->create(['user_id' => null, 'email' => $member->email, 'name' => $member->full_name, 'title' => 'A guest proposal']);

        $this->actingAs($member)->get('/teaching/my-lectures')->assertOk()->assertDontSee('A guest proposal');
    }

    public function test_a_member_does_not_see_another_members_proposal(): void
    {
        $member = User::factory()->create();
        LectureProposal::factory()->create(['user_id' => User::factory()->create()->id, 'title' => 'Somebody elses lecture']);

        $this->actingAs($member)->get('/teaching/my-lectures')->assertOk()->assertDontSee('Somebody elses lecture');
    }

    public function test_the_member_page_posts_to_the_member_addresses_and_holds_no_token(): void
    {
        $member = User::factory()->create();
        $proposal = LectureProposal::factory()->create(['user_id' => $member->id, 'step' => 1]);

        $html = $this->actingAs($member)->get('/teaching/my-lectures')->assertOk()->getContent();

        $this->assertStringContainsString('action="'.route('teaching.my-lectures.withdraw', $proposal->id).'"', $html);
        $this->assertStringNotContainsString('name="do"', $html);
    }

    public function test_no_raw_blade_output_in_the_new_views(): void
    {
        $files = [
            'teaching/my-lectures', 'teaching/my-lectures-invalid', 'teaching/partials/proposal-card', 'teaching/partials/proposal-fields',
        ];
        foreach ($files as $file) {
            $source = (string) file_get_contents(resource_path('views/'.$file.'.blade.php'));
            $this->assertStringNotContainsString('{!!', $source, $file);
            $this->assertStringNotContainsString('@php echo', $source, $file);
            $this->assertStringNotContainsString('nl2br', $source, $file);
        }
    }

    public function test_the_teaching_page_links_to_my_lectures(): void
    {
        $this->get('/teaching')->assertOk()
            ->assertSee('Already proposed or presenting?')
            ->assertSee('href="'.route('teaching.my-lectures').'"', false)
            ->assertSee('for your proposals, the feedback and your materials.');
    }

    public function test_the_proposal_page_still_shows_the_same_fields_after_the_shared_partial(): void
    {
        $html = $this->get('/teaching/propose')->assertOk()->getContent();

        foreach (['f-title', 'f-description', 'f-level', 'f-format', 'f-outcomes', 'f-materials_offer', 'f-support_wish', 'f-name', 'f-email'] as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $html);
        }
    }
}
