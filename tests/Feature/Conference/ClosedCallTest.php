<?php

namespace Tests\Feature\Conference;

use App\Models\Conference;
use App\Models\Page;
use App\Models\Submission;
use Database\Seeders\ContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\MakesSubmitForm;
use Tests\TestCase;

/** R1-64: a call that did not run on this site is over, and the old website's address belongs to the platform. Invented data only. */
class ClosedCallTest extends TestCase
{
    use MakesSubmitForm;
    use RefreshDatabase;

    private const OLD = 'https://old.example.test/submission/';

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeConference(['submissions_on_platform' => false]);
        config(['ern.submission_url' => self::OLD]);
        Mail::fake();
    }

    public function test_the_tab_leads_to_the_old_form_until_the_minute_of_the_deadline(): void
    {
        $this->travelTo('2027-03-10 04:58:59');
        $this->get('/conferences/exnext/submit')->assertRedirect(self::OLD);
        $this->send($this->valid())->assertRedirect(self::OLD);

        $this->travelTo('2027-03-10 04:59:00');
        $this->get('/conferences/exnext/submit')->assertOk()->assertSee('The call is closed.')
            ->assertSee('Submissions for EXNEXT closed on Tuesday 9 March 2027, 23:59 (Raleigh time).')
            ->assertSee('mailto:'.config('ern.conference_email'), false)
            ->assertDontSee(self::OLD)->assertDontSee('Preview and submit')->assertDontSee('No account needed');
    }

    public function test_a_posted_form_gets_the_same_page_and_nothing_is_stored_or_sent(): void
    {
        $this->travelTo('2027-03-11 12:00:00');

        $this->send($this->valid())->assertOk()->assertSee('The call is closed.')->assertDontSee(self::OLD);
        $this->assertSame(0, Submission::count());
        Mail::assertNothingOutgoing();
    }

    public function test_too_many_tries_on_a_closed_call_answer_with_the_same_page(): void
    {
        $this->travelTo('2027-03-11 12:00:00');
        $last = null;
        for ($i = 0; $i < 61; $i++) { // the 61st post of the hour is refused by the limiter
            $last = $this->send($this->valid(), ip: '203.0.113.9');
        }
        $last->assertSee('The call is closed.')->assertDontSee(self::OLD);
        $this->assertNotNull($last->headers->get('Cache-Control'));
        $this->assertSame(0, Submission::count());
    }

    public function test_a_past_or_draft_conference_with_a_closed_call_still_answers_404(): void
    {
        $this->travelTo('2027-03-11 12:00:00');
        foreach ([Conference::DRAFT, Conference::PAST] as $status) {
            $this->conference->forceFill(['status' => $status])->save();
            $this->get('/conferences/exnext/submit')->assertNotFound();
            $this->send($this->valid())->assertNotFound();
        }
    }

    public function test_pages_do_not_invite_to_a_closed_call(): void
    {
        $link = 'href="'.url('/conferences/exnext/submit').'" class="b';
        foreach (['/conferences', '/conferences/exnext', '/'] as $path) {
            $this->get($path)->assertOk()->assertSee($link, false);
        }

        $this->travelTo('2027-03-11 12:00:00');
        foreach (['/conferences', '/conferences/exnext', '/'] as $path) {
            $this->get($path)->assertOk()->assertDontSee($link, false);
        }
        $this->get('/conferences/exnext')->assertSee('The call is closed.');
    }

    public function test_a_call_on_this_site_is_not_offered_after_its_deadline_either(): void
    {
        $this->conference->forceFill(['submissions_on_platform' => true])->save();
        $this->get('/conferences')->assertSee('Submit an Abstract');

        $this->travelTo('2027-03-11 12:00:00');
        $this->get('/conferences')->assertDontSee('Submit an Abstract');
        $this->get('/conferences/exnext/submit')->assertOk()->assertSee('The deadline has passed.');
    }

    public function test_an_old_address_that_is_our_own_never_goes_in_a_circle(): void
    {
        config(['app.url' => 'https://example.test']);
        foreach (['https://example.test/submission/', 'https://www.example.test/submission/', 'https://EXAMPLE.test/submission', ''] as $own) {
            config(['ern.submission_url' => $own]);
            $this->get('/conferences/exnext/submit')->assertOk()->assertSee('Submissions are not open here yet.')->assertDontSee('/submission/', false);
        }
        $this->conference->forceFill(['submission_deadline_at' => null])->save();
        $this->get('/conferences/exnext/submit')->assertOk()->assertSee('Submissions are not open here yet.');
        $this->get('/conferences')->assertOk()->assertDontSee('Submit an Abstract');
    }

    public function test_the_old_address_leads_to_the_ernc27_tab_with_the_closed_page(): void
    {
        $this->seed(ContentSeeder::class);
        config(['app.url' => 'https://esportsresearch.net', 'ern.submission_url' => 'https://esportsresearch.net/submission/']);
        $this->travelTo('2027-04-01 12:00:00');

        $this->get('/submission/')->assertStatus(301)->assertRedirect('/conferences/ernc27/submit');
        $this->get('/conferences/ernc27/submit')->assertOk()->assertSee('The call is closed.')->assertSee('Monday 4 January 2027, 23:59 (Raleigh time)');
    }

    public function test_the_call_text_has_no_link_to_the_old_form_or_its_files(): void
    {
        $this->seed(ContentSeeder::class);
        $body = Page::where('slug', 'ernc27-call-for-abstracts')->firstOrFail()->body;

        $this->assertStringNotContainsString('esportsresearch.net/submission', $body);
        $this->assertStringNotContainsString('wp-content', $body);
        $this->assertStringContainsString('(/conferences/ernc27/submit)', $body);
    }

    public function test_the_migration_corrects_loaded_content_and_leaves_changed_lines_and_a_set_deadline(): void
    {
        $this->seed(ContentSeeder::class);
        $old = "- **Presentations:** through the [online submission form](https://esportsresearch.net/submission/).\n"
            .'- **Templates:** [Abstract template A (Word)](https://esportsresearch.net/wp-content/uploads/2026/11/ERNC27_Abstract_Template.docx) · '
            ."[Panel and workshop proposal form B (Word)](https://esportsresearch.net/wp-content/uploads/2026/11/ERNC27_Panel_Workshop_Template.docx)\n\nMore.";
        $page = fn () => DB::table('pages')->where('slug', 'ernc27-call-for-abstracts');
        $conference = fn () => DB::table('conferences')->where('slug', 'ernc27');
        $migration = require database_path('migrations/2027_02_01_100000_close_the_ernc27_call.php');

        $page()->update(['body' => $old]);
        $conference()->update(['submission_deadline_at' => null]);
        $migration->up();
        $this->assertSame("- **Presentations:** through the [online submission form](/conferences/ernc27/submit).\n- **Templates:** if you need template A or B, write to ernc@esportsresearch.net.\n\nMore.", $page()->value('body'));
        $this->assertStringStartsWith('2027-01-05 04:59:00', (string) $conference()->value('submission_deadline_at'));

        // Saved once in the admin area: the browser sends \r\n.
        $page()->update(['body' => str_replace("\n", "\r\n", $old)]);
        $migration->up();
        $this->assertSame("- **Presentations:** through the [online submission form](/conferences/ernc27/submit).\r\n- **Templates:** if you need template A or B, write to ernc@esportsresearch.net.\r\n\r\nMore.", $page()->value('body'));

        $page()->update(['body' => 'Changed by the team.']);
        $conference()->update(['submission_deadline_at' => '2027-01-12 04:59:00']);
        $migration->up();
        $this->assertSame('Changed by the team.', $page()->value('body'));
        $this->assertStringStartsWith('2027-01-12 04:59:00', (string) $conference()->value('submission_deadline_at'));
        $this->assertFalse(Conference::where('slug', 'ernc27')->firstOrFail()->submissions_on_platform);
    }
}
