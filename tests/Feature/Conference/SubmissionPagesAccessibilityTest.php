<?php

namespace Tests\Feature\Conference;

use App\Models\Submission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Support\MakesMemberSubmissions;
use Tests\TestCase;

/**
 * R5-23: the accessibility pass of release 5, as far as a test can hold it: every new public address answers with one h1 and a
 * title, the Submit tab and the submission pages load nothing from outside, the new views print nothing unescaped, and the
 * notice after a refused draft preview says "Not sent." Invented data only.
 */
class SubmissionPagesAccessibilityTest extends TestCase
{
    use MakesMemberSubmissions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRevisions();
        Mail::fake();
    }

    private function assertNothingFromOutside(string $html): void
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost';
        $this->assertDoesNotMatchRegularExpression('/<(iframe|frame|frameset|embed|object)\b/i', $html);
        preg_match_all('/<(?:script|link|img|source)\b[^>]*\b(?:src|href)="([^"]*)"/i', $html, $matches);
        foreach ($matches[0] as $i => $tag) {
            if (preg_match('/^<link\b(?![^>]*rel="(?:stylesheet|modulepreload|preload)")/i', $tag)) {
                continue;
            }
            $this->assertDoesNotMatchRegularExpression('#^(?:https?:)?//(?!'.preg_quote($host, '#').'[/:])#i', $matches[1][$i], 'loads from outside: '.$tag);
        }
    }

    private function assertOneHeadingAndTitle(string $html, string $label): void
    {
        $this->assertSame(1, preg_match_all('/<h1[\s>]/i', $html), $label.' should have exactly one h1');
        $this->assertSame(1, preg_match('#<title>\s*([^<]*\S)\s*</title>#', $html), $label.' should have a page title');
        $this->assertSame(1, preg_match('#<html[^>]* lang="en"#', $html), $label.' should declare its language');
    }

    public function test_every_new_public_address_has_one_h1_and_a_title(): void
    {
        $member = $this->member();
        [$mine] = $this->makeRevising([], $member, status: Submission::SUBMITTED);
        [, $revising] = $this->makeRevising();
        [, $submitted] = $this->makeRevising([], null, status: Submission::SUBMITTED);
        [, $draft] = $this->makeDraft();

        foreach (['/conferences/exnext/submit', '/submissions/link', '/submissions/'.$draft, '/submissions/'.$revising, '/submissions/'.$submitted] as $address) {
            $this->assertOneHeadingAndTitle((string) $this->get($address)->assertOk()->getContent(), $address);
        }
        $this->assertOneHeadingAndTitle((string) $this->get('/submissions/'.str_repeat('a', 48))->assertNotFound()->getContent(), 'a link that does not work');
        $this->assertOneHeadingAndTitle((string) $this->actingAs($member)->get('/submissions/mine/'.$mine->id)->assertOk()->getContent(), 'the member page');
    }

    public function test_the_signed_out_answer_has_one_h1_and_a_title(): void
    {
        $this->app->instance('env', 'staging');
        $html = (string) $this->withSession(['_token' => 'token'])->post('/submissions/mine/1', ['do' => 'draft', '_token' => 'old-token', 'sub_title' => 'An invented unsent title'])->assertStatus(419)->getContent();

        $this->assertOneHeadingAndTitle($html, 'submissions/signed-out');
    }

    public function test_the_submit_tab_and_the_submission_pages_load_nothing_from_outside(): void
    {
        $member = $this->member();
        [$mine] = $this->makeRevising([], $member, status: Submission::SUBMITTED);
        [, $revising] = $this->makeRevising();
        [, $draft] = $this->makeDraft();
        $pages = [
            $this->get('/conferences/exnext/submit'), $this->get('/submissions/link'), $this->get('/submissions/'.$draft),
            $this->get('/submissions/'.$revising), $this->actingAs($member)->get('/submissions/mine/'.$mine->id),
        ];
        foreach ($pages as $response) {
            $html = (string) $response->assertOk()->getContent();
            $this->assertNothingFromOutside($html);
        }
    }

    public function test_no_new_view_prints_unescaped_text(): void
    {
        $files = array_merge(
            glob(resource_path('views/submissions/*.blade.php')) ?: [],
            glob(resource_path('views/conferences/submit/*.blade.php')) ?: [],
            glob(resource_path('views/conferences/submit.blade.php')) ?: [],
            glob(resource_path('views/admin/conference/submissions/*.blade.php')) ?: [],
            glob(resource_path('views/admin/conference/reviews/*.blade.php')) ?: [],
            glob(resource_path('views/mail/submission-*.blade.php')) ?: [],
            glob(resource_path('views/mail/review-*.blade.php')) ?: [],
        );
        // The plain-text versions of the mails print with {!! !!} on purpose (plain text, as in earlier releases); the HTML versions do not.
        $files = array_filter($files, fn (string $file) => ! str_ends_with($file, '-text.blade.php'));
        $this->assertGreaterThan(20, count($files));

        foreach ($files as $file) {
            $this->assertStringNotContainsString('{!!', (string) file_get_contents($file), basename($file).' prints unescaped text');
        }
    }

    public function test_a_refused_preview_on_a_draft_page_says_not_sent_and_a_refused_save_says_not_saved(): void
    {
        $this->beforeDeadline();
        [, $token] = $this->makeDraft();

        $preview = (string) $this->act($token, ['sub_title' => ''], 'preview')->getContent();
        $this->assertStringContainsString('<strong>Not sent.</strong>', $preview);

        $save = (string) $this->act($token, ['sub_title' => str_repeat('t', 301)], 'draft')->getContent();
        $this->assertStringContainsString('<strong>Not saved.</strong>', $save);
    }

    public function test_the_open_states_before_the_deadline_pass_the_same_checks(): void
    {
        // The other tests run after the deadline and see the closed states. Here the form is open.
        $this->beforeDeadline();
        $member = $this->member();
        [, $draft] = $this->makeDraft();
        [$mineDraft] = $this->makeDraft([], $member);

        $pages = [
            'the open Submit form' => (string) $this->get('/conferences/exnext/submit')->assertOk()->assertSee('name="sub_title"', false)->getContent(),
            'the draft form' => (string) $this->get('/submissions/'.$draft)->assertOk()->assertSee('name="sub_title"', false)->getContent(),
            'the draft form of a member' => (string) $this->actingAs($member)->get('/submissions/mine/'.$mineDraft->id)->assertOk()->assertSee('name="sub_title"', false)->getContent(),
            'the preview of the Submit tab' => (string) $this->send($this->valid(), 'preview')->assertOk()->assertSee('Submit now')->getContent(),
            'the preview of a draft' => (string) $this->act($draft, array_diff_key($this->valid(), ['sub_email' => 1]), 'preview')->assertOk()->assertSee('Submit now')->getContent(),
            'the received card' => (string) $this->send($this->valid())->assertOk()->assertSee('Thank you')->getContent(),
        ];
        foreach ($pages as $label => $html) {
            $this->assertOneHeadingAndTitle($html, $label);
            $this->assertNothingFromOutside($html);
        }
    }
}
