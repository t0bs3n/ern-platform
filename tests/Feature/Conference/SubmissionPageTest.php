<?php

namespace Tests\Feature\Conference;

use App\Enums\Role;
use App\Models\Conference;
use App\Models\Submission;
use App\Models\SubmissionReview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MakesSubmitForm;
use Tests\TestCase;

/**
 * R5-05: the page behind the link of a submitted abstract. The clock stands at 1 March 2027, 12:00 UTC (MakesSubmitForm).
 * Invented data only. The feedback of the editor is the slot of R5-11 and is not tested here beyond "never without feedback".
 */
class SubmissionPageTest extends TestCase
{
    use MakesSubmitForm;
    use RefreshDatabase;

    private int $tokens = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeConference();
    }

    /** @return array{0: Submission, 1: string} */
    private function makeSubmitted(string $status = Submission::SUBMITTED, array $override = []): array
    {
        $token = str_pad((string) ++$this->tokens, 48, 'k', STR_PAD_LEFT);
        $row = Submission::factory()->status($status)->create($override + [
            'conference_id' => $this->conference->id, 'token_hash' => hash('sha256', $token),
            'reference' => 'EXNEXT-00'.$this->tokens, 'title' => 'A submitted invented title '.$this->tokens,
            'format' => 'poster', 'strand' => 'Technology', 'email' => 'wren'.$this->tokens.'@example.test',
        ]);

        return [$row, $token];
    }

    private function path(string $token): string
    {
        return '/submissions/'.$token;
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function states(): array
    {
        return [
            'review' => [Submission::SUBMITTED, 'In review', 'The Scientific Committee is reading your abstract. You do not need to do anything.'],
            'revise' => [Submission::REVISING, 'Revisions requested', 'Your abstract is accepted if you make the changes below. The revised abstract is due on 31 March 2027.'],
            'revised' => [Submission::REVISED, 'Revision received', 'Thank you. The editor checks the revised abstract. You hear from us by e-mail.'],
            'accepted' => [Submission::ACCEPTED, 'Accepted', 'Congratulations. Your abstract is part of the EXNEXT program.'],
            'rejected' => [Submission::REJECTED, 'Not accepted', 'We are sorry. Your abstract could not be accepted this time.'],
        ];
    }

    #[DataProvider('states')]
    public function test_each_state_shows_its_label_and_sentence(string $status, string $label, string $sentence): void
    {
        [, $token] = $this->makeSubmitted($status);

        $page = $this->get($this->path($token))->assertOk()
            ->assertSee('Reference number EXNEXT-001 · Poster · Technology')->assertSee('A submitted invented title 1')
            ->assertSee('<strong>'.$label.'</strong>', false)->assertSee($sentence)
            ->assertSee('EXNEXT, 9 to 11 November 2027')->assertSee('Breadcrumb', false)->assertSee('<title>My submission', false);
        $this->assertStringContainsString('role="status"', $page->getContent());
        // The five labels are not mixed: the other four notices are absent.
        foreach (self::states() as [, , $other]) {
            if ($other !== $sentence) {
                $page->assertDontSee($other);
            }
        }
    }

    public function test_revisions_requested_names_the_due_date_and_leaves_it_out_without_one(): void
    {
        [, $token] = $this->makeSubmitted(Submission::REVISING);

        $this->get($this->path($token))->assertSee('The revised abstract is due on 31 March 2027.');
        $this->conference->forceFill(['revisions_due_on' => null])->save();
        $this->get($this->path($token))->assertOk()->assertSee('Your abstract is accepted if you make the changes below.')->assertDontSee('is due on')->assertDontSee('1970');
    }

    public function test_a_submitted_submission_with_finished_reviews_still_shows_in_review(): void
    {
        [$row, $token] = $this->makeSubmitted();
        SubmissionReview::factory()->done('reject')->create(['submission_id' => $row->id]);
        SubmissionReview::factory()->done('accept')->create(['submission_id' => $row->id]);

        $this->get($this->path($token))->assertOk()->assertSee('<strong>In review</strong>', false)
            ->assertSee('The Scientific Committee is reading your abstract.')->assertDontSee('Congratulations')->assertDontSee('We are sorry');
    }

    public function test_no_reviewer_name_comment_or_recommendation_is_on_the_page(): void
    {
        [$row, $token] = $this->makeSubmitted();
        $first = User::factory()->withRoles(Role::Reviewer)->create(['first_name' => 'Zorbiana', 'last_name' => 'Quillfeather']);
        $second = User::factory()->withRoles(Role::Reviewer, Role::ConferenceTeam)->create(['first_name' => 'Xandrio', 'last_name' => 'Mumblewick']);
        SubmissionReview::factory()->done('accept')->create(['submission_id' => $row->id, 'reviewer_id' => $first->id, 'comments' => 'Qzx marker comment one about the method.']);
        SubmissionReview::factory()->done('reject')->create(['submission_id' => $row->id, 'reviewer_id' => $second->id, 'comments' => 'Qzx marker comment two about the data.']);

        foreach ([null, $second, User::factory()->withRoles(Role::FinalEditor)->create()] as $viewer) {
            $caller = $viewer === null ? $this : $this->actingAs($viewer);
            $page = $caller->get($this->path($token))->assertOk();
            foreach (['Qzx marker', 'Zorbiana', 'Quillfeather', 'Xandrio', 'Mumblewick', 'Acceptance', 'Rejection', 'subject to revisions', 'Received', 'Reviews complete', 'has been asked', 'Recommendation'] as $word) {
                $this->assertStringNotContainsString($word, $page->getContent(), $word);
            }
        }
    }

    public function test_no_feedback_heading_without_feedback(): void
    {
        foreach (array_keys(self::states()) as $name) {
            [, $token] = $this->makeSubmitted(self::states()[$name][0]);
            $this->get($this->path($token))->assertOk()->assertDontSee('Feedback from the editor');
        }
    }

    public function test_how_to_register_only_when_accepted_and_the_registration_tab_exists(): void
    {
        [, $accepted] = $this->makeSubmitted(Submission::ACCEPTED);
        $others = [];
        foreach ([Submission::SUBMITTED, Submission::REVISING, Submission::REVISED, Submission::REJECTED] as $status) {
            $others[$status] = $this->makeSubmitted($status)[1];
        }

        // No host: no Registration tab, no button.
        $this->get($this->path($accepted))->assertOk()->assertDontSee('How to register');
        $this->conference->forceFill(['registration_host' => 'NC State University (example)'])->save();
        $this->get($this->path($accepted))->assertOk()->assertSee('How to register')->assertSee(route('conferences.show', [$this->conference, 'registration']), false);
        foreach ($others as $token) {
            $this->get($this->path($token))->assertOk()->assertDontSee('How to register');
        }
        // A conference that is over: no button.
        $this->conference->forceFill(['status' => Conference::PAST])->save();
        $this->get($this->path($accepted))->assertOk()->assertDontSee('How to register')->assertSee('Congratulations');
    }

    public function test_the_timeline_uses_the_conference_dates_and_leaves_out_missing_ones(): void
    {
        [$row, $token] = $this->makeSubmitted();

        $page = $this->get($this->path($token))->assertOk()
            ->assertSee('Confirmation sent to '.$row->email)->assertSee('Review by the Scientific Committee')
            ->assertSee('One or two reviewers, then the final editor')->assertDontSee('Two reviewers, then')
            ->assertSee('On 15 March 2027, by e-mail and on this page')->assertSee('At least one author registers by 1 September 2027');
        $this->assertStringContainsString('<li class="x-wait"><strong>Review', $page->getContent());
        $this->assertStringContainsString('<li class="x-todo"><strong>Decision', $page->getContent());

        $this->conference->forceFill(['decisions_on' => null, 'register_by_on' => null])->save();
        $this->get($this->path($token))->assertOk()->assertSee('By e-mail and on this page')->assertDontSee('On 15 March')
            ->assertSee('At least one author registers for the conference')->assertDontSee('registers by');

        // Past the review the decision line says the state and the open step moves.
        $row->forceFill(['status' => Submission::REVISING])->save();
        $page = $this->get($this->path($token))->assertOk();
        $this->assertStringContainsString('<li class="x-wait"><strong>Decision</strong><span>Revisions requested</span>', $page->getContent());
        $row->forceFill(['status' => Submission::ACCEPTED])->save();
        $this->assertStringContainsString('<li class="x-wait"><strong>Registration', $this->get($this->path($token))->getContent());
    }

    public function test_the_aside_names_the_conference_address_and_the_reference(): void
    {
        [, $token] = $this->makeSubmitted();

        $this->get($this->path($token))->assertOk()->assertSee('Questions?')
            ->assertSee('Write to <strong>'.config('ern.conference_email').'</strong> and name your reference number <strong>EXNEXT-001</strong>.', false);
    }

    public function test_the_page_is_the_same_for_a_guest_a_member_a_reviewer_and_an_admin(): void
    {
        [, $token] = $this->makeSubmitted(Submission::REVISING);
        // The part of the page that belongs to the submission: from the card to the end of the aside.
        $body = fn (string $html) => (string) preg_replace('/\s+/', ' ', substr($html, (int) strpos($html, 'content-wrap'), (int) strpos($html, '</aside>') - (int) strpos($html, 'content-wrap')));
        $guest = $body($this->get($this->path($token))->assertOk()->getContent());
        $this->assertStringContainsString('Questions?', $guest);

        foreach ([User::factory()->create(), User::factory()->withRoles(Role::Reviewer)->create(), User::factory()->withRoles(Role::ConferenceTeam)->create(), User::factory()->withRoles(Role::Admin)->create()] as $user) {
            $page = $this->actingAs($user)->get($this->path($token))->assertOk()->getContent();
            $this->assertStringNotContainsString($user->first_name.' '.$user->last_name, $page);
            $this->assertSame($guest, $body($page));
            $this->assertStringContainsString('Revisions requested', $page);
        }
        auth()->logout();
        $this->get($this->path(str_repeat('z', 48)))->assertNotFound();
        $this->actingAs(User::factory()->withRoles(Role::Admin)->create())->get($this->path(str_repeat('z', 48)))->assertNotFound()->assertSee('This link does not work anymore.');
    }

    public function test_a_draft_link_keeps_the_draft_page_and_shows_no_status(): void
    {
        [, $token] = $this->makeDraft();

        $this->get($this->path($token))->assertOk()->assertSee('Save the draft')->assertDontSee('<strong>In review</strong>', false)->assertDontSee('Questions?');
    }

    public function test_a_token_of_another_submission_shows_only_that_submission(): void
    {
        [, $first] = $this->makeSubmitted(Submission::ACCEPTED);
        [, $second] = $this->makeSubmitted(Submission::REJECTED);

        $this->get($this->path($first))->assertSee('A submitted invented title 1')->assertDontSee('A submitted invented title 2')->assertDontSee('EXNEXT-002');
        $this->get($this->path($second))->assertSee('A submitted invented title 2')->assertDontSee('A submitted invented title 1')->assertDontSee('EXNEXT-001');
    }

    public function test_the_three_headers_on_the_page_the_404_the_419_and_the_429_of_a_submitted_link(): void
    {
        [, $token] = $this->makeSubmitted();
        $this->app['env'] = 'production';
        $check = function ($response, string $what): void {
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'), $what);
            $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'), $what);
            $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'), $what);
            $this->assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'), $what);
        };

        $check($this->get($this->path($token))->assertOk(), 'page');
        $check($this->get($this->path(str_repeat('b', 48)))->assertNotFound(), '404');
        $check($this->withSession(['_token' => 'token'])->post($this->path($token), ['do' => 'draft', '_token' => 'old', 'sub_title' => 'Words after the page'])->assertStatus(419), '419');
        for ($i = 0; $i < 60; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])->get($this->path($token));
        }
        $check($this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])->get($this->path($token))->assertStatus(429), '429');
    }

    public function test_the_session_holds_no_token_after_a_visit(): void
    {
        config(['session.driver' => 'database']);
        [, $token] = $this->makeSubmitted();

        $this->get('/conferences/exnext/call')->assertOk();
        $this->get($this->path($token))->assertOk();
        $this->assertStringNotContainsString($token, json_encode(session()->all()));
        $this->assertSame(url('/conferences/exnext/call'), session('_previous.url'));
        $this->assertGreaterThan(0, DB::table('sessions')->count(), 'No session row was written, so this check could not fail.');
        foreach (DB::table('sessions')->get() as $row) {
            $text = json_encode($row).base64_decode((string) $row->payload);
            $this->assertStringNotContainsString($token, $text);
            $this->assertStringNotContainsString('/submissions/', $text);
        }
    }

    public function test_a_get_changes_nothing_and_sends_nothing(): void
    {
        Mail::fake();
        [$row, $token] = $this->makeSubmitted(Submission::REVISING);
        $row->forceFill(['updated_at' => '2027-02-20 10:00:00'])->saveQuietly();
        $before = DB::table('submissions')->get()->toJson();
        $reviews = DB::table('submission_reviews')->count();
        $this->travelTo('2027-03-05 09:00:00');

        $this->get($this->path($token))->assertOk();
        $this->get($this->path($token))->assertOk();

        $this->assertSame($before, DB::table('submissions')->get()->toJson());
        $this->assertSame($reviews, DB::table('submission_reviews')->count());
        $this->assertSame('2027-02-20 10:00:00', $row->fresh()->updated_at->format('Y-m-d H:i:s'));
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_the_token_is_not_in_the_page_and_the_forms_are_the_link_form_and_the_revision_form(): void
    {
        [, $token] = $this->makeSubmitted(Submission::REVISING);

        $page = $this->get($this->path($token))->assertOk();
        $this->assertStringNotContainsString($token, $page->getContent());
        // R5-06: the form "Send me my link again" has a fixed address and an e-mail field; there is no other address and no abstract field.
        // R5-12: a `revising` submission has a second form, "Revise the abstract", which has no action either (see SubmissionRevisionTest).
        $this->assertStringNotContainsString('/submissions/', str_replace('/submissions/link', '', $page->getContent()));
        $this->assertSame(2, substr_count($page->getContent(), '<form'));
        $this->assertSame(1, substr_count($page->getContent(), 'action='));
        $this->assertStringContainsString('action="'.route('submissions.link.send').'"', $page->getContent());
        $this->assertStringNotContainsString('<textarea', $page->getContent());
        $this->assertStringNotContainsString('name="sub_', $page->getContent());
    }

    public function test_exactly_one_h1_and_a_title_with_script_shows_as_text(): void
    {
        [, $token] = $this->makeSubmitted(Submission::SUBMITTED, ['title' => '<script>alert(1)</script> Title', 'strand' => '<b>strand</b>']);

        $page = $this->get($this->path($token))->assertOk();
        $this->assertSame(1, substr_count($page->getContent(), '<h1'));
        $this->assertStringNotContainsString('<script>alert(1)', $page->getContent());
        $this->assertStringNotContainsString('<b>strand</b>', $page->getContent());
        $page->assertSee('&lt;script&gt;alert(1)&lt;/script&gt; Title', false);
        // The page title is the same for every submission and never the abstract's title.
        $this->assertMatchesRegularExpression('/<title>My submission/', $page->getContent());
        $this->assertStringNotContainsString('alert(1)', (string) preg_replace('/<h2.*?<\/h2>/s', '', (string) preg_replace('/<script.*?<\/script>/s', '', $page->getContent())));
        foreach (['submissions/page', 'submissions/_status', 'submissions/_aside'] as $view) {
            $this->assertStringNotContainsString('{!!', (string) file_get_contents(resource_path('views/'.$view.'.blade.php')), $view);
        }
    }

    public function test_a_post_to_a_submitted_link_changes_nothing_and_shows_the_full_page_under_the_notice(): void
    {
        Mail::fake();
        [$row, $token] = $this->makeSubmitted(Submission::ACCEPTED);
        $before = DB::table('submissions')->get()->toJson();

        foreach (['draft', 'preview', 'submit', 'edit'] as $do) {
            $this->act($token, $this->valid(['sub_title' => 'A changed title']), $do)->assertOk()
                ->assertSee('This abstract was submitted already. The changes were not saved.')
                ->assertSee('<strong>Accepted</strong>', false)->assertSee('Congratulations')->assertSee('Questions?')->assertSee('Reference number EXNEXT-001')
                ->assertDontSee('A changed title');
        }
        $this->assertSame($before, DB::table('submissions')->get()->toJson());
        $this->assertSame(Submission::ACCEPTED, $row->fresh()->status);
        Mail::assertNothingSent();
    }

    public function test_unknown_wrong_shape_and_deleted_tokens(): void
    {
        [$row, $token] = $this->makeSubmitted();

        $this->get($this->path(str_repeat('b', 48)))->assertNotFound()->assertSee('This link does not work anymore.');
        $this->get($this->path(str_repeat('b', 47)))->assertNotFound();
        $this->get($this->path($token.'x'))->assertNotFound();
        $this->get($this->path(str_repeat('b', 47).'-'))->assertNotFound();
        $row->delete();
        $this->get($this->path($token))->assertNotFound()->assertSee('This link does not work anymore.')->assertDontSee('A submitted invented title');
    }

    public function test_a_post_without_csrf_is_refused(): void
    {
        [$row, $token] = $this->makeSubmitted();
        $this->app['env'] = 'production';

        $page = $this->withSession(['_token' => 'token'])->post($this->path($token), ['do' => 'draft', '_token' => 'old', 'sub_title' => 'Words from a stale tab'])->assertStatus(419);
        $this->assertStringNotContainsString('Words from a stale tab', $page->getContent());
        $this->assertSame(Submission::SUBMITTED, $row->fresh()->status);
    }

    public function test_the_61st_request_is_refused(): void
    {
        [, $token] = $this->makeSubmitted();
        $ip = '203.0.113.55';

        for ($i = 0; $i < 60; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])->get($this->path($token))->assertOk();
        }
        $this->withServerVariables(['REMOTE_ADDR' => $ip])->get($this->path($token))->assertStatus(429);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.56'])->get($this->path($token))->assertOk();
    }
}
