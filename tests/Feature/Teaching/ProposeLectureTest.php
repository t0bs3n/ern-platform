<?php

namespace Tests\Feature\Teaching;

use App\Mail\ProposalReceived;
use App\Models\LectureProposal;
use App\Models\LectureSeries;
use App\Models\SeriesLecture;
use App\Models\TeachingLog;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R3-14: the proposal form. All people and texts are invented. */
class ProposeLectureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    /** @return array<string, mixed> */
    private function valid(array $override = []): array
    {
        return $override + [
            'title' => 'An invented lecture on team play', 'description' => 'An invented description of the lecture.',
            'level' => 'Master', 'format' => 'Lecture, 45 minutes', 'name' => 'Ada Beispiel', 'email' => 'Ada.Beispiel@Example.test',
            'outcomes' => 'Explain one idea.', 'expertise' => 'Invented expertise.', 'availability' => 'October',
            'timezone_note' => 'Eastern Time', 'materials_offer' => 'Slides', 'support_wish' => 'Help with the quiz',
        ];
    }

    private function page(): string
    {
        return $this->get('/teaching/propose')->assertOk()->getContent();
    }

    private function takingSeries(array $attrs = [], bool $published = true): LectureSeries
    {
        $factory = LectureSeries::factory();

        return ($published ? $factory->published() : $factory)->create($attrs + ['year' => 2031, 'takes_proposals' => true]);
    }

    public function test_the_page_shows_the_form_with_the_mockup_wording(): void
    {
        $html = $this->page();

        $this->assertSame(1, substr_count($html, '<h1'));
        foreach ([
            'Propose a lecture', 'For the autumn series. Open to ERN members and to speakers from outside the network.',
            'Fields marked with', '1. The lecture', '2. You', '3. Materials and support',
            'Topic or working title', 'Short description', 'What is the lecture about, and why does it matter for students?',
            'Intended students', 'Format and length', 'What should students be able to do afterwards?',
            'Two or three learning outcomes. Rough notes are fine.', 'Name', 'E-mail address', 'placeholder="you@university.edu"',
            'Your expertise on the topic', 'Availability in autumn', 'For example: October, not on 20 October',
            'Your time zone', 'For example: Eastern Time', 'Materials you can contribute',
            'For example slides, a reading list, a case or an exercise.', 'Support you would like from ERN',
            'We use your details only for this proposal. If your lecture is selected, we publish your name, your institution, the title and the description in the program. See the <a href="'.url('/privacy').'">privacy policy</a>.',
            'Send the proposal', 'Lecture, 30 minutes plus discussion', 'Conversation or panel', 'Bachelor and Master', 'Doctoral',
            'maxlength="200"', 'maxlength="2000"',
        ] as $text) {
            $this->assertStringContainsString($text, $html, $text);
        }
    }

    public function test_the_steps_say_confirmation_by_email(): void
    {
        $html = $this->page();

        $this->assertStringContainsString('You receive a confirmation by e-mail, with a link to “My lectures”.', $html);
        $this->assertStringContainsString('If selected, we agree a date with you.', $html);
        $this->assertStringNotContainsString('speaker template', $html);
        $this->assertStringContainsString('You do not need a finished package', $html);
        $this->assertStringNotContainsString('copy of your proposal', $html);
    }

    public function test_the_page_is_not_stored_by_the_browser(): void
    {
        $this->get('/teaching/propose')->assertHeader('Cache-Control', 'no-store, private');
        $this->post('/teaching/propose', $this->valid());
        $this->get('/teaching/propose')->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_a_guest_proposal_is_stored_with_the_token_hash_only(): void
    {
        $this->post('/teaching/propose', $this->valid())->assertRedirect('/teaching/propose')->assertSessionHasNoErrors();

        $proposal = LectureProposal::sole();
        $this->assertNull($proposal->user_id);
        $this->assertSame('form', $proposal->source);
        $this->assertSame(0, $proposal->step);
        $this->assertNull($proposal->outcome);
        $this->assertSame('ada.beispiel@example.test', $proposal->email);
        $this->assertSame('Ada Beispiel', $proposal->name);
        $this->assertSame('An invented lecture on team play', $proposal->title);
        $this->assertSame('October', $proposal->availability);
        $this->assertNull($proposal->lecture_series_id);

        Mail::assertSent(ProposalReceived::class, function (ProposalReceived $mail) use ($proposal) {
            $token = basename($mail->link);
            $this->assertSame(hash('sha256', $token), $proposal->token_hash);
            // No column holds the token.
            foreach (DB::table('lecture_proposals')->first() as $value) {
                $this->assertStringNotContainsString($token, (string) $value);
            }

            return true;
        });
    }

    public function test_the_confirmation_goes_to_that_address_without_a_display_name(): void
    {
        $this->post('/teaching/propose', $this->valid(['name' => 'Ada <ada@evil.test>']));

        Mail::assertSent(ProposalReceived::class, function (ProposalReceived $mail) {
            $this->assertCount(1, $mail->to);
            $this->assertSame('ada.beispiel@example.test', $mail->to[0]['address']);
            $this->assertNull($mail->to[0]['name']);

            return true;
        });
        Mail::assertSentCount(1);
    }

    public function test_the_thank_you_card_shows_the_escaped_title_and_no_link(): void
    {
        $this->post('/teaching/propose', $this->valid(['title' => '<b>x</b>']));
        $token = null;
        Mail::assertSent(ProposalReceived::class, function (ProposalReceived $mail) use (&$token) {
            $token = basename($mail->link);

            return true;
        });

        $html = $this->get('/teaching/propose')->assertOk()->getContent();

        $this->assertStringContainsString('Thank you, your proposal is with the lecture team', $html);
        $this->assertStringContainsString('<strong>&lt;b&gt;x&lt;/b&gt;</strong>', $html);
        $this->assertStringContainsString('Status: Proposed. You hear from us by e-mail after the review.', $html);
        $this->assertStringNotContainsString('<b>x</b>', $html);
        $this->assertStringNotContainsString($token, $html);
        $this->assertStringNotContainsString('my-lectures/', $html);
        $this->assertStringNotContainsString('Send the proposal', $html);
    }

    public function test_the_token_is_not_in_the_session_or_the_jobs_table(): void
    {
        // The test setup uses the array driver, which has no table: use the real one, as the server does.
        config(['session.driver' => 'database']);
        $this->post('/teaching/propose', $this->valid());
        $token = null;
        Mail::assertSent(ProposalReceived::class, function (ProposalReceived $mail) use (&$token) {
            $token = basename($mail->link);

            return true;
        });

        $this->assertGreaterThan(0, DB::table('sessions')->count(), 'No session row was written, so this check could not fail.');
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
        // The limit counters live in the cache; NoAddressesStoredTest checks their keys on the real store.
        foreach (['jobs', 'sessions', 'teaching_log'] as $table) {
            foreach (DB::table($table)->get() as $row) {
                // The session payload is stored base64-encoded: search the decoded text too.
                $text = json_encode($row).(isset($row->payload) ? base64_decode((string) $row->payload) : '');
                $this->assertStringNotContainsString($token, $text);
            }
        }
        $this->assertStringNotContainsString($token, json_encode(session()->all()));
        $this->assertNotInstanceOf(ShouldQueue::class, new ProposalReceived('x'));
    }

    public function test_the_proposal_is_logged_with_its_id_only(): void
    {
        Log::spy();
        $this->post('/teaching/propose', $this->valid());

        $proposal = LectureProposal::sole();
        $line = TeachingLog::sole();
        $this->assertSame('proposed', $line->action);
        $this->assertSame($proposal->id, (int) $line->lecture_proposal_id);
        $this->assertNull($line->actor_id);
        $this->assertNull($line->detail);
        $this->assertNull($line->teaching_unit_id);
        foreach (['info', 'debug', 'notice', 'warning', 'error'] as $level) {
            Log::shouldNotHaveReceived($level);
        }
    }

    public function test_a_members_proposal_gets_the_user_id_and_the_account_address(): void
    {
        $member = User::factory()->create(['first_name' => 'Noor', 'last_name' => 'Beispiel', 'email' => 'Noor@Example.test']);

        $this->actingAs($member)->post('/teaching/propose', $this->valid(['name' => '', 'email' => '']))->assertSessionHasNoErrors();

        $proposal = LectureProposal::sole();
        $this->assertSame($member->id, $proposal->user_id);
        $this->assertSame('Noor Beispiel', $proposal->name);
        $this->assertSame('noor@example.test', $proposal->email);
        $this->assertSame($member->id, TeachingLog::sole()->actor_id);
        Mail::assertSent(ProposalReceived::class, fn (ProposalReceived $mail) => $mail->hasTo('noor@example.test'));
    }

    public function test_a_member_sees_the_account_details_as_text(): void
    {
        $member = User::factory()->create(['first_name' => 'Noor<b>', 'last_name' => 'Beispiel', 'email' => 'noor@example.test']);

        $html = $this->actingAs($member)->get('/teaching/propose')->assertOk()->getContent();

        $this->assertStringContainsString('We use the name and e-mail address of your account.', $html);
        $this->assertStringContainsString('Noor&lt;b&gt; Beispiel', $html);
        $this->assertStringContainsString('noor@example.test', $html);
        $this->assertStringNotContainsString('name="email"', $html);
        $this->assertStringNotContainsString('name="name"', $html);
        $this->assertStringContainsString('name="title"', $html);
    }

    public function test_a_name_and_address_posted_by_a_member_are_ignored(): void
    {
        $member = User::factory()->create(['email' => 'noor@example.test']);

        $this->actingAs($member)->post('/teaching/propose', $this->valid(['name' => 'Someone Else', 'email' => 'someone@example.test']));

        $proposal = LectureProposal::sole();
        $this->assertSame('noor@example.test', $proposal->email);
        $this->assertNotSame('Someone Else', $proposal->name);
        Mail::assertSent(ProposalReceived::class, fn (ProposalReceived $mail) => $mail->hasTo('noor@example.test') && ! $mail->hasTo('someone@example.test'));
    }

    public function test_a_signed_in_user_without_the_member_role_is_treated_as_a_guest(): void
    {
        $user = User::factory()->create(['email' => 'team.only@example.test']);
        UserRole::where('user_id', $user->id)->delete();
        $user = User::findOrFail($user->id);

        $html = $this->actingAs($user)->get('/teaching/propose')->assertOk()->getContent();
        $this->assertStringContainsString('name="email"', $html);
        $this->assertStringNotContainsString('We use the name and e-mail address of your account.', $html);

        $this->actingAs($user)->post('/teaching/propose', $this->valid(['name' => '', 'email' => '']))
            ->assertSessionHasErrors(['name' => 'This field is needed.', 'email' => 'This field is needed.']);
        $this->assertSame(0, LectureProposal::count());

        $this->actingAs($user)->post('/teaching/propose', $this->valid());
        $this->assertNull(LectureProposal::sole()->user_id);
        $this->assertNull(TeachingLog::sole()->actor_id);
    }

    public function test_posted_internal_fields_are_ignored(): void
    {
        $owner = User::factory()->create();
        $series = LectureSeries::factory()->create(['year' => 2040]);

        $this->post('/teaching/propose', $this->valid([
            'user_id' => $owner->id, 'lecture_series_id' => $series->id, 'step' => 5, 'outcome' => 'declined', 'source' => 'manual',
            'owner_id' => $owner->id, 'internal_notes' => 'secret', 'token_hash' => str_repeat('a', 64), 'perm_recording' => '1',
            'perm_slides_share' => '1', 'permissions_at' => '2020-01-01', 'id' => 999,
        ]));

        $proposal = LectureProposal::sole();
        $this->assertNull($proposal->user_id);
        $this->assertNull($proposal->lecture_series_id);
        $this->assertSame(0, $proposal->step);
        $this->assertNull($proposal->outcome);
        $this->assertSame('form', $proposal->source);
        $this->assertNull($proposal->owner_id);
        $this->assertNull($proposal->internal_notes);
        $this->assertNotSame(str_repeat('a', 64), $proposal->token_hash);
        $this->assertFalse($proposal->perm_recording);
        $this->assertFalse($proposal->perm_slides_share);
        $this->assertNull($proposal->permissions_at);
        $this->assertNotSame(999, $proposal->id);
    }

    /** @return array<string, array{string, string}> */
    public static function requiredFields(): array
    {
        return [
            'title' => ['title', 'This field is needed.'], 'description' => ['description', 'This field is needed.'],
            'level' => ['level', 'Please choose one.'], 'format' => ['format', 'Please choose one.'],
            'name' => ['name', 'This field is needed.'], 'email' => ['email', 'This field is needed.'],
        ];
    }

    #[DataProvider('requiredFields')]
    public function test_each_required_field(string $field, string $message): void
    {
        $data = $this->valid();
        unset($data[$field]);

        $this->from('/teaching/propose')->post('/teaching/propose', $data)->assertRedirect('/teaching/propose')->assertSessionHasErrors([$field => $message]);
        $this->post('/teaching/propose', $this->valid([$field => '']))->assertSessionHasErrors([$field => $message]);

        $this->assertSame(0, LectureProposal::count());
        Mail::assertNothingSent();
    }

    /** @return array<string, array{string, int}> */
    public static function lengthLimits(): array
    {
        return [
            'title' => ['title', 200], 'description' => ['description', 2000], 'outcomes' => ['outcomes', 1500], 'name' => ['name', 150],
            'expertise' => ['expertise', 1500], 'availability' => ['availability', 200], 'timezone_note' => ['timezone_note', 100],
            'materials_offer' => ['materials_offer', 1500], 'support_wish' => ['support_wish', 1500],
        ];
    }

    #[DataProvider('lengthLimits')]
    public function test_each_length_limit(string $field, int $limit): void
    {
        $this->post('/teaching/propose', $this->valid([$field => str_repeat('a', $limit)]))->assertSessionHasNoErrors();
        $this->assertSame(1, LectureProposal::count());

        $this->post('/teaching/propose', $this->valid([$field => str_repeat('a', $limit + 1)] + ['title' => 'Another title']))
            ->assertSessionHasErrors([$field => 'This is too long.']);
        $this->assertSame(1, LectureProposal::count());
    }

    public function test_a_too_long_email_address_is_refused(): void
    {
        $this->post('/teaching/propose', $this->valid(['email' => str_repeat('a', 250).'@example.test']))->assertSessionHasErrors('email');
        $this->assertSame(0, LectureProposal::count());
    }

    public function test_an_unknown_level_or_format_is_refused(): void
    {
        $this->post('/teaching/propose', $this->valid(['level' => 'Wizard', 'format' => 'Opera']))
            ->assertSessionHasErrors(['level' => 'Please choose one.', 'format' => 'Please choose one.']);
        $this->assertSame(0, LectureProposal::count());
    }

    public function test_a_wrong_email_address_gets_the_mockup_message(): void
    {
        $this->post('/teaching/propose', $this->valid(['email' => 'not an address']))
            ->assertSessionHasErrors(['email' => 'Enter an e-mail address, for example you@university.edu.']);
    }

    public function test_a_forged_list_gives_a_field_error(): void
    {
        $this->from('/teaching/propose')->post('/teaching/propose', $this->valid(['title' => ['x'], 'level' => ['Master'], 'email' => ['a@example.test']]))
            ->assertRedirect('/teaching/propose');
        $this->assertSame(0, LectureProposal::count());

        $this->get('/teaching/propose')->assertOk()
            ->assertSee('Please check the marked fields.')
            ->assertSee('<span class="x-err" id="f-title-err">This field is needed.</span>', false)
            ->assertSee('<span class="x-err" id="f-level-err">Please choose one.</span>', false)
            ->assertSee('<span class="x-err" id="f-email-err">This field is needed.</span>', false);
    }

    public function test_errors_keep_the_input_and_mark_the_fields(): void
    {
        $this->from('/teaching/propose')->post('/teaching/propose', $this->valid(['description' => '', 'title' => 'Kept title']));

        $this->get('/teaching/propose')
            ->assertSee('Please check the marked field.')
            ->assertSee('value="Kept title"', false)
            ->assertSee('<span class="x-err" id="f-description-err">This field is needed.</span>', false);
    }

    public function test_a_post_without_the_csrf_token_is_refused(): void
    {
        // The test run switches the check off; switch it back on for this request.
        $this->app->instance('env', 'staging');

        $this->post('/teaching/propose', $this->valid())->assertStatus(419);

        $this->assertSame(0, LectureProposal::count());
        Mail::assertNothingSent();
    }

    public function test_the_honeypot_stores_nothing_and_answers_the_same(): void
    {
        $this->post('/teaching/propose', $this->valid(['title' => 'Real one', 'email' => 'real@example.test']));
        $real = $this->normalise($this->get('/teaching/propose')->getContent());
        LectureProposal::query()->delete();
        TeachingLog::query()->delete();
        Mail::fake();
        Log::spy();

        $response = $this->post('/teaching/propose', $this->valid(['title' => 'Real one', 'email' => 'real@example.test', 'website' => 'https://spam.example']));

        $response->assertRedirect('/teaching/propose')->assertSessionHas('proposed', 'Real one')->assertSessionHasNoErrors();
        $this->assertSame($real, $this->normalise($this->get('/teaching/propose')->getContent()));
        $this->assertSame(0, LectureProposal::count());
        $this->assertSame(0, TeachingLog::count());
        Mail::assertNothingSent();
        foreach (['info', 'debug', 'notice', 'warning', 'error'] as $level) {
            Log::shouldNotHaveReceived($level);
        }
    }

    /** @return array<string, array{mixed}> */
    public static function oddHoneypots(): array
    {
        return ['an array' => [['a' => 'b', 'c']], 'a long text' => [str_repeat('x', 600)]];
    }

    #[DataProvider('oddHoneypots')]
    public function test_an_odd_honeypot_value_gets_the_same_answer_and_stores_nothing(mixed $value): void
    {
        $response = $this->post('/teaching/propose', $this->valid(['title' => 'Real one', 'email' => 'real@example.test', 'website' => $value]));

        $response->assertRedirect('/teaching/propose')->assertSessionHas('proposed', 'Real one')->assertSessionHasNoErrors();
        $this->assertSame(0, LectureProposal::count());
        $this->assertSame(0, TeachingLog::count());
        Mail::assertNothingSent();
    }

    public function test_a_member_with_a_very_long_name_can_propose(): void
    {
        $member = User::factory()->create(['first_name' => str_repeat('A', 100), 'last_name' => str_repeat('B', 100), 'email' => 'long@example.test']);

        $this->actingAs($member)->post('/teaching/propose', $this->valid(['name' => '', 'email' => '']))->assertSessionHasNoErrors();

        $proposal = LectureProposal::sole();
        $this->assertLessThanOrEqual(150, mb_strlen($proposal->name));
        $this->assertSame($member->id, $proposal->user_id);
    }

    public function test_the_honeypot_is_hidden_from_people(): void
    {
        $html = $this->page();

        $this->assertStringContainsString('<div class="x-hp" aria-hidden="true">', $html);
        $this->assertStringContainsString('<label for="f-website">Leave this field empty</label>', $html);
        $this->assertStringContainsString('name="website" type="text" value="" tabindex="-1" autocomplete="off"', $html);
    }

    public function test_the_same_address_and_title_within_24_hours_stores_nothing_and_answers_the_same(): void
    {
        $this->travelTo('2027-03-01 10:00');
        $this->post('/teaching/propose', $this->valid(['title' => 'Team Play in Esports']));
        $this->assertSame(1, LectureProposal::count());
        Mail::fake();

        $this->travelTo('2027-03-02 09:00');
        $response = $this->post('/teaching/propose', $this->valid(['title' => 'team   play IN esports', 'email' => 'ADA.beispiel@example.test']));

        $response->assertRedirect('/teaching/propose')->assertSessionHas('proposed', 'team   play IN esports');
        $this->assertSame(1, LectureProposal::count());
        $this->assertSame(1, TeachingLog::count());
        Mail::assertNothingSent();
        $this->assertStringContainsString('Thank you, your proposal is with the lecture team', $this->get('/teaching/propose')->getContent());

        // Another title, or another address, is a new proposal.
        $this->post('/teaching/propose', $this->valid(['title' => 'Another title']));
        $this->post('/teaching/propose', $this->valid(['title' => 'Team Play in Esports', 'email' => 'other@example.test']));
        $this->assertSame(3, LectureProposal::count());

        // After 24 hours the same title is new.
        $this->travelTo('2027-03-03 10:30');
        $this->post('/teaching/propose', $this->valid(['title' => 'Team Play in Esports']));
        $this->assertSame(4, LectureProposal::count());
    }

    public function test_the_proposal_is_linked_to_the_series_that_takes_proposals(): void
    {
        $this->takingSeries(['year' => 2031]);
        LectureSeries::factory()->create(['year' => 2032, 'takes_proposals' => false]);

        $this->post('/teaching/propose', $this->valid());

        $this->assertSame(LectureSeries::where('year', 2031)->value('id'), LectureProposal::sole()->lecture_series_id);
    }

    public function test_a_call_that_has_closed_still_links_the_proposal_to_its_series(): void
    {
        $this->travelTo('2031-06-01 10:00');
        $series = $this->takingSeries(['call_closes_on' => '2031-02-28']);

        $this->assertStringContainsString('Until 28 February 2031', $this->page());
        $this->post('/teaching/propose', $this->valid())->assertSessionHasNoErrors();

        $this->assertSame($series->id, LectureProposal::sole()->lecture_series_id);
    }

    public function test_the_call_card_shows_the_series_dates_without_example_dates(): void
    {
        $series = $this->takingSeries(['call_closes_on' => '2031-02-28', 'selection_period' => 'March 2031, all proposals together', 'answer_by' => '2031-04-15']);
        SeriesLecture::factory()->create(['lecture_series_id' => $series->id, 'number' => 1, 'starts_at' => '2031-09-10 14:00:00']);
        SeriesLecture::factory()->create(['lecture_series_id' => $series->id, 'number' => 2, 'starts_at' => '2031-11-19 15:00:00']);

        $html = $this->page();

        $this->assertStringContainsString('The call for autumn 2031', $html);
        $this->assertStringContainsString('Until 28 February 2031', $html);
        $this->assertStringContainsString('March 2031, all proposals together', $html);
        $this->assertStringContainsString('By 15 April 2031, with feedback either way', $html);
        $this->assertStringContainsString('September to November 2031', $html);
        $this->assertStringNotContainsString('Example dates', $html);
        $this->assertStringNotContainsString('The dates of the next call follow.', $html);
    }

    public function test_the_card_leaves_out_rows_without_a_value(): void
    {
        $this->takingSeries();

        $html = $this->page();

        $this->assertStringContainsString('The call for autumn 2031', $html);
        foreach (['<dt>Proposals</dt>', '<dt>Selection</dt>', '<dt>Your answer</dt>', '<dt>Lectures</dt>'] as $row) {
            $this->assertStringNotContainsString($row, $html);
        }
    }

    public function test_the_lectures_row_is_left_out_for_a_draft_series(): void
    {
        $series = $this->takingSeries(['call_closes_on' => '2031-02-28'], published: false);
        SeriesLecture::factory()->create(['lecture_series_id' => $series->id, 'number' => 1, 'starts_at' => '2031-09-10 14:00:00']);

        $html = $this->page();

        $this->assertStringContainsString('Until 28 February 2031', $html);
        $this->assertStringNotContainsString('<dt>Lectures</dt>', $html);
        $this->assertStringNotContainsString('September 2031', $html);
    }

    public function test_without_a_series_the_form_says_the_dates_follow_and_stores_without_a_series(): void
    {
        LectureSeries::factory()->create(['year' => 2032, 'takes_proposals' => false]);

        $html = $this->page();
        $this->assertStringContainsString('The call for the autumn series', $html);
        $this->assertStringContainsString('The dates of the next call follow.', $html);
        $this->assertStringContainsString('Send the proposal', $html);

        $this->post('/teaching/propose', $this->valid())->assertSessionHasNoErrors();
        $this->assertNull(LectureProposal::sole()->lecture_series_id);
    }

    public function test_the_teaching_page_links_to_the_form(): void
    {
        $html = $this->get('/teaching')->assertOk()->getContent();

        $this->assertStringContainsString('Give a lecture', $html);
        $this->assertStringContainsString('href="'.url('/teaching/propose').'"', $html);
        $this->assertStringContainsString('You have a topic for the next autumn series. Tell us about it.', $html);
        $this->assertStringContainsString('To the proposal form', $html);
        $this->assertStringNotContainsString('Interested, but no topic yet?', $html);
        // The line for speakers who proposed already came with "My lectures" (R3-15).
        $this->assertStringContainsString('Already proposed or presenting? <a href="'.url('/teaching/my-lectures').'">Open “My lectures”</a>', $html);
    }

    public function test_the_page_has_its_own_address_above_the_unit_addresses(): void
    {
        $this->assertSame('/teaching/propose', route('teaching.propose', absolute: false));
        $this->get('/teaching/propose')->assertOk()->assertSee('Propose a lecture');
    }

    private function normalise(string $html): string
    {
        return (string) preg_replace('/name="_token" value="[^"]*"|\s+/', ' ', $html);
    }
}
