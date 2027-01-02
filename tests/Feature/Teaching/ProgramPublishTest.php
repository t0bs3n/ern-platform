<?php

namespace Tests\Feature\Teaching;

use App\Models\LectureProposal;
use App\Models\LectureSeries;
use App\Models\SeriesLecture;
use App\Models\TeachingLog;
use App\Models\User;
use App\Teaching\ProgramPlan;
use App\Teaching\ProposalLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** R3-21: "Publish the program" and the notice, the preview and the table above it. All people are invented. */
class ProgramPublishTest extends TestCase
{
    use MakesMyLectures;
    use MakesProgram;
    use RefreshDatabase;

    private const NAME = 'Zora Publicname';

    private const TITLE = 'An invented public lecture';

    protected function setUp(): void
    {
        parent::setUp();
        // The calendar files carry the time they were made (DTSTAMP): a frozen clock keeps "before" and "after" comparable.
        $this->freezeSecond();
        Mail::fake();
        $this->makeTeam();
    }

    private function speaker(LectureSeries $series, int $number = 1, array $attrs = []): LectureProposal
    {
        return $this->scheduled($series, $number, $attrs + ['name' => self::NAME, 'title' => self::TITLE, 'description' => 'An invented description.', 'level' => 'Master']);
    }

    private function program(int $year = 2031): string
    {
        return $this->actingAs($this->team)->get('/admin/teaching/program?year='.$year)->assertOk()->getContent();
    }

    /** @return array<string, string> The public side of the Teaching page, the lecture pages, the events list and the calendar files. */
    private function publicPages(int $year = 2031): array
    {
        // Visitors, not the signed-in team member of the earlier request.
        $this->app->make('auth')->forgetGuards();

        return [
            'teaching' => $this->get('/teaching')->assertOk()->getContent(),
            'lecture' => $this->get('/teaching/series/'.$year.'/1')->assertOk()->getContent(),
            'events' => $this->get('/events')->assertOk()->getContent(),
            'feed' => $this->get('/events.ics')->assertOk()->getContent(),
            'single' => $this->get('/teaching/series/'.$year.'/1.ics')->assertOk()->getContent(),
        ];
    }

    public function test_the_notice_says_the_program_matches_when_nothing_is_scheduled(): void
    {
        $this->seriesWithLectures();

        $html = $this->program();

        $this->assertStringContainsString('The public program matches this plan', $html);
        $this->assertStringContainsString('What you see here is what visitors see on the Teaching page and in the events calendar.', $html);
        $this->assertStringContainsString('See it on the Teaching page', $html);
        $this->assertStringNotContainsString('Publish the program', $html);
        $this->assertStringContainsString('Open slot: Invented topic 1', $html);
        $this->assertStringContainsString('To be found', $html);
    }

    /** R1-95: an open series without a scheduled speaker has no difference, and visitors still see nothing of it. */
    public function test_an_unpublished_series_is_never_called_public(): void
    {
        $this->seriesWithLectures(2031, 3, false);

        $html = $this->program();

        $this->assertStringContainsString('Nothing is public yet', $html);
        $this->assertStringContainsString('Visitors see this plan when you publish the series.', $html);
        $this->assertSame(3, substr_count($html, '<td>Not yet </td>'));
        foreach (['The public program matches this plan', 'What you see here is what visitors see', 'See it on the Teaching page', '<td>Yes </td>'] as $wrong) {
            $this->assertStringNotContainsString($wrong, $html);
        }
    }

