<?php

namespace Tests\Feature\Admin;

use App\Admin\LogLines;
use App\Enums\Role;
use App\Models\Conference;
use App\Models\ContentLog;
use App\Models\User;
use App\Support\SeenStamp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R5-01: the fieldset "Submissions" on the conference edit form, its checks, and what the Submit tab does with the switch. */
class ConferenceSubmissionSettingsTest extends TestCase
{
    use RefreshDatabase;

    private Conference $conference;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2028-12-01 12:00:00');
        $this->conference = Conference::factory()->upcoming()->create([
            'slug' => 'ernc28', 'name' => 'ERNC28', 'timezone' => 'America/New_York', 'time_label' => 'Raleigh time',
            'start_date' => '2029-11-10', 'end_date' => '2029-11-12',
        ]);
        config(['ern.submission_url' => 'https://old.example.test/submission/']);
    }

    private function team(): User
    {
        return User::factory()->withRoles(Role::ConferenceTeam)->create();
    }

    /** @return array<string, mixed> */
    private function payload(array $override = []): array
    {
        return $override + [
            'theme' => 'An invented theme', 'place' => 'An invented hall (example)', 'mode' => 'In person',
            'start_date' => '2029-11-10', 'end_date' => '2029-11-12', 'status' => Conference::UPCOMING,
            'timezone' => 'America/New_York', 'time_label' => 'Raleigh time',
            'submissions_form' => '1', 'submissions_on_platform' => '1',
            'submission_deadline_day' => '2029-01-08', 'submission_deadline_time' => '23:59',
            'decisions_on' => '2029-03-15', 'revisions_due_on' => '2029-03-31', 'register_by_on' => '2029-09-01',
            'submission_strands' => "Players and teams\nBusiness and markets\n\nTechnology",
            'submission_word_limit' => '600',
        ];
    }

    private function save(array $override = []): TestResponse
    {
        return $this->actingAs($this->team())->put('/admin/conference/ernc28', $this->payload($override));
    }

    public function test_every_date_that_is_not_a_date_gets_the_same_plain_message(): void
    {
        $message = 'Enter a valid date.';
        foreach (['start_date', 'end_date', 'registration_opens_on', 'decisions_on', 'revisions_due_on', 'register_by_on'] as $field) {
            $this->save([$field => 'nope'])->assertSessionHasErrors([$field => $message]);
        }
        $this->save(['key_dates' => [['label' => 'An invented day', 'date' => 'nope']]])->assertSessionHasErrors(['key_dates.0.date' => $message]);
    }

    public function test_the_form_shows_the_fieldset_with_its_words(): void
    {
        $this->actingAs($this->team())->get('/admin/conference/ernc28')->assertOk()
            ->assertSee('Submissions')
            ->assertSee('Take submissions on this site')
            ->assertSee('Off: this site takes no submissions.')
            ->assertSee('Deadline: day')
            ->assertSee('Deadline: time')
            ->assertSee('Decisions on')
            ->assertSee('Revised abstracts due on')
            ->assertSee('Authors register by')
            ->assertSee('Strands')
            ->assertSee('Word limit')
            ->assertSee('value="500"', false);
    }

    public function test_the_fieldset_saves_every_field_and_shows_it_again_in_the_conference_zone(): void
    {
        $team = $this->team();
        $this->actingAs($team)->put('/admin/conference/ernc28', $this->payload())->assertSessionHasNoErrors()->assertRedirect('/admin/conference');

        $c = $this->conference->fresh();
        $this->assertTrue($c->submissions_on_platform);
        // 23:59 in Raleigh in January (UTC-5) is 04:59 UTC on the next day.
        $this->assertSame('2029-01-09 04:59:00', $c->submission_deadline_at->format('Y-m-d H:i:s'));
        $this->assertSame('2029-01-09 04:59:00', \DB::table('conferences')->where('id', $c->id)->value('submission_deadline_at'));
        $this->assertSame(['2029-03-15', '2029-03-31', '2029-09-01'], [$c->decisions_on->toDateString(), $c->revisions_due_on->toDateString(), $c->register_by_on->toDateString()]);
        $this->assertSame(['Players and teams', 'Business and markets', 'Technology'], $c->submission_strands);
        $this->assertSame(600, $c->submission_word_limit);
        $this->assertSame('Monday 8 January 2029, 23:59 (Raleigh time)', $c->submissionWindow()->deadlineText());

        $this->actingAs($team)->get('/admin/conference/ernc28')->assertOk()
            ->assertSee('value="2029-01-08"', false)
            ->assertSee('value="23:59"', false)
            ->assertSee('value="2029-03-15"', false)
            ->assertSee('value="600"', false)
            ->assertSee("Players and teams\nBusiness and markets\nTechnology", false)
            ->assertSee('name="submissions_on_platform" value="1" checked', false);
    }

    public function test_an_unticked_switch_stays_unticked_after_a_refused_save(): void
    {
        $team = $this->team();
        $this->actingAs($team)->put('/admin/conference/ernc28', $this->payload())->assertSessionHasNoErrors();
        $body = $this->payload(['theme' => '']);
        unset($body['submissions_on_platform']);

        $this->actingAs($team)->from('/admin/conference/ernc28')->put('/admin/conference/ernc28', $body)->assertSessionHasErrors('theme');
        $html = $this->actingAs($team)->get('/admin/conference/ernc28')->getContent();

        $this->assertMatchesRegularExpression('/<input type="checkbox" id="f-submissions_on_platform"[^>]*>/', $html);
        preg_match('/<input type="checkbox" id="f-submissions_on_platform"[^>]*>/', $html, $m);
        $this->assertStringNotContainsString('checked', $m[0]);
    }

    public function test_the_switch_refuses_other_values(): void
    {
        foreach (['0', 'yes', ['1']] as $value) {
            $this->save(['submissions_on_platform' => $value])->assertSessionHasErrors('submissions_on_platform');
        }
    }

    public function test_the_log_has_the_existing_edited_line_with_ids_only(): void
    {
        $team = $this->team();
        $this->actingAs($team)->put('/admin/conference/ernc28', $this->payload())->assertSessionHasNoErrors();

        $line = ContentLog::where('item_id', $this->conference->id)->sole();
        $this->assertSame(['conference', 'edited', $team->id], [$line->kind, $line->action, $line->actor_id]);
        $this->assertSame('Edited conference '.$this->conference->id, LogLines::describe('content', $line));
        $this->assertStringNotContainsString('Players', json_encode($line->getAttributes()));
    }

    public function test_the_switch_is_refused_without_a_deadline_or_without_a_strand(): void
    {
        $this->save(['submission_deadline_day' => '', 'submission_deadline_time' => ''])
            ->assertSessionHasErrors(['submissions_on_platform' => 'Add a deadline and at least one strand first.']);
        $this->save(['submission_strands' => " \n\n"])
            ->assertSessionHasErrors(['submissions_on_platform' => 'Add a deadline and at least one strand first.']);
        $this->assertFalse($this->conference->fresh()->submissions_on_platform);

        // Off, the same fields can stay empty: the settings can be prepared step by step.
        $this->save(['submissions_on_platform' => null, 'submission_deadline_day' => '', 'submission_deadline_time' => '', 'submission_strands' => ''])
            ->assertSessionHasNoErrors();
        $c = $this->conference->fresh();
        $this->assertFalse($c->submissions_on_platform);
        $this->assertNull($c->submission_deadline_at);
        $this->assertNull($c->submission_strands);
    }

    public function test_nine_strands_and_a_line_of_81_characters_are_refused(): void
    {
        $this->save(['submission_strands' => implode("\n", array_map(fn ($n) => 'Strand '.$n, range(1, 9)))])
            ->assertSessionHasErrors(['submission_strands' => 'Use at most 8 strands, one per line.']);
        $this->save(['submission_strands' => str_repeat('a', 81)])
            ->assertSessionHasErrors(['submission_strands' => 'Each strand can have at most 80 characters.']);

        $this->save(['submission_strands' => implode("\n", array_map(fn ($n) => 'Strand '.$n, range(1, 8))).''])->assertSessionHasNoErrors();
        $this->assertCount(8, $this->conference->fresh()->submission_strands);
        $this->save(['submission_strands' => str_repeat('a', 80)])->assertSessionHasNoErrors();
    }

    public function test_a_deadline_in_a_skipped_hour_is_refused(): void
    {
        // 10 March 2030, 02:30 does not exist in New York (clocks go from 02:00 to 03:00).
        $this->save(['submission_deadline_day' => '2030-03-10', 'submission_deadline_time' => '02:30'])
            ->assertSessionHasErrors(['submission_deadline_time' => 'This time does not exist on this day because the clocks change. Choose another time.']);
        $this->assertNull($this->conference->fresh()->submission_deadline_at);

        $this->save(['submission_deadline_day' => '2030-03-10', 'submission_deadline_time' => '03:30'])->assertSessionHasNoErrors();
        $this->assertSame('2030-03-10 07:30:00', $this->conference->fresh()->submission_deadline_at->format('Y-m-d H:i:s'));
    }

    public function test_a_half_deadline_and_a_bad_word_limit_are_refused(): void
    {
        $this->save(['submission_deadline_time' => ''])->assertSessionHasErrors('submission_deadline_time');
        $this->save(['submission_deadline_day' => '', 'submissions_on_platform' => null])->assertSessionHasErrors('submission_deadline_day');
        foreach (['99', '2001', 'abc', ''] as $bad) {
            $this->save(['submission_word_limit' => $bad])->assertSessionHasErrors('submission_word_limit');
        }
        foreach (['100', '2000'] as $good) {
            $this->save(['submission_word_limit' => $good])->assertSessionHasNoErrors();
        }
        $this->save(['decisions_on' => 'soon'])->assertSessionHasErrors('decisions_on');
    }

    public function test_a_save_without_the_fieldset_leaves_the_settings_alone(): void
    {
        $this->save()->assertSessionHasNoErrors();
        $payload = $this->payload();
        foreach (['submissions_form', 'submissions_on_platform', 'submission_deadline_day', 'submission_deadline_time', 'decisions_on', 'revisions_due_on', 'register_by_on', 'submission_strands', 'submission_word_limit'] as $key) {
            unset($payload[$key]);
        }
        $this->actingAs($this->team())->put('/admin/conference/ernc28', $payload)->assertSessionHasNoErrors();
        $c = $this->conference->fresh();
        $this->assertTrue($c->submissions_on_platform);
        $this->assertNotNull($c->submission_deadline_at);
        $this->assertSame(600, $c->submission_word_limit);
    }

    public function test_the_deadline_is_read_in_the_zone_sent_with_the_same_save(): void
    {
        $this->save(['timezone' => 'Europe/Berlin', 'time_label' => 'Berlin time'])->assertSessionHasNoErrors();
        $c = $this->conference->fresh();
        $this->assertSame('2029-01-08 22:59:00', $c->submission_deadline_at->format('Y-m-d H:i:s'));
        $this->assertSame('Monday 8 January 2029, 23:59 (Berlin time)', $c->submissionWindow()->deadlineText());
    }

    public function test_the_submit_tab_leads_to_the_current_website_with_the_switch_off_and_shows_the_form_with_it_on(): void
    {
        $this->get('/conferences/ernc28/submit')->assertRedirect('https://old.example.test/submission/');
        $this->save()->assertSessionHasNoErrors();
        // R5-03 fills the other case: the form of this site.
        $this->get('/conferences/ernc28/submit')->assertOk()->assertSee('Preview and submit');
        $this->get('/conferences/ernc28')->assertOk()->assertSee('href="'.url('/conferences/ernc28/submit').'"', false);
    }

    public function test_a_past_or_draft_conference_answers_404_also_with_the_switch_on(): void
    {
        $past = Conference::factory()->create(['slug' => 'ernc20', 'submissions_on_platform' => true, 'submission_deadline_at' => '2029-01-09 04:59:00', 'submission_strands' => ['A']]);
        $draft = Conference::factory()->draft()->create(['slug' => 'ernc29', 'submissions_on_platform' => true, 'submission_deadline_at' => '2029-01-09 04:59:00', 'submission_strands' => ['A']]);
        $this->get('/conferences/'.$past->slug.'/submit')->assertNotFound();
        $this->get('/conferences/'.$draft->slug.'/submit')->assertNotFound();
        $this->get('/conferences/ernc00/submit')->assertNotFound();
    }

    // Access: the edit form and its save are for the conference team and admins.

    /** @return array<string, array{string}> */
    public static function addresses(): array
    {
        return ['form' => ['get'], 'save' => ['put']];
    }

    private function send(?User $user, string $method): TestResponse
    {
        $client = $user ? $this->actingAs($user) : $this;

        return $client->{$method}('/admin/conference/ernc28', $method === 'put' ? $this->payload() : []);
    }

    private function snapshot(): string
    {
        return json_encode([Conference::orderBy('id')->get()->toArray(), ContentLog::count()]);
    }

    #[DataProvider('addresses')]
    public function test_the_conference_team_and_an_admin_pass(string $method): void
    {
        $this->send(User::factory()->withRoles(Role::ConferenceTeam)->create(), $method)->assertSessionHasNoErrors()->assertStatus($method === 'get' ? 200 : 302);
        $this->send(User::factory()->withRoles(Role::Admin)->create(), $method)->assertSessionHasNoErrors()->assertStatus($method === 'get' ? 200 : 302);
    }

    #[DataProvider('addresses')]
    public function test_every_other_role_is_refused_with_403_and_nothing_changes(string $method): void
    {
        $before = $this->snapshot();
        foreach ([[], [Role::Editor], [Role::LectureTeam], [Role::DatabaseLead], [Role::Reviewer], [Role::FinalEditor]] as $roles) {
            $this->send(User::factory()->withRoles(...$roles)->create(), $method)->assertForbidden();
        }
        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('addresses')]
    public function test_a_guest_is_sent_to_sign_in(string $method): void
    {
        $before = $this->snapshot();
        $this->send(null, $method)->assertRedirect('/members/sign-in');
        $this->assertSame($before, $this->snapshot());
    }

    /** R4-40 */
    public function test_an_old_page_of_the_details_is_refused_and_changes_nothing(): void
    {
        $page = $this->actingAs($this->team())->get('/admin/conference/ernc28')->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="seen" value="([0-9a-f]{64})"/', $page, $m));
        $this->save(['theme' => 'A corrected theme', 'seen' => $m[1]])->assertSessionHasNoErrors();

        $this->save(['theme' => 'The old theme', 'submission_word_limit' => '300', 'seen' => $m[1]])->assertSessionHasErrors(['seen' => SeenStamp::STALE]);
        $this->assertSame('A corrected theme', $this->conference->fresh()->theme);
        $this->assertSame(600, (int) $this->conference->fresh()->submission_word_limit);

        // The page after the refusal still carries the old mark; opened again, it can save.
        $this->get('/admin/conference/ernc28')->assertSee('name="seen" value="'.$m[1].'"', false);
        $page = $this->get('/admin/conference/ernc28')->assertOk()->getContent();
        preg_match('/name="seen" value="([0-9a-f]{64})"/', $page, $m);
        $this->save(['theme' => 'The next theme', 'seen' => $m[1]])->assertSessionHasNoErrors();
    }
}
