<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Mail\ProposalNews;
use App\Models\LectureProposal;
use App\Models\LectureSeries;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use App\Models\User;
use App\Teaching\PermissionTexts;
use App\Teaching\ProgramPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** R3-34: the agreement of a speaker added by hand, and the four added sentences of the permission text. All people are invented. */
class PublishAgreementTest extends TestCase
{
    use MakesMyLectures;
    use MakesProgram;
    use RefreshDatabase;

    private const LINE = "The speaker's agreement to publish is missing.";

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->makeTeam();
    }

    /** @return array<string, string> */
    private function form(array $override = []): array
    {
        return $override + [
            'title' => 'An invented lecture', 'description' => 'An invented description.', 'level' => 'Master',
            'format' => LectureProposal::FORMATS[0], 'name' => 'Zora Invented', 'email' => 'zora@example.test',
            'start_step' => '3', 'publish_agreed' => '1',
        ];
    }

    private function add(array $override = [])
    {
        return $this->actingAs($this->team)->post('/admin/teaching/proposals', $this->form($override));
    }

    /** A hand-added proposal at "Scheduled" with the first lecture as its date. */
    private function manual(LectureSeries $series, ?string $agreedAt, int $number = 1): LectureProposal
    {
        $proposal = $this->scheduled($series, $number, [
            'source' => LectureProposal::SOURCE_MANUAL, 'publish_agreed_at' => $agreedAt,
            'name' => 'Hand Added', 'title' => 'A hand-added lecture', 'description' => 'An invented description.', 'level' => 'Master',
        ]);

        return $proposal;
    }

    public function test_the_form_has_the_box_and_it_is_not_ticked(): void
    {
        $page = $this->actingAs($this->team)->get('/admin/teaching/proposals/new')->assertOk()
            ->assertSee('The speaker agreed that name, title and description are published.')->getContent();

        $this->assertMatchesRegularExpression('/<input type="checkbox" id="p-publish_agreed" name="publish_agreed" value="1"\s*>/', $page);
    }

    public function test_the_box_is_required_and_nothing_is_stored_without_it(): void
    {
        $values = $this->form();
        unset($values['publish_agreed']);

        $this->actingAs($this->team)->post('/admin/teaching/proposals', $values)
            ->assertRedirect('/admin/teaching/proposals/new')
            ->assertSessionHasErrors(['publish_agreed' => 'Confirm that the speaker agreed to the publication.']);
        $this->assertSame(0, LectureProposal::count());

        // Any other value is refused too.
        $this->add(['publish_agreed' => '0'])->assertSessionHasErrors('publish_agreed');
        $this->add(['publish_agreed' => 'yes'])->assertSessionHasErrors('publish_agreed');
        $this->assertSame(0, LectureProposal::count());
    }

    public function test_the_error_shows_next_to_the_box_and_the_typed_values_stay(): void
    {
        $values = $this->form(['title' => 'A title that stays']);
        unset($values['publish_agreed']);

        $this->actingAs($this->team)->from('/admin/teaching/proposals/new')->post('/admin/teaching/proposals', $values);

        $this->actingAs($this->team)->get('/admin/teaching/proposals/new')->assertOk()
            ->assertSee('Confirm that the speaker agreed to the publication.')->assertSee('A title that stays');
    }

    public function test_the_time_is_stored_with_the_proposal(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:30:15', 'UTC'));

        $this->add()->assertSessionHasNoErrors();

        $proposal = LectureProposal::sole();
        $this->assertSame('manual', $proposal->source);
        $this->assertSame('2026-12-10 09:30:15', $proposal->publish_agreed_at->format('Y-m-d H:i:s'));
        $this->assertFalse($proposal->publishAgreementMissing());
        Carbon::setTestNow();
    }

    public function test_a_duplicate_confirmation_keeps_the_box_ticked(): void
    {
        $this->add();
        $second = $this->add();

        $second->assertRedirect('/admin/teaching/proposals/new')->assertSessionHas('duplicate');
        $this->assertTrue(session()->hasOldInput('publish_agreed'));
    }

    public function test_a_proposal_sent_through_the_form_counts_as_agreed_by_sending(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 11:00:00', 'UTC'));

        $this->post('/teaching/propose', [
            'title' => 'An invented lecture on team play', 'description' => 'An invented description of the lecture.',
            'level' => 'Master', 'format' => 'Lecture, 45 minutes', 'name' => 'Ada Beispiel', 'email' => 'ada@example.test',
        ])->assertSessionHasNoErrors();

        $proposal = LectureProposal::sole();
        $this->assertSame('form', $proposal->source);
        $this->assertSame('2026-12-10 11:00:00', $proposal->publish_agreed_at->format('Y-m-d H:i:s'));
        $this->assertFalse($proposal->publishAgreementMissing());
        Carbon::setTestNow();
    }

    public function test_a_hand_added_proposal_without_agreement_is_left_out_of_the_publication(): void
    {
        $series = $this->seriesWithLectures();
        $this->manual($series, null);

        $this->assertFalse(ProgramPlan::differs(LectureSeries::findOrFail($series->id), now()));
        $this->publishProgram($series)->assertSessionHas('status', ProgramPlan::NOTHING);

        $lecture = $this->lectureOf($series, 1);
        $this->assertNull($lecture->public_title);
        $this->assertNull($lecture->public_speaker);
        $this->assertNull($lecture->public_proposal_id);
    }

    public function test_a_hand_added_proposal_with_agreement_is_published(): void
    {
        $series = $this->seriesWithLectures();
        $proposal = $this->manual($series, '2026-12-10 09:00:00');

        $this->publishProgram($series)->assertSessionHas('status', ProgramPlan::DONE);

        $lecture = $this->lectureOf($series, 1);
        $this->assertSame(['A hand-added lecture', 'Hand Added', $proposal->id], [$lecture->public_title, $lecture->public_speaker, (int) $lecture->public_proposal_id]);
    }

    public function test_a_form_proposal_publishes_as_before(): void
    {
        $series = $this->seriesWithLectures();
        // A form proposal counts as agreed, also when the column is empty (a row that was not backfilled).
        $proposal = $this->scheduled($series, 1, ['publish_agreed_at' => null, 'name' => 'Form Sender', 'title' => 'A form lecture', 'description' => 'An invented description.', 'level' => 'Master']);

        $this->publishProgram($series)->assertSessionHas('status', ProgramPlan::DONE);

        $lecture = $this->lectureOf($series, 1);
        $this->assertSame(['A form lecture', 'Form Sender', $proposal->id], [$lecture->public_title, $lecture->public_speaker, (int) $lecture->public_proposal_id]);
    }

    public function test_only_the_speaker_without_agreement_is_left_out_when_others_are_published(): void
    {
        $series = $this->seriesWithLectures();
        $hand = $this->manual($series, null, 1);
        $form = $this->scheduled($series, 2, ['name' => 'Form Sender', 'title' => 'A form lecture', 'description' => 'd', 'level' => 'Master']);

        $this->publishProgram($series)->assertSessionHas('status', ProgramPlan::DONE);

        $this->assertNull($this->lectureOf($series, 1)->public_title);
        $this->assertSame($form->id, (int) $this->lectureOf($series, 2)->public_proposal_id);
        $this->assertSame(1, TeachingLog::where('action', 'program_published')->count());
        Mail::assertSent(ProposalNews::class, 1);
        Mail::assertSent(ProposalNews::class, fn ($mail) => $mail->hasTo($form->email));
        Mail::assertNotSent(ProposalNews::class, fn ($mail) => $mail->hasTo($hand->email));
    }

    public function test_a_public_lecture_loses_its_speaker_when_the_proposal_has_no_agreement(): void
    {
        $series = $this->seriesWithLectures();
        $proposal = $this->scheduled($series, 1, ['name' => 'Zora Publicname', 'title' => 'A public title', 'description' => 'd', 'level' => 'Master']);
        $this->publishProgram($series)->assertSessionHas('status', ProgramPlan::DONE);
        $this->assertSame('Zora Publicname', $this->lectureOf($series, 1)->public_speaker);

        // The proposal becomes a hand-added one without agreement.
        $proposal->forceFill(['source' => LectureProposal::SOURCE_MANUAL, 'publish_agreed_at' => null])->save();

        $this->assertTrue(ProgramPlan::differs(LectureSeries::findOrFail($series->id), now()));
        $html = $this->actingAs($this->team)->get('/admin/teaching/program?year=2031&preview=1')->assertOk()->getContent();
        $this->assertStringContainsString('10 September 2031: Invented topic 1, speaker to be announced', $html);
        $this->assertStringNotContainsString('Zora Publicname', explode('<div class="x-table">', explode('Preview: the public list after publishing', $html)[1])[0]);

        $this->publishProgram($series)->assertSessionHas('status', ProgramPlan::DONE);

        $lecture = $this->lectureOf($series, 1);
        $this->assertNull($lecture->public_title);
        $this->assertNull($lecture->public_speaker);
        $this->assertNull($lecture->public_proposal_id);
    }

    public function test_the_preview_and_the_table_say_the_agreement_is_missing_and_show_no_name(): void
    {
        $series = $this->seriesWithLectures();
        $this->manual($series, null);

        $html = $this->actingAs($this->team)->get('/admin/teaching/program?year=2031&preview=1')->assertOk()->getContent();

        $this->assertStringContainsString('Preview: the public list after publishing', $html);
        $this->assertStringContainsString('10 September 2031: Invented topic 1, speaker to be announced', $html);
        // In the preview and in the table.
        $this->assertGreaterThanOrEqual(2, substr_count($html, htmlspecialchars(self::LINE, ENT_QUOTES)));
        $this->assertStringContainsString('Preview the public list', $html);
        $this->assertStringNotContainsString('Publish the program', $html);
    }

    public function test_the_program_page_shows_no_line_when_everything_has_its_agreement(): void
    {
        $series = $this->seriesWithLectures();
        $this->manual($series, '2026-12-10 09:00:00');
        $this->scheduled($series, 2, []);

        $html = $this->actingAs($this->team)->get('/admin/teaching/program?year=2031&preview=1')->assertOk()->getContent();

        $this->assertStringNotContainsString(htmlspecialchars(self::LINE, ENT_QUOTES), $html);
    }

    public function test_the_date_page_says_the_agreement_is_missing(): void
    {
        $series = $this->seriesWithLectures();
        $without = $this->manual($series, null, 1);
        $with = $this->manual($series, '2026-12-10 09:00:00', 2);
        $form = $this->scheduled($series, 3, ['publish_agreed_at' => null]);

        $this->actingAs($this->team)->get('/admin/teaching/proposals/'.$without->id)->assertOk()->assertSee(self::LINE);
        $this->actingAs($this->team)->get('/admin/teaching/proposals/'.$with->id)->assertOk()->assertDontSee(self::LINE);
        $this->actingAs($this->team)->get('/admin/teaching/proposals/'.$form->id)->assertOk()->assertDontSee(self::LINE);
    }

    public function test_the_public_pages_never_show_the_speaker_without_agreement(): void
    {
        $series = $this->seriesWithLectures();
        $this->manual($series, null);
        $this->publishProgram($series);

        $this->app->make('auth')->forgetGuards();
        $this->get('/teaching')->assertOk()->assertDontSee('Hand Added')->assertDontSee('A hand-added lecture');
        $this->get('/events')->assertOk()->assertDontSee('Hand Added');
    }

    public function test_a_wrong_role_cannot_add_a_proposal_with_or_without_the_box(): void
    {
        $member = User::factory()->withRoles(Role::Editor)->create();

        $this->actingAs($member)->post('/admin/teaching/proposals', $this->form())->assertForbidden();

        $this->assertSame(0, LectureProposal::count());
    }

    public function test_the_four_sentences_are_in_the_draft_and_the_approved_version_is_set(): void
    {
        $this->assertSame('b-2026-12-21', PermissionTexts::VERSION); // set when the board approved the texts in R3-27
        $this->assertSame([
            'Your name and the title of your lecture appear in the public program.',
            'If you withdraw the permission for the recording, the teaching unit goes offline at once.',
            'A video on YouTube or Twitch stays there until it is taken down there.',
            'If you withdraw both slide permissions, the slides are deleted.',
        ], PermissionTexts::EFFECTS);
    }

    public function test_my_lectures_shows_the_sentences_under_the_permissions(): void
    {
        [$proposal, $token] = $this->proposalWithToken(['step' => 3]);

        $page = $this->get('/teaching/my-lectures/'.$token)->assertOk();

        foreach (PermissionTexts::EFFECTS as $sentence) {
            $page->assertSee($sentence);
        }
        $page->assertSee(PermissionTexts::NOT_CALLED_BACK);
    }

    public function test_the_admin_form_shows_the_same_sentences(): void
    {
        $unit = TeachingUnit::factory()->recordingOnly()->create();

        $page = $this->actingAs($this->team)->get('/admin/teaching/units/'.$unit->id)->assertOk();

        foreach (PermissionTexts::EFFECTS as $sentence) {
            $page->assertSee($sentence);
        }
    }
}
