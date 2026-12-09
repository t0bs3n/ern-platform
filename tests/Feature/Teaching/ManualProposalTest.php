<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Mail\MyLecturesLink;
use App\Mail\ProposalAdded;
use App\Models\LectureProposal;
use App\Models\LectureSeries;
use App\Models\TeachingLog;
use App\Models\User;
use App\Teaching\ProposalLink;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R3-20: add a proposal by hand. All people are invented. */
class ManualProposalTest extends TestCase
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

    /** @return array<string, string> A valid form. */
    private function form(array $override = []): array
    {
        return $override + [
            'title' => 'An invented lecture', 'description' => 'An invented description.', 'level' => 'Master',
            'format' => LectureProposal::FORMATS[0], 'name' => 'Zora Invented', 'email' => 'zora@example.test',
            'start_step' => '2', 'publish_agreed' => '1',
        ];
    }

    private function add(array $override = [])
    {
        return $this->actingAs($this->team)->post('/admin/teaching/proposals', $this->form($override));
    }

    private function tokenOf(string $url): string
    {
        return substr($url, strlen(rtrim((string) config('app.url'), '/').'/teaching/my-lectures/'));
    }

    /** The token in the one e-mail that was sent. */
    private function sentToken(): string
    {
        $sent = Mail::sent(ProposalAdded::class);
        $this->assertCount(1, $sent);

        return $this->tokenOf($sent->first()->link);
    }

    /** @return array<string, array{int}> */
    public static function startSteps(): array
    {
        return ['Proposed' => [0], 'Selected' => [2], 'Scheduled' => [3]];
    }

    #[DataProvider('startSteps')]
    public function test_created_at_the_chosen_step(int $step): void
    {
        $series = LectureSeries::factory()->create(['year' => 2087]);

        $this->add([
            'start_step' => (string) $step, 'lecture_series_id' => (string) $series->id, 'title' => '  A spaced title  ',
            'name' => ' Zora Invented ', 'email' => ' Zora@Example.TEST ', 'expertise' => '   ', 'outcomes' => ' Outcome ',
        ])->assertSessionHasNoErrors()->assertRedirect('/admin/teaching/proposals/'.LectureProposal::firstOrFail()->id);

        $p = LectureProposal::firstOrFail();
        $this->assertSame('manual', $p->source);
        $this->assertSame($step, (int) $p->step);
        $this->assertNull($p->outcome);
        $this->assertNull($p->user_id);
        $this->assertNull($p->owner_id);
        $this->assertSame($series->id, (int) $p->lecture_series_id);
        $this->assertSame('A spaced title', $p->title);
        $this->assertSame('Zora Invented', $p->name);
        $this->assertSame('zora@example.test', $p->email);
        $this->assertNull($p->expertise);
        $this->assertSame('Outcome', $p->outcomes);
        $this->assertSame(64, strlen((string) $p->token_hash));
    }

    public function test_any_other_start_step_is_refused(): void
    {
        foreach (['1', '4', '7', 'x', '', ['2'], ['0', '3']] as $value) {
            $this->add(['start_step' => $value])->assertRedirect('/admin/teaching/proposals/new')->assertSessionHasErrors(['start_step' => 'Please choose one.']);
        }
        $this->assertSame(0, LectureProposal::count());
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_the_fields_use_the_rules_and_messages_of_the_proposal_form(): void
    {
        $this->add(['title' => '', 'description' => str_repeat('a', 2001), 'level' => 'Kindergarten', 'format' => '', 'name' => '', 'email' => 'not-an-address'])
            ->assertRedirect('/admin/teaching/proposals/new')
            ->assertSessionHasErrors([
                'title' => 'This field is needed.', 'description' => 'This is too long.', 'level' => 'Please choose one.',
                'format' => 'Please choose one.', 'name' => 'This field is needed.', 'email' => 'Enter an e-mail address, for example you@university.edu.',
            ]);
        $this->add(['email' => str_repeat('a', 250).'@example.test'])->assertSessionHasErrors(['email' => 'This is too long.']);
        $this->assertSame(0, LectureProposal::count());
        Mail::assertNothingSent();

        $this->actingAs($this->team)->get('/admin/teaching/proposals/new')->assertOk();
        $this->followingRedirects()->add(['title' => ''])->assertSee('Not saved.')->assertSee('This field is needed.');
    }

    public function test_an_unknown_series_is_refused(): void
    {
        $this->add(['lecture_series_id' => '99999'])->assertSessionHasErrors(['lecture_series_id' => 'Choose a series from the list.']);
        $this->add(['lecture_series_id' => 'abc'])->assertSessionHasErrors(['lecture_series_id' => 'Choose a series from the list.']);
        $this->assertSame(0, LectureProposal::count());
    }

    public function test_no_series_is_allowed_when_none_exists(): void
    {
        $this->actingAs($this->team)->get('/admin/teaching/proposals/new')->assertOk()->assertSee('No series');
        $this->add()->assertSessionHasNoErrors();
        $this->assertNull(LectureProposal::firstOrFail()->lecture_series_id);
    }

    public function test_the_form_defaults(): void
    {
        LectureSeries::factory()->create(['year' => 2086]);
        $open = LectureSeries::factory()->create(['year' => 2085, 'takes_proposals' => true]);
        LectureSeries::factory()->create(['year' => 2087]);

        $html = $this->actingAs($this->team)->get('/admin/teaching/proposals/new')->assertOk()
            ->assertSeeInOrder(['Autumn series 2087', 'Autumn series 2086', 'Autumn series 2085'])->getContent();
        $this->assertMatchesRegularExpression('/<option value="'.$open->id.'" selected>/', $html);
        $this->assertMatchesRegularExpression('/value="2"[^>]*checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/name="send_link"[^>]*checked/', $html);
        foreach (['2. The speaker', '4. On the platform', 'Send the speaker the link now', 'Check the address first. Anyone with the link can see and change this proposal.', 'Add the proposal'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('{!!', $html);
    }

    public function test_no_email_when_not_ticked(): void
    {
        $this->add()->assertSessionHas('status', 'Added. No e-mail was sent. Press “Make a new private link” when the speaker should get the link.');
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_the_email_when_ticked_goes_to_the_address_and_its_link_opens_my_lectures(): void
    {
        $this->add(['send_link' => '1', 'title' => 'A findable invented title', 'email' => 'Zora@Example.test'])
            ->assertSessionHas('status', 'Added. The speaker got an e-mail with the private link.');

        Mail::assertSent(ProposalAdded::class, 1);
        $mail = Mail::sent(ProposalAdded::class)->first();
        $this->assertTrue($mail->hasTo('zora@example.test'));
        $this->assertSame([['name' => null, 'address' => 'zora@example.test']], $mail->to);

        $token = $this->sentToken();
        $this->assertSame(LectureProposal::firstOrFail()->id, ProposalLink::find($token)->id);
        $this->app['auth']->forgetGuards();
        $this->get('/teaching/my-lectures/'.$token)->assertOk()->assertSee('A findable invented title');
    }

    public function test_the_email_is_sent_at_once_and_not_queued(): void
    {
        $this->assertNotInstanceOf(ShouldQueue::class, new ProposalAdded('https://example.test/x'));
        $this->add(['send_link' => '1']);
        Mail::assertNothingQueued();
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_a_failed_send_keeps_the_proposal_and_says_so(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP said no to zora@example.test'));
        $logged = [];
        Log::shouldReceive('warning')->andReturnUsing(function ($message, $context = []) use (&$logged) {
            $logged[] = [$message, $context];
        });

        $this->add(['send_link' => '1'])
            ->assertSessionHas('status', 'Added, but the e-mail could not be sent. Press “Make a new private link” to try again.')->assertSessionHasNoErrors();

        $this->assertSame(1, LectureProposal::count());
        $this->assertSame([['An e-mail from the Teaching tab could not be sent.', ['error' => \RuntimeException::class]]], $logged);
    }

    public function test_the_duplicate_warning_links_to_the_existing_proposal(): void
    {
        $existing = LectureProposal::factory()->create(['email' => 'zora@example.test', 'title' => 'An Invented   Lecture', 'outcome' => 'declined']);

        $this->add(['title' => ' an invented lecture ', 'email' => 'ZORA@example.test', 'send_link' => '1'])
            ->assertRedirect('/admin/teaching/proposals/new')->assertSessionHas('duplicate', $existing->id);
        $this->assertSame(1, LectureProposal::count());
        Mail::assertNothingSent();

        $page = $this->get('/admin/teaching/proposals/new')->assertOk()
            ->assertSee('A proposal with this e-mail address and this title exists already.')
            ->assertSee('Open the existing proposal')->assertSee('/admin/teaching/proposals/'.$existing->id, false)
            ->assertSee('To add it anyway, press “Add the proposal” again.')->assertSee('name="confirm_duplicate"', false);
        $page->assertSee('value="an invented lecture"', false);

        $this->add(['title' => ' an invented lecture ', 'email' => 'ZORA@example.test', 'confirm_duplicate' => (string) $existing->id])->assertSessionHasNoErrors();
        $this->assertSame(2, LectureProposal::count());
        $this->assertSame(1, TeachingLog::where('action', 'added')->count());
    }

    public function test_a_confirmation_only_counts_for_the_proposal_it_was_given_for(): void
    {
        $a = LectureProposal::factory()->create(['email' => 'zora@example.test', 'title' => 'Lecture A']);
        $b = LectureProposal::factory()->create(['email' => 'other@example.test', 'title' => 'Lecture B']);

        $this->add(['title' => 'Lecture A'])->assertSessionHas('duplicate', $a->id);
        $this->get('/admin/teaching/proposals/new')->assertSee('name="confirm_duplicate" value="'.$a->id.'"', false);
        $this->add(['title' => 'Lecture A', 'confirm_duplicate' => (string) $a->id])->assertSessionMissing('duplicate');
        $this->assertSame(3, LectureProposal::count());

        // The team member now changes the form to match proposal B and presses again with A's confirmation.
        $this->add(['title' => 'Lecture B', 'email' => 'other@example.test', 'confirm_duplicate' => (string) $a->id])
            ->assertRedirect('/admin/teaching/proposals/new')->assertSessionHas('duplicate', $b->id);
        $this->assertSame(3, LectureProposal::count());
        $this->get('/admin/teaching/proposals/new')->assertSee('name="confirm_duplicate" value="'.$b->id.'"', false);

        $this->add(['title' => 'Lecture B', 'email' => 'other@example.test', 'confirm_duplicate' => 'x'])->assertSessionHasErrors('confirm_duplicate');
        $this->assertSame(3, LectureProposal::count());
    }

    public function test_no_warning_for_the_same_address_with_another_title_or_another_address_with_the_same_title(): void
    {
        LectureProposal::factory()->create(['email' => 'zora@example.test', 'title' => 'An invented lecture']);

        $this->add(['title' => 'A different lecture'])->assertSessionMissing('duplicate');
        $this->add(['email' => 'other@example.test'])->assertSessionMissing('duplicate');
        $this->assertSame(3, LectureProposal::count());
    }

    public function test_one_added_log_line_without_personal_data(): void
    {
        $this->add(['start_step' => '3', 'send_link' => '1', 'title' => 'Secret title zq', 'name' => 'Secret Name zq', 'email' => 'secretzq@example.test']);

        $this->assertSame(1, TeachingLog::count());
        $line = TeachingLog::firstOrFail();
        $p = LectureProposal::firstOrFail();
        $this->assertSame('added', $line->action);
        $this->assertSame($this->team->id, (int) $line->actor_id);
        $this->assertSame($p->id, (int) $line->lecture_proposal_id);
        $this->assertSame('at 4', $line->detail);

        $token = $this->sentToken();
        $dump = json_encode(DB::table('teaching_log')->get());
        foreach (['Secret title zq', 'Secret Name zq', 'secretzq', $token] as $needle) {
            $this->assertStringNotContainsString($needle, $dump);
        }
        $this->assertStringNotContainsString($token, json_encode(DB::table('lecture_proposals')->get()));
    }

    public function test_the_token_is_never_in_the_session_the_flash_or_the_log(): void
    {
        config([
            'session.driver' => 'database',
            'logging.default' => 'buffer', 'logging.channels.buffer' => ['driver' => 'monolog', 'handler' => TestHandler::class],
        ]);

        $response = $this->add(['send_link' => '1']);
        $token = $this->sentToken();

        $this->assertStringNotContainsString($token, json_encode(session()->all()));
        $this->assertStringNotContainsString($token, (string) $response->headers->get('Location'));
        $this->assertStringNotContainsString($token, $response->getContent());
        $this->assertGreaterThan(0, DB::table('sessions')->count());
        $this->assertStringNotContainsString($token, json_encode(DB::table('sessions')->get()));
        $this->assertSame(0, DB::table('jobs')->count());
        $records = Log::channel('buffer')->getHandlers()[0]->getRecords();
        $this->assertCount(0, $records); // A successful save logs nothing to the application log.
        foreach ($records as $record) {
            $this->assertStringNotContainsString($token, json_encode($record->toArray()));
        }
        $this->get($response->headers->get('Location'))->assertOk()->assertDontSee($token);
    }

    public function test_markup_in_the_title_and_name_is_escaped(): void
    {
        $this->add(['title' => '<script>alert(1)</script>', 'name' => '<b>Bold Name</b>']);
        $id = LectureProposal::firstOrFail()->id;

        foreach (['/admin/teaching/proposals/'.$id, '/admin/teaching/proposals'] as $address) {
            $this->actingAs($this->team)->get($address)->assertOk()
                ->assertDontSee('<script>alert(1)</script>', false)->assertDontSee('<b>Bold Name</b>', false)
                ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
        }
    }

    public function test_the_list_has_the_add_button(): void
    {
        $this->actingAs($this->team)->get('/admin/teaching/proposals')->assertOk()->assertSee('No proposals yet.')
            ->assertSee('Add a proposal by hand')->assertSee('/admin/teaching/proposals/new', false);
        LectureProposal::factory()->create();
        $this->get('/admin/teaching/proposals')->assertSee('Add a proposal by hand');
    }

    public function test_the_detail_says_added_by_hand(): void
    {
        $this->add();
        $id = LectureProposal::firstOrFail()->id;
        $this->actingAs($this->team)->get('/admin/teaching/proposals/'.$id)->assertOk()->assertSee('Added by hand on')->assertDontSee('Sent on');
        $form = LectureProposal::factory()->create();
        $this->get('/admin/teaching/proposals/'.$form->id)->assertSee('Sent on')->assertDontSee('Added by hand on');
    }

    public function test_send_me_my_link_again_finds_a_hand_added_proposal(): void
    {
        $this->add(['title' => 'A hand added lecture']);
        $before = LectureProposal::firstOrFail()->token_hash;
        $this->app['auth']->forgetGuards();

        $this->post('/teaching/my-lectures/link', ['email' => 'zora@example.test'])->assertRedirect('/teaching/my-lectures');
        $this->assertNotSame($before, LectureProposal::firstOrFail()->token_hash);
        Mail::assertSent(MyLecturesLink::class, 1);
    }

    public function test_a_speaker_added_at_scheduled_sees_the_permissions_through_the_link(): void
    {
        $this->add(['start_step' => '3', 'send_link' => '1']);
        $token = $this->sentToken();
        $this->app['auth']->forgetGuards();

        $this->get('/teaching/my-lectures/'.$token)->assertOk()->assertSee('Give these permissions')->assertSee('perm_recording', false);
    }
}
