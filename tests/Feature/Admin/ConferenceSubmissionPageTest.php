<?php

namespace Tests\Feature\Admin;

use App\Conference\SubmissionWindow;
use App\Conference\WordCount;
use App\Enums\Role;
use App\Models\Conference;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** R5-07: the page of one submission for the conference team. */
class ConferenceSubmissionPageTest extends TestCase
{
    use RefreshDatabase;

    private Conference $conference;

    private User $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2028-12-01 12:00:00');
        $this->conference = Conference::factory()->upcoming()->create([
            'slug' => 'ernc28', 'name' => 'ERNC28', 'submissions_on_platform' => true, 'submission_word_limit' => 600,
            'timezone' => 'America/New_York', 'time_label' => 'Raleigh time',
        ]);
        $this->team = User::factory()->withRoles(Role::ConferenceTeam)->create();
    }

    /** @param array<string, mixed> $attributes */
    private function open(array $attributes = []): TestResponse
    {
        $submission = Submission::factory()->create($attributes + ['conference_id' => $this->conference->id]);

        return $this->actingAs($this->team)->get('/admin/conference/ernc28/submissions/'.$submission->id);
    }

    public function test_shows_the_abstract_as_in_the_preview(): void
    {
        $sections = [];
        foreach (SubmissionWindow::HEADINGS as $heading) {
            $sections[] = ['heading' => $heading, 'text' => 'Invented text of '.$heading.' here.'];
        }
        $response = $this->open([
            'reference' => 'ERNC28-007', 'title' => 'An invented page title', 'author_name' => 'Ada Invented', 'affiliation' => 'Example University (example)',
            'coauthors' => "Bo Invented, Example Institute (example)\nCy Invented, Another Institute (example)", 'strand' => 'Players and teams', 'format' => 'poster',
            'sections' => $sections, 'reference_list' => "First invented reference.\nSecond invented reference.", 'keywords' => 'alpha, beta',
            'submitted_at' => '2028-11-20 15:30:00',
        ]);

        $response->assertOk()->assertSee('ERNC28-007 · Players and teams · Poster')->assertSee('An invented page title')
            ->assertSee('Ada Invented, Example University (example); Bo Invented, Example Institute (example); Cy Invented, Another Institute (example)')
            ->assertSee('All submissions of ERNC28')->assertSee('1. Reviews')->assertSee('No reviewer yet.')
            ->assertSee('Each reviewer writes comments and a recommendation. The final editor, one person for all submissions, decides.')
            ->assertSee('2. Final decision by the editor')->assertSee('Not decided.')->assertSee('The abstract')
            ->assertSee('Submitted on 20 November 2028, 10:30 (Raleigh time)')->assertDontSee('Revised on')
            ->assertSee('First invented reference.')->assertSee('Second invented reference.')->assertSee('Keywords:')->assertSee('alpha, beta')
            ->assertSeeInOrder(SubmissionWindow::HEADINGS);
        $words = WordCount::of(array_column($sections, 'text'), "First invented reference.\nSecond invented reference.");
        $response->assertSee($words.' of 600 words');
    }

    public function test_paragraphs_split_on_blank_lines_also_with_crlf(): void
    {
        $response = $this->open(['sections' => [['heading' => 'Introduction', 'text' => "First paragraph.\r\n\r\nSecond paragraph."]]]);

        $response->assertSee('<p>First paragraph.</p>', false)->assertSee('<p>Second paragraph.</p>', false);
    }

    public function test_days_listed_or_none_given(): void
    {
        $this->open(['unavailable_days' => ['2029-11-14', '2029-11-12']])->assertSeeInOrder(['Days on which the authors cannot present', 'Monday 12 November 2029', 'Wednesday 14 November 2029'])
            ->assertDontSee('None given.');
        $this->open(['unavailable_days' => null])->assertSee('None given.');
    }

    public function test_first_version_only_when_revised(): void
    {
        $this->open()->assertDontSee('Show the first version')->assertDontSee('Revised on');

        $this->open([
            'status' => Submission::REVISED, 'revised_at' => '2028-11-25 20:00:00',
            'before_revision' => ['title' => 'The first invented title', 'sections' => [['heading' => 'Purpose', 'text' => 'The first invented purpose.']], 'reference_list' => 'The first invented reference.', 'keywords' => 'first, invented'],
        ])->assertSee('Show the first version')->assertSee('The first invented title')->assertSee('The first invented purpose.')
            ->assertSee('The first invented reference.')->assertSee('first, invented')->assertSee('Revised on 25 November 2028, 15:00 (Raleigh time)');
    }

    public function test_the_email_address_is_only_inside_the_contact_form_for_the_team_and_never_a_token_or_a_reviewer_form(): void
    {
        $submission = Submission::factory()->create(['conference_id' => $this->conference->id, 'email' => 'unique.private.person@mail.invalid']);

        // R5-13 (decided by Tobi on 15 December 2026): once, as the value of the field of the contact form, for the team and admins.
        $html = $this->actingAs($this->team)->get('/admin/conference/ernc28/submissions/'.$submission->id)->assertOk()
            ->assertDontSee($submission->token_hash)->assertDontSee('Assign')->assertDontSee('Your recommendation')->getContent();
        $this->assertSame(1, substr_count($html, 'unique.private.person@mail.invalid'));
        $this->assertStringContainsString('name="email" type="email" maxlength="255" value="unique.private.person@mail.invalid"', $html);

        $editor = User::factory()->withRoles(Role::FinalEditor)->create();
        $page = $this->actingAs($editor)->get('/admin/conference/ernc28/submissions/'.$submission->id)->assertOk()
            ->assertDontSee($submission->token_hash)->assertDontSee('<form', false)->assertDontSee('Assign')->assertDontSee('Your recommendation');
        $this->assertStringNotContainsString('mail.invalid', $page->getContent());
    }

    public function test_script_in_every_typed_field_shows_as_text(): void
    {
        $script = fn (string $n) => '<script>alert("'.$n.'")</script>';
        $sections = array_map(fn (string $heading) => ['heading' => $heading, 'text' => $script('section')], SubmissionWindow::HEADINGS);
        $response = $this->open([
            'title' => $script('title'), 'author_name' => $script('name'), 'affiliation' => $script('affiliation'), 'coauthors' => $script('coauthors'),
            'strand' => $script('strand'), 'sections' => $sections, 'reference_list' => $script('references'), 'keywords' => $script('keywords'),
            'status' => Submission::REVISED, 'revised_at' => now(),
            'before_revision' => ['title' => $script('first-title'), 'sections' => [['heading' => 'Purpose', 'text' => $script('first-section')]], 'reference_list' => $script('first-references'), 'keywords' => $script('first-keywords')],
        ]);

        $response->assertOk()->assertDontSee('<script>alert', false);
        foreach (['title', 'name', 'affiliation', 'coauthors', 'strand', 'section', 'references', 'keywords', 'first-title', 'first-section', 'first-references', 'first-keywords'] as $field) {
            $response->assertSee('&lt;script&gt;alert(&quot;'.$field.'&quot;)&lt;/script&gt;', false);
        }
    }

    public function test_page_title_holds_the_reference_not_the_title(): void
    {
        $response = $this->open(['reference' => 'ERNC28-012', 'title' => 'A very invented title']);

        $response->assertSee('<title>ERNC28-012 | ERNC28 | Admin area', false);
        $this->assertStringNotContainsString('A very invented title', substr($response->getContent(), 0, (int) strpos($response->getContent(), '</title>')));
    }

    public function test_exactly_one_h1(): void
    {
        $this->assertSame(1, substr_count($this->open()->getContent(), '<h1'));
    }
}
