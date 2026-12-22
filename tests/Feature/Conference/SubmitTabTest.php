<?php

namespace Tests\Feature\Conference;

use App\Conference\SubmissionForm;
use App\Enums\Role;
use App\Models\Conference;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Support\MakesSubmitForm;
use Tests\TestCase;

/** R5-03: the page of the Submit tab, the switch and the deadline, and who sees what. Invented data only. */
class SubmitTabTest extends TestCase
{
    use MakesSubmitForm;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeConference();
        config(['ern.submission_url' => 'https://old.example.test/submission/']);
        Mail::fake();
    }

    public function test_the_tab_shows_the_form_with_the_mockup_wording(): void
    {
        $page = $this->get('/conferences/exnext/submit')->assertOk();

        foreach ([
            'Abstracts are due on Tuesday 9 March 2027, 23:59 (Raleigh time).', 'Fields marked with',
            '1. Your contribution', 'Title', 'Preferred format', 'Presentation, in person', 'Presentation, online', 'Poster',
            'Strand', 'If none fits, choose the closest one.', 'Players and teams', 'Business and markets', 'Technology',
            '2. Authors', 'Corresponding author', 'E-mail address', 'Drafts, the confirmation and the decision go to this address.',
            'University or organization', 'Co-authors', 'One per line: name, university or organization.',
            '3. Abstract', 'Six headings, at most 500 words in total, including references. In English.',
            'Introduction', 'Purpose', 'Methods', 'Results', 'Practical Implications', 'Conclusion',
            'References', 'APA 7th edition. They count towards the 500 words.', 'of 500 words', 'Keywords', 'Three to five, separated by commas.',
            '4. Presenting', 'Days on which you cannot present', '(optional)', 'Tuesday 9 November', 'Wednesday 10 November', 'Thursday 11 November',
            'If the abstract is accepted, at least one author registers for the conference.',
            'My co-authors agree to this submission. If it is accepted, the abstract with the names and institutions of all authors is published in the Book of Abstracts and on this site.',
            'Preview and submit', 'placeholder="you@university.edu"',
        ] as $text) {
            $page->assertSee($text, false);
        }
        // R5-04 adds the second button; the button "Open my submission page" stays out (the page holds no token).
        $page->assertSee('Save as a draft')->assertSee('name="do" value="draft"', false)->assertDontSee('Open my submission page');
        foreach (['sub_title', 'sub_format', 'sub_strand', 'sub_name', 'sub_email', 'sub_affiliation', 'sub_coauthors', 'sub_s0', 'sub_s5', 'sub_references', 'sub_keywords', 'sub_days[]', 'sub_registration', 'sub_agreed', 'website'] as $name) {
            $page->assertSee('name="'.$name.'"', false);
        }
        $page->assertSee('name="do" value="preview"', false)->assertSee('maxlength="300"', false)->assertSee('maxlength="6000"', false)->assertSee('maxlength="120"', false);
        $this->assertStringContainsString('class="x-hp"', $page->getContent());
    }

    public function test_the_form_carries_the_live_count_marker_exactly_seven_times(): void
    {
        $this->assertSame(7, substr_count($this->get('/conferences/exnext/submit')->getContent(), 'data-input="subw"'));
    }

    public function test_the_submit_tab_is_marked_current(): void
    {
        $html = $this->get('/conferences/exnext/submit')->assertOk()->getContent();

        $this->assertSame(1, preg_match_all('#<a class="x-tab"[^>]* aria-current="page"#', $html));
        $this->assertMatchesRegularExpression('#<a class="x-tab"[^>]*aria-current="page"[^>]*>Submit</a>#', $html);
    }

    public function test_the_word_limit_strands_and_days_come_from_the_conference(): void
    {
        $this->conference->forceFill(['submission_word_limit' => 650, 'submission_strands' => ['Only strand'], 'start_date' => '2027-11-09', 'end_date' => '2027-11-10'])->save();

        $this->get('/conferences/exnext/submit')->assertOk()
            ->assertSee('at most 650 words in total')->assertSee('count towards the 650 words')->assertSee('of 650 words')->assertSee('data-limit="650"', false)
            ->assertSee('Only strand')->assertDontSee('Business and markets')
            ->assertSee('Tuesday 9 November')->assertSee('Wednesday 10 November')->assertDontSee('Thursday 11 November');
    }

    public function test_what_happens_next_leaves_out_steps_without_a_date(): void
    {
        $page = $this->get('/conferences/exnext/submit')->assertOk();
        $page->assertSeeInOrder([
            'What happens next', 'You receive a confirmation by e-mail, with a link to your submission page.', 'The Scientific Committee reviews every abstract.',
            'Decisions go to the corresponding author on 15 March 2027.', 'Revised abstracts are due on 31 March 2027.', 'At least one author registers by 1 September 2027.',
        ])->assertSee('No account needed')->assertSee('Panels and workshops')
            ->assertSee('These are proposed with template B by e-mail to', false)->assertSee(config('ern.conference_email'));

        $this->conference->forceFill(['decisions_on' => null, 'register_by_on' => null])->save();
        $this->get('/conferences/exnext/submit')->assertOk()->assertDontSee('Decisions go to')->assertDontSee('At least one author registers by')
            ->assertSee('Revised abstracts are due on 31 March 2027.');
    }

    public function test_the_page_is_not_stored_by_the_browser(): void
    {
        $this->assertSame('no-store, private', $this->get('/conferences/exnext/submit')->headers->get('Cache-Control'));
        $this->assertSame('no-store, private', $this->send($this->valid(), 'preview')->headers->get('Cache-Control'));
        $this->assertSame('no-store, private', $this->send($this->valid(), 'submit')->headers->get('Cache-Control'));
        $this->assertSame('no-store, private', $this->send([], 'preview')->headers->get('Cache-Control'));
    }

    public function test_exactly_one_h1(): void
    {
        foreach (['/conferences/exnext/submit'] as $path) {
            $this->assertSame(1, substr_count($this->get($path)->getContent(), '<h1'));
        }
        $this->assertSame(1, substr_count($this->send($this->valid(), 'preview')->getContent(), '<h1'));
        $this->assertSame(1, substr_count($this->send($this->valid(), 'submit')->getContent(), '<h1'));
        $this->assertSame(1, substr_count($this->send([], 'submit')->getContent(), '<h1'));
    }

    public function test_the_view_has_no_unescaped_output(): void
    {
        foreach (['submit', 'submit/_form', 'submit/_preview', 'submit/_aside', 'submit/_abstract'] as $view) {
            $file = $view === 'submit' ? 'conferences/submit.blade.php' : 'conferences/'.$view.'.blade.php';
            $this->assertStringNotContainsString('{!!', (string) file_get_contents(resource_path('views/'.$file)), $file);
        }
        $this->assertStringNotContainsString('nl2br', (string) file_get_contents(resource_path('views/conferences/submit/_abstract.blade.php')));
    }

    public function test_the_live_count_script_counts_like_the_server(): void
    {
        $script = (string) file_get_contents(public_path('js/ern.js'));

        $this->assertStringContainsString("document.getElementById('sub-count')", $script);
        $this->assertStringContainsString('field.value.trim()', $script);
        $this->assertStringContainsString('split(/\\s+/)', $script);
        $this->assertStringContainsString("toggle('x-over'", $script);
        $this->assertStringNotContainsString('innerHTML', substr($script, (int) strpos($script, 'The live word count of the Submit tab'), 1800));
        $this->get('/conferences/exnext/submit')->assertSee('id="sub-count" aria-live="polite"', false);
    }

    public function test_a_stored_submission_shows_in_the_same_partial_as_the_preview(): void
    {
        // R5-07 and R5-09 show a stored submission with this partial: SubmissionForm::shownOf() makes its array.
        $row = Submission::factory()->create(['conference_id' => $this->conference->id, 'title' => 'A stored <i>title</i>', 'coauthors' => "Bo, Other University (example)\nCy, Third University (example)"]);

        $html = view('conferences.submit._abstract', ['abstract' => SubmissionForm::shownOf($row, 500), 'level' => 3])->render();

        $this->assertStringContainsString('A stored &lt;i&gt;title&lt;/i&gt;', $html);
        $this->assertStringContainsString('Invented Author', $html);
        $this->assertStringContainsString('Bo, Other University (example); Cy, Third University (example)', $html);
        $this->assertStringContainsString('<h3', $html);
        $this->assertStringContainsString('<h4 class="x-h4">Practical Implications</h4>', $html);
        $this->assertStringContainsString('of 500 words', $html);
    }

    // The switch and the window

    public function test_with_the_switch_off_the_tab_redirects_and_a_sent_text_is_shown(): void
    {
        $this->conference->forceFill(['submissions_on_platform' => false])->save();

        $this->get('/conferences/exnext/submit')->assertRedirect('https://old.example.test/submission/');
        foreach (['preview', 'draft', 'submit'] as $do) {
            $this->send($this->valid(['do' => $do, 'sub_title' => 'A long and invented title']))->assertOk()->assertSee('A long and invented title')
                ->assertSee('Your text is still here, so that you can copy it. Nothing was stored.')->assertDontSee('old.example.test');
        }
        $this->assertSame(0, Submission::count());
    }

    public function test_a_conference_without_a_deadline_still_redirects(): void
    {
        $this->conference->forceFill(['submission_deadline_at' => null])->save();

        $this->get('/conferences/exnext/submit')->assertRedirect('https://old.example.test/submission/');
    }

    public function test_a_draft_or_past_conference_answers_404_on_get_and_post(): void
    {
        foreach ([Conference::DRAFT, Conference::PAST] as $status) {
            $this->conference->forceFill(['status' => $status])->save();
            $this->get('/conferences/exnext/submit')->assertNotFound();
            $this->send($this->valid())->assertNotFound();
            $this->send($this->valid(), 'preview')->assertNotFound();
        }
        $this->get('/conferences/nothing-here/submit')->assertNotFound();
        $this->assertSame(0, Submission::count());
    }

    public function test_one_second_before_the_deadline_submit_works(): void
    {
        $this->travelTo('2027-03-10 04:58:59');

        $this->send($this->valid())->assertOk()->assertSee('Thank you, your abstract is submitted');
        $this->assertSame(1, Submission::count());
    }

    public function test_at_the_deadline_get_shows_the_closed_notice_and_no_form(): void
    {
        $this->travelTo('2027-03-10 04:59:00');

        $this->get('/conferences/exnext/submit')->assertOk()
            ->assertSee('The deadline has passed.')->assertSee('Submissions for EXNEXT closed on Tuesday 9 March 2027, 23:59 (Raleigh time).')
            ->assertDontSee('<form class="x-card x-form"', false)->assertDontSee('Preview and submit')->assertSee('What happens next');
    }

    public function test_submit_now_after_the_deadline_stores_nothing_and_shows_the_text(): void
    {
        $this->travelTo('2027-03-10 04:59:00');

        $this->send($this->valid(['sub_title' => 'A late invented title']))->assertOk()
            ->assertSee('The deadline has passed.')->assertSee('A late invented title')->assertSee('An invented introduction.')
            ->assertDontSee('Thank you, your abstract is submitted');
        $this->assertSame(0, Submission::count());
        Mail::assertNothingSent();
    }

    public function test_preview_after_the_deadline_is_refused(): void
    {
        $this->travelTo('2027-03-11 12:00:00');

        $this->send($this->valid(), 'preview')->assertOk()->assertSee('The deadline has passed.')->assertDontSee('Check your abstract.')->assertDontSee('Submit now');
        $this->send($this->valid(), 'edit')->assertOk()->assertSee('The deadline has passed.')->assertDontSee('Preview and submit');
        $this->send([], 'submit')->assertOk()->assertSee('The deadline has passed.');
        $this->assertSame(0, Submission::count());
    }

    public function test_the_deadline_is_shown_in_the_conference_zone(): void
    {
        $this->conference->forceFill(['timezone' => 'Europe/Berlin', 'time_label' => 'Berlin time', 'submission_deadline_at' => '2027-03-10 22:30:00'])->save();

        $this->get('/conferences/exnext/submit')->assertOk()->assertSee('Abstracts are due on Wednesday 10 March 2027, 23:30 (Berlin time).');
    }

    // Who sees what

    public function test_a_member_sees_name_and_address_as_text(): void
    {
        $member = User::factory()->create(['first_name' => 'Mina', 'last_name' => 'Invented', 'email' => 'mina@example.test']);

        $this->actingAs($member)->get('/conferences/exnext/submit')->assertOk()
            ->assertSee('We use the name and e-mail address of your account.')->assertSee('Mina Invented')->assertSee('mina@example.test')
            ->assertDontSee('name="sub_name"', false)->assertDontSee('name="sub_email"', false);
    }

    public function test_a_signed_in_user_without_the_member_role_is_treated_as_a_guest(): void
    {
        $user = User::factory()->create(['email' => 'nomember@example.test']);
        $user->roles()->delete();

        $this->actingAs($user)->get('/conferences/exnext/submit')->assertOk()->assertSee('name="sub_name"', false)->assertSee('name="sub_email"', false)
            ->assertDontSee('We use the name and e-mail address of your account.');

        $this->send($this->valid(['sub_email' => 'typed@example.test']), as: $user)->assertOk();
        $row = Submission::sole();
        $this->assertNull($row->user_id);
        $this->assertSame('typed@example.test', $row->email);
    }

    public function test_every_role_gets_the_same_form(): void
    {
        foreach ([Role::Reviewer, Role::ConferenceTeam, Role::Admin] as $role) {
            $user = User::factory()->withRoles($role)->create();
            $this->actingAs($user)->get('/conferences/exnext/submit')->assertOk()->assertSee('Preview and submit')->assertSee('We use the name and e-mail address of your account.');
        }
        $this->get('/conferences/exnext/submit')->assertOk()->assertSee('Preview and submit');
    }

    // The session

    public function test_an_expired_session_shows_the_text_again_with_a_fresh_token(): void
    {
        $this->app->instance('env', 'staging');

        $page = $this->withSession(['_token' => 'token'])->post('/conferences/exnext/submit', $this->valid(['sub_title' => 'My long invented title', '_token' => 'old-token']) + ['do' => 'submit'])
            ->assertStatus(419)->assertSee('The page was open for a long time. Your text is still here: please send it again.')
            ->assertSee('My long invented title')->assertSee('An invented introduction.')->assertSee('name="_token"', false);
        $this->assertStringNotContainsString('old-token', $page->getContent());
        $this->assertSame(0, Submission::count());
    }

    public function test_an_expired_post_from_another_site_gets_no_text(): void
    {
        $this->app->instance('env', 'staging');

        $page = $this->withSession(['_token' => 'token'])->withHeaders(['Origin' => 'https://elsewhere.example.test'])
            ->post('/conferences/exnext/submit', $this->valid(['sub_title' => 'Words from elsewhere', '_token' => 'old-token']) + ['do' => 'submit'])
            ->assertStatus(419);
        $this->assertStringNotContainsString('Words from elsewhere', $page->getContent());
        $this->assertStringNotContainsString('Your text is still here', $page->getContent());

        $page = $this->withSession(['_token' => 'token'])->withHeaders(['Sec-Fetch-Site' => 'cross-site'])
            ->post('/conferences/exnext/submit', $this->valid(['sub_title' => 'More words from elsewhere', '_token' => 'old-token']))->assertStatus(419);
        $this->assertStringNotContainsString('More words from elsewhere', $page->getContent());
    }

    public function test_a_post_without_the_csrf_token_is_refused(): void
    {
        $this->app->instance('env', 'staging');

        $this->withSession(['_token' => 'token'])->post('/conferences/exnext/submit', ['do' => 'submit'] + $this->valid())->assertStatus(419);
        $this->withSession(['_token' => 'token'])->post('/conferences/exnext/submit', ['do' => 'submit', '_token' => 'token'] + $this->valid())->assertOk()->assertSee('Thank you, your abstract is submitted');
        $this->assertSame(1, Submission::count());
    }

    public function test_an_expired_session_of_a_conference_with_the_switch_off_gets_the_plain_419(): void
    {
        $this->app->instance('env', 'staging');
        $this->conference->forceFill(['submissions_on_platform' => false])->save();

        $page = $this->withSession(['_token' => 'token'])->post('/conferences/exnext/submit', $this->valid(['sub_title' => 'Not shown']) + ['_token' => 'old'])->assertStatus(419);
        $this->assertStringNotContainsString('Not shown', $page->getContent());
    }
}