    public function test_the_notice_says_the_draft_differs_and_the_table_shows_the_speaker(): void
    {
        $series = $this->seriesWithLectures();
        $proposal = $this->speaker($series, 2, ['owner_id' => $this->team->id]);

        $html = $this->program();

        $this->assertStringContainsString('The draft differs from the public program', $html);
        $this->assertStringContainsString('Visitors still see the published version. Check the preview, then publish.', $html);
        $this->assertStringContainsString('The speakers of newly listed lectures get an e-mail, nobody else.', $html);
        $this->assertStringContainsString('>Publish the program</button>', $html);
        $this->assertStringContainsString('Preview the public list', $html);
        $this->assertStringContainsString('action="'.url('/admin/teaching/program/series/'.$series->id.'/publish-program').'"', $html);
        $this->assertStringContainsString('value="'.$this->fingerprint($series).'"', $html);
        foreach (['<th>Date</th>', '<th>Lecture</th>', '<th>Speaker</th>', '<th>ERN owner</th>', '<th>Step</th>', '<th>Public</th>', self::TITLE, self::NAME, e($this->team->full_name), 'Scheduled', '<strong>Draft only</strong>'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        $this->assertStringContainsString('href="'.url('/admin/teaching/proposals/'.$proposal->id).'"', $html);
        $this->assertStringContainsString('A proposal enters the draft when it is scheduled. Its date is set in the proposal.', $html);
    }

    public function test_a_draft_series_cannot_be_published_from_the_notice(): void
    {
        $series = $this->seriesWithLectures(2031, 3, false);
        $this->speaker($series, 1);

        $html = $this->program();

        $this->assertStringContainsString('The draft differs from the public program', $html);
        $this->assertStringContainsString('Publish the series first, then the program.', $html);
        $this->assertStringNotContainsString('publish-program', $html);
    }

    public function test_the_preview_lists_the_draft_and_changes_nothing_public(): void
    {
        $series = $this->seriesWithLectures();
        $this->speaker($series, 1);
        $before = $this->publicPages();
        $plain = $this->program();
        $this->assertStringNotContainsString('Preview: the public list after publishing', $plain);

        $html = $this->actingAs($this->team)->get('/admin/teaching/program?year=2031&preview=1')->assertOk()->getContent();

        $this->assertStringContainsString('Preview: the public list after publishing', $html);
        $this->assertMatchesRegularExpression('/10 September 2031: <strong>'.self::TITLE.'<\/strong>, '.self::NAME.'/', $html);
        $this->assertStringContainsString('17 September 2031: Invented topic 2, speaker to be announced', $html);
        $this->assertStringContainsString('aria-current="true"', $html);
        $this->assertSame($before, $this->publicPages());
        $this->assertNull($this->lectureOf($series, 1)->public_title);
        $this->assertSame(0, TeachingLog::where('action', 'program_published')->count());
        foreach ($before as $page) {
            $this->assertStringNotContainsString(self::NAME, $page);
        }
    }

    public function test_the_preview_shows_nothing_when_the_program_matches(): void
    {
        $this->seriesWithLectures();

        $this->assertStringNotContainsString('Preview: the public list after publishing', $this->actingAs($this->team)->get('/admin/teaching/program?year=2031&preview=1')->getContent());
    }

    public function test_publishing_copies_title_name_description_and_level(): void
    {
        $series = $this->seriesWithLectures();
        $proposal = $this->speaker($series, 1);

        $this->publishProgram($series)->assertRedirect('/admin/teaching/program?year=2031')
            ->assertSessionHas('status', 'Published. The Teaching page and the events calendar show the new program.');

        $lecture = $this->lectureOf($series, 1);
        $this->assertSame([self::TITLE, self::NAME, 'An invented description.', 'Master', $proposal->id], [$lecture->public_title, $lecture->public_speaker, $lecture->public_description, $lecture->public_level, (int) $lecture->public_proposal_id]);
        $this->assertNull($this->lectureOf($series, 2)->public_title);
        $this->assertNull($this->lectureOf($series, 2)->public_proposal_id);
        $html = $this->program();
        $this->assertStringContainsString('The public program matches this plan', $html);
        $this->assertStringNotContainsString('Draft only', $html);
    }

    public function test_publishing_clears_an_open_slot(): void
    {
        $series = $this->seriesWithLectures();
        SeriesLecture::query()->whereKey($this->lectureOf($series, 3)->id)->update([
            'public_title' => 'Old title', 'public_speaker' => 'Old Speaker', 'public_description' => 'Old.', 'public_level' => 'Master',
        ]);
        $this->assertStringContainsString('The draft differs', $this->program());

        $this->publishProgram($series)->assertSessionHas('status', ProgramPlan::DONE);

        $lecture = $this->lectureOf($series, 3);
        $this->assertSame([null, null, null, null, null], [$lecture->public_title, $lecture->public_speaker, $lecture->public_description, $lecture->public_level, $lecture->public_proposal_id]);
    }

    public function test_later_changes_to_a_proposal_stay_private_until_the_next_publication(): void
    {
        $series = $this->seriesWithLectures();
        $proposal = $this->speaker($series, 1);
        $this->publishProgram($series);

        LectureProposal::query()->whereKey($proposal->id)->update(['title' => 'A changed invented title', 'name' => 'Zora Newname']);

        $html = $this->program();
        $this->assertStringContainsString('The draft differs from the public program', $html);
        $this->assertStringContainsString('<strong>Draft only</strong>', $html);
        $public = $this->publicPages();
        $this->assertStringContainsString(self::TITLE, $public['lecture']);
        $this->assertStringContainsString(self::NAME, $public['lecture']);
        $this->assertStringNotContainsString('A changed invented title', $public['lecture'].$public['teaching']);
        $this->assertStringNotContainsString('Zora Newname', $public['lecture'].$public['teaching']);

        $this->publishProgram($series)->assertSessionHas('status', ProgramPlan::DONE);

        $public = $this->publicPages();
        $this->assertStringContainsString('A changed invented title', $public['lecture']);
        $this->assertStringContainsString('Zora Newname', $public['lecture']);
        $this->assertSame('A changed invented title', $this->lectureOf($series, 1)->public_title);
    }

    public function test_an_unscheduled_speaker_disappears_when_published(): void
    {
        $series = $this->seriesWithLectures();
        $proposal = $this->speaker($series, 1);
        $this->publishProgram($series);
        $this->setDate($proposal, null);

        $this->assertStringContainsString('The draft differs from the public program', $this->program());
        $this->assertStringContainsString(self::NAME, $this->publicPages()['lecture']);

        $this->publishProgram($series);

        $lecture = $this->lectureOf($series, 1);
        $this->assertNull($lecture->public_speaker);
        $this->assertNull($lecture->public_proposal_id);
        $this->assertStringNotContainsString(self::NAME, $this->publicPages()['lecture']);
        $this->assertStringContainsString('Invented topic 1', $this->publicPages()['lecture']);
    }

    public function test_a_deleted_proposal_of_a_future_lecture_is_cleared_when_published(): void
    {
        $series = $this->seriesWithLectures();
        $proposal = $this->speaker($series, 1);
        $this->publishProgram($series);
        $proposal->delete();

        $this->assertNull($this->lectureOf($series, 1)->public_proposal_id);
        $this->assertNotNull($this->lectureOf($series, 1)->public_speaker);
        $this->assertStringContainsString('The draft differs from the public program', $this->program());

        $this->publishProgram($series)->assertSessionHas('status', ProgramPlan::DONE);

        $this->assertNull($this->lectureOf($series, 1)->public_speaker);
        $this->assertNull($this->lectureOf($series, 1)->public_title);
    }

    public function test_a_past_lecture_keeps_its_public_copy_after_its_proposal_is_deleted(): void
    {
        $series = $this->seriesWithLectures();
        $proposal = $this->speaker($series, 1);
        $this->publishProgram($series);
        SeriesLecture::query()->whereKey($this->lectureOf($series, 1)->id)->update(['starts_at' => '2020-09-09 14:00:00']);
        // The real deletion by rule (R3-26): its lecture took place more than 12 months ago.
        $this->artisan('ern:delete-old-proposals')->assertSuccessful();
        $this->assertNull(LectureProposal::find($proposal->id));

        $html = $this->program();
        $this->assertStringContainsString('The public program matches this plan', $html);
        $this->assertStringContainsString('Took place', $html);

        $this->speaker($series, 2, ['name' => 'Ola Otherperson']);
        $this->publishProgram($series)->assertSessionHas('status', ProgramPlan::DONE);

        $this->assertSame(self::NAME, $this->lectureOf($series, 1)->public_speaker);
        $this->assertSame(self::TITLE, $this->lectureOf($series, 1)->public_title);
        $this->assertSame('Ola Otherperson', $this->lectureOf($series, 2)->public_speaker);
    }

    public function test_publishing_a_draft_series_is_refused(): void
    {
        $series = $this->seriesWithLectures(2031, 3, false);
        $this->speaker($series, 1);

        $this->publishProgram($series)->assertSessionHasErrors(['series' => 'Publish the series first.']);

        $this->assertNull($this->lectureOf($series, 1)->public_speaker);
        $this->assertSame(0, TeachingLog::where('action', 'program_published')->count());
        Mail::assertNothingSent();
    }

    public function test_a_stale_plan_is_refused_and_nothing_is_written(): void
    {
        $series = $this->seriesWithLectures();
        $this->speaker($series, 1);
        $seen = $this->fingerprint($series);
        $this->speaker($series, 2, ['name' => 'Ola Latecomer']);

        $this->publishProgram($series, $seen)->assertSessionHasErrors(['series' => 'The draft changed in the meantime. Check the preview again, then publish.']);

        $this->assertNull($this->lectureOf($series, 1)->public_speaker);
        $this->assertNull($this->lectureOf($series, 2)->public_speaker);
        Mail::assertNothingSent();
    }

    public function test_a_missing_or_forged_plan_is_refused(): void
    {
        $series = $this->seriesWithLectures();
        $this->speaker($series, 1);
        $address = '/admin/teaching/program/series/'.$series->id.'/publish-program';

        foreach ([[], ['plan' => 'short'], ['plan' => ['x']], ['plan' => str_repeat('a', 64)]] as $body) {
            $this->actingAs($this->team)->post($address, $body)->assertSessionHasErrors(['series' => ProgramPlan::STALE]);
        }

        $this->assertNull($this->lectureOf($series, 1)->public_speaker);
    }

    public function test_publishing_without_changes_says_nothing_changed(): void
    {
        $series = $this->seriesWithLectures();
        $this->speaker($series, 1);
        $this->publishProgram($series);
        $logs = TeachingLog::where('action', 'program_published')->count();

        $this->publishProgram($series)->assertSessionHas('status', 'Nothing changed: the public program matches this plan.');

        $this->assertSame($logs, TeachingLog::where('action', 'program_published')->count());
    }

    public function test_my_lectures_says_not_public_yet_until_published(): void
    {
        $series = $this->seriesWithLectures();
        $proposal = $this->speaker($series, 1);
        $token = ProposalLink::issue($proposal);
        $member = User::factory()->create();
        $proposal->forceFill(['user_id' => $member->id])->save();

        $private = $this->get('/teaching/my-lectures/'.$token)->assertOk()->getContent();
        $this->assertStringContainsString(', not public yet.', $private);
        $this->assertStringContainsString(', not public yet.', $this->actingAs($member)->get('/teaching/my-lectures')->assertOk()->getContent());

        $this->publishProgram($series);

        $private = $this->get('/teaching/my-lectures/'.$token)->assertOk()->getContent();
        $this->assertStringContainsString('Your date: ', $private);
        $this->assertStringNotContainsString('not public yet', $private);
        $this->assertStringNotContainsString('not public yet', $this->actingAs($member)->get('/teaching/my-lectures')->getContent());
    }

    public function test_the_public_pages_show_the_speaker_only_after_publishing(): void
    {
        $series = $this->seriesWithLectures();
        $this->speaker($series, 1);
        foreach ($this->publicPages() as $page) {
            $this->assertStringNotContainsString(self::NAME, $page);
            $this->assertStringNotContainsString(self::TITLE, $page);
        }
        $this->assertStringContainsString('Speaker to be announced', $this->publicPages()['lecture']);

        $this->publishProgram($series);

        $pages = $this->publicPages();
        $this->assertStringContainsString(self::NAME, $pages['teaching']);
        $this->assertStringContainsString(self::TITLE, $pages['teaching']);
        $this->assertStringContainsString(self::NAME, $pages['lecture']);
        $this->assertStringContainsString('An invented description.', $pages['lecture']);
        $this->assertStringContainsString(self::TITLE, $pages['events']);
    }

    public function test_the_speaker_is_never_in_the_events_list_or_a_calendar_file(): void
    {
        $series = $this->seriesWithLectures();
        $this->speaker($series, 1);
        $this->publishProgram($series);

        $pages = $this->publicPages();

        foreach (['events', 'feed', 'single'] as $key) {
            $this->assertStringNotContainsString(self::NAME, $pages[$key], $key);
        }
        $this->assertStringContainsString('Lecture 1: '.self::TITLE, $pages['feed']);
    }

    public function test_published_text_with_markup_is_escaped_and_the_calendar_file_stays_valid(): void
    {
        $evil = '<script>alert(1)</script>';
        $series = $this->seriesWithLectures();
        $this->speaker($series, 1, ['title' => 'Title '.$evil, 'name' => 'Name '.$evil, 'description' => 'Desc '.$evil]);
        $this->actingAs($this->team)->get('/admin/teaching/program?year=2031&preview=1')->assertDontSee($evil, false)->assertSee('Title &lt;script&gt;alert(1)&lt;/script&gt;', false);
        $proposal = LectureProposal::query()->latest('id')->firstOrFail();
        $this->actingAs($this->team)->get('/admin/teaching/proposals/'.$proposal->id)->assertDontSee($evil, false);

        $this->publishProgram($series);

        $this->assertStringNotContainsString($evil, $this->program());
        foreach (['teaching', 'lecture'] as $key) {
            $this->assertStringNotContainsString($evil, $this->publicPages()[$key], $key);
        }
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $this->publicPages()['lecture']);

        // A title with a line break must not add lines to the calendar file.
        LectureProposal::query()->whereKey($proposal->id)->update(['title' => "Break\r\nBEGIN:VEVENT\r\nSUMMARY:Injected"]);
        $this->publishProgram($series);
        foreach (['feed', 'single'] as $key) {
            $file = $this->publicPages()[$key];
            $this->assertStringNotContainsString("\r\nBEGIN:VEVENT\r\nSUMMARY:Injected", $file, $key);
            $this->assertStringNotContainsString("\r\nSUMMARY:Injected", $file, $key);
        }
    }

    public function test_back_to_draft_is_refused_after_publishing_a_speaker(): void
    {
        $series = $this->seriesWithLectures();
        $this->speaker($series, 1);
        $this->publishProgram($series);

        $this->actingAs($this->team)->post('/admin/teaching/program/series/'.$series->id.'/draft')
            ->assertSessionHasErrors(['series' => 'A lecture of this series has a public speaker, so the series stays published.']);

        $this->assertTrue(LectureSeries::find($series->id)->isPublished());
    }

    public function test_the_log_line_holds_counts_only(): void
    {
        $series = $this->seriesWithLectures();
        $this->speaker($series, 1);
        $this->speaker($series, 2, ['name' => 'Ola Secondname', 'title' => 'A second invented title']);

        $this->publishProgram($series);

        $line = TeachingLog::where('action', 'program_published')->sole();
        $this->assertSame('2031: 2 changed, 2 newly listed', $line->detail);
        $this->assertSame($this->team->id, (int) $line->actor_id);
        $this->assertNull($line->lecture_proposal_id);
        $dump = json_encode(TeachingLog::all()->toArray());
        foreach ([self::NAME, self::TITLE, 'Ola', 'second invented', '@', 'http', 'An invented description'] as $needle) {
            $this->assertStringNotContainsString($needle, $dump, $needle);
        }
    }

    public function test_only_the_lectures_ahead_are_written(): void
    {
        $series = $this->seriesWithLectures();
        SeriesLecture::query()->whereKey($this->lectureOf($series, 1)->id)->update(['starts_at' => '2020-09-09 14:00:00', 'public_title' => 'Old past title', 'public_speaker' => 'Past Speaker']);
        $this->speaker($series, 2);

        $this->publishProgram($series);

        $this->assertSame('Old past title', $this->lectureOf($series, 1)->public_title);
        $this->assertSame('Past Speaker', $this->lectureOf($series, 1)->public_speaker);
        $this->assertSame(self::NAME, $this->lectureOf($series, 2)->public_speaker);
    }

    public function test_a_proposal_that_is_not_listed_any_more_is_not_in_the_draft(): void
    {
        $series = $this->seriesWithLectures();
        $proposal = $this->speaker($series, 1);
        // Held by a lecture but without a date step or with an outcome: the plan counts it as an open slot.
        LectureProposal::query()->whereKey($proposal->id)->update(['outcome' => 'deferred', 'outcome_at' => now()]);

        $this->assertStringContainsString('The public program matches this plan', $this->program());
        $this->publishProgram($series)->assertSessionHas('status', ProgramPlan::NOTHING);
        $this->assertNull($this->lectureOf($series, 1)->public_speaker);
    }
}
