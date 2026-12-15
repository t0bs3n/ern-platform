<?php

namespace Tests\Feature\Conference;

use App\Conference\SubmissionDeleter;
use App\Models\Submission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\MakesRevisions;
use Tests\TestCase;

/**
 * R5-38: a post from the site itself to a link that does not work (renewed, unknown or deleted) shows the posted text read-only on the
 * 404 page, so that an author does not lose what they typed. Nothing is stored. Invented data only.
 */
class SubmissionLinkRenewedTextTest extends TestCase
{
    use MakesRevisions;
    use RefreshDatabase;

    private const SENTENCE = 'Your text is still here, so that you can copy it. Nothing was stored.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRevisions();
        Mail::fake();
    }

    /** A post with a fixed session token, so that two answers can be compared byte by byte. */
    private function post404(string $token, string $do, array $fields, array $headers = [])
    {
        return $this->withSession(['_token' => 'fixed-token'])->post('/submissions/'.$token, ['do' => $do, '_token' => 'fixed-token'] + $fields, $headers);
    }

    private function fields(array $override = []): array
    {
        return $this->valid($override + ['sub_title' => 'My typed draft title', 'sub_s2' => 'Typed method text kept for copying.']);
    }

    /** A draft whose link was renewed: the row stays, the old token no longer matches. */
    private function renewed(): string
    {
        [$row, $old] = $this->makeDraft();
        $row->forceFill(['token_hash' => hash('sha256', Str::random(48))])->save();

        return $old;
    }

    public function test_a_renewed_draft_link_shows_the_posted_text_read_only_with_the_sentence(): void
    {
        $old = $this->renewed();
        foreach (['draft', 'preview', 'submit', 'edit', 'delete', 'delete-now'] as $do) {
            $page = $this->post404($old, $do, $this->fields())->assertNotFound()
                ->assertSee('This link does not work anymore.')->assertSee(self::SENTENCE)
                ->assertSee('My typed draft title')->assertSee('Typed method text kept for copying.')
                ->assertSee('Send me my link again')->assertSee('Lost the link?');
            $html = $page->getContent();
            $this->assertStringNotContainsString($old, $html, $do);
            $this->assertStringNotContainsString('<textarea', $html, $do);
            $this->assertStringNotContainsString('sub_title', $html, $do);
            $this->assertSame(1, substr_count($html, '<h1'), $do);
            $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
            $this->assertStringContainsString('private', (string) $page->headers->get('Cache-Control'));
            $this->assertStringContainsString(' words', $html);
            $this->assertStringNotContainsString(' of 500 words', $html);
        }
        Mail::assertNothingSent();
    }

    public function test_a_script_in_the_text_shows_as_text(): void
    {
        $old = $this->renewed();
        $html = $this->post404($old, 'draft', $this->fields(['sub_title' => '<script>alert(1)</script>', 'sub_s0' => '<img src=x onerror=alert(2)>', 'sub_affiliation' => '"><b>x</b>']))
            ->assertNotFound()->getContent();

        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(2)&gt;', $html);
        $this->assertStringNotContainsString('<b>x</b>', $html);
    }

    public function test_a_renewed_an_unknown_and_a_deleted_token_give_the_same_bytes(): void
    {
        $renewed = $this->renewed();
        [$row, $deleted] = $this->makeDraft();
        DB::transaction(fn () => SubmissionDeleter::remove(Submission::query()->lockForUpdate()->findOrFail($row->id)));
        $this->assertNull(Submission::query()->find($row->id));
        $unknown = Str::random(48);

        foreach (['draft', 'revision-submit'] as $do) {
            $answers = [];
            foreach ([$renewed, $unknown, $deleted] as $token) {
                $response = $this->post404($token, $do, $this->fields())->assertNotFound()->assertSee(self::SENTENCE);
                $answers[] = $response->getContent();
                $this->assertStringNotContainsString($token, $response->getContent());
            }
            $this->assertSame($answers[0], $answers[1], $do);
            $this->assertSame($answers[0], $answers[2], $do);
        }
        // A GET gives the same bytes for all three, too, and shows no text.
        $plain = [];
        foreach ([$renewed, $unknown, $deleted] as $token) {
            $plain[] = $this->get('/submissions/'.$token)->assertNotFound()->assertDontSee(self::SENTENCE)->getContent();
        }
        $this->assertSame($plain[0], $plain[1]);
        $this->assertSame($plain[0], $plain[2]);
    }

    public function test_an_expired_page_and_an_unknown_link_show_the_text_too(): void
    {
        $old = $this->renewed();
        $this->app->instance('env', 'staging');

        // The old tab's session ran out as well: 419 for the site itself, which gives the same page.
        $this->withSession(['_token' => 'token'])->post('/submissions/'.$old, ['do' => 'draft', '_token' => 'old-token'] + $this->fields())
            ->assertNotFound()->assertSee(self::SENTENCE)->assertSee('My typed draft title');
        // From another site: plain 419.
        $this->withSession(['_token' => 'token'])->post('/submissions/'.$old, ['do' => 'draft', '_token' => 'old-token'] + $this->fields(), ['Origin' => 'https://elsewhere.example.test'])
            ->assertStatus(419)->assertDontSee('My typed draft title');
    }

    public function test_a_revising_rows_renewed_link_shows_the_posted_text_for_the_revision_words(): void
    {
        [$row, $old] = $this->makeRevising();
        $row->forceFill(['token_hash' => hash('sha256', Str::random(48))])->save();
        $before = $row->fresh()->getAttributes();

        foreach (['revise', 'revision-edit', 'revision-preview', 'revision-submit'] as $do) {
            $this->post404($old, $do, $this->revisionFields(['sub_title' => 'My typed revision title']))->assertNotFound()
                ->assertSee('This link does not work anymore.')->assertSee(self::SENTENCE)->assertSee('My typed revision title')
                ->assertSee('The revised invented methods with the sponsors named.');
        }
        $this->assertSame($before, $row->fresh()->getAttributes());
        $this->assertSame(Submission::REVISING, $row->fresh()->status);
        Mail::assertNothingSent();
    }

    public function test_a_post_from_another_site_a_get_another_word_or_no_text_show_the_plain_page(): void
    {
        $old = $this->renewed();
        $text = 'My typed draft title';

        foreach ([['Origin' => 'https://elsewhere.example.test'], ['Sec-Fetch-Site' => 'cross-site'], ['Sec-Fetch-Site' => 'same-site'], ['Origin' => 'null']] as $headers) {
            $this->post404($old, 'draft', $this->fields(), $headers)->assertNotFound()->assertSee('This link does not work anymore.')
                ->assertDontSee($text)->assertDontSee(self::SENTENCE);
        }
        // A header from the site itself still shows it.
        $this->post404($old, 'draft', $this->fields(), ['Sec-Fetch-Site' => 'same-origin'])->assertSee($text);

        $this->get('/submissions/'.$old.'?sub_title=Query+title&do=draft')->assertNotFound()->assertDontSee('Query title')->assertDontSee(self::SENTENCE);
        foreach (['', 'DRAFT', 'save', 'delete_now', 'view'] as $do) {
            $this->post404($old, $do, $this->fields())->assertNotFound()->assertDontSee($text, false)->assertDontSee(self::SENTENCE);
        }
        $this->withSession(['_token' => 'fixed-token'])->post('/submissions/'.$old, $this->fields() + ['_token' => 'fixed-token'])->assertNotFound()->assertDontSee($text);
        // The word with nothing typed: the plain page.
        $this->post404($old, 'draft', [])->assertNotFound()->assertDontSee(self::SENTENCE);
        $this->post404($old, 'draft', ['sub_days' => ['2027-11-10'], 'sub_name' => 'Only A Name'])->assertNotFound()->assertDontSee(self::SENTENCE);
    }

    public function test_a_working_link_is_not_changed(): void
    {
        $this->travelTo('2027-03-01 12:00:00');
        [$row, $token] = $this->makeDraft();

        $this->post404($token, 'draft', $this->fields(['sub_title' => 'Saved by the working link']))->assertOk()->assertDontSee(self::SENTENCE);
        $this->assertSame('Saved by the working link', $row->fresh()->title);
        // A wrong shape of token is the site's normal 404 page, with no typed text.
        $this->post404('short', 'draft', $this->fields())->assertNotFound()->assertDontSee('My typed draft title');
    }

    public function test_nothing_typed_is_in_the_session_a_log_the_cache_or_any_table(): void
    {
        config(['session.driver' => 'database']);
        Log::spy();
        $old = $this->renewed();
        $marker = 'Zq7RenewedMarker';

        // Control: an ordinary page writes a session row, so that this check can fail.
        $this->get('/')->assertOk();
        $this->assertGreaterThan(0, DB::table('sessions')->count(), 'No session row was written, so this check could not fail.');
        $this->withSession([])->post('/submissions/'.$old, ['do' => 'draft', 'sub_title' => $marker.' title', 'sub_s0' => $marker.' text'])
            ->assertNotFound()->assertSee($marker.' title');

        foreach (DB::table('sessions')->get() as $row) {
            $text = json_encode($row).base64_decode((string) $row->payload);
            $this->assertStringNotContainsString($old, $text);
            $this->assertStringNotContainsString($marker, $text);
            $this->assertStringNotContainsString('/submissions/', $text);
        }
        foreach (['info', 'debug', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'] as $level) {
            Log::shouldNotHaveReceived($level);
        }
        foreach (Schema::getTableListing() as $table) {
            $json = (string) json_encode(DB::table($table)->get());
            $this->assertStringNotContainsString($marker, $json, $table);
            if (! in_array(Str::afterLast($table, '.'), ['submissions', 'sessions'], true)) {
                $this->assertStringNotContainsString($old, $json, $table);
            }
        }
        $store = Cache::getStore();
        $cache = json_encode((new \ReflectionProperty($store, 'storage'))->getValue($store));
        $this->assertStringNotContainsString($marker, $cache);
        $this->assertStringNotContainsString($old, $cache);
        $this->assertSame(0, DB::table('content_log')->count());
    }

    /** The 419 path: in production the post has no valid session token, and the handler gives the page with the text. */
    public function test_the_three_headers_are_on_the_answer_with_text_on_the_419_path(): void
    {
        $old = $this->renewed();
        $this->app['env'] = 'production';

        $response = $this->post('/submissions/'.$old, ['do' => 'draft'] + $this->fields());
        $response->assertNotFound()->assertSee(self::SENTENCE);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        $this->assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'));
    }

    /** The normal path (a valid session token, through act()) in production. */
    public function test_the_three_headers_are_on_the_answer_with_text_on_the_normal_path(): void
    {
        $old = $this->renewed();
        $this->app['env'] = 'production';

        $response = $this->post404($old, 'draft', $this->fields());
        $response->assertNotFound()->assertSee(self::SENTENCE)->assertSee('My typed draft title');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        $this->assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'));
    }

    public function test_the_419_path_with_a_revision_word_on_a_renewed_revising_link_shows_the_text(): void
    {
        [$row, $old] = $this->makeRevising();
        $row->forceFill(['token_hash' => hash('sha256', Str::random(48))])->save();
        $before = $row->fresh()->getAttributes();
        $this->app->instance('env', 'staging');

        foreach (['revision-preview', 'revision-submit'] as $do) {
            $page = $this->withSession(['_token' => 'token'])->post('/submissions/'.$old, ['do' => $do, '_token' => 'old-token'] + $this->revisionFields(['sub_title' => 'My typed revision title']))
                ->assertNotFound()->assertSee('This link does not work anymore.')->assertSee(self::SENTENCE)->assertSee('My typed revision title');
            $this->assertStringNotContainsString($old, $page->getContent());
            $this->assertStringNotContainsString('old-token', $page->getContent());
        }
        // From another site it stays the plain 419.
        $this->withSession(['_token' => 'token'])->post('/submissions/'.$old, ['do' => 'revision-submit', '_token' => 'old-token'] + $this->revisionFields(), ['Origin' => 'https://elsewhere.example.test'])
            ->assertStatus(419)->assertDontSee('My typed revision title');
        $this->assertSame($before, $row->fresh()->getAttributes());
        Mail::assertNothingSent();
    }

    public function test_the_request_limit_still_applies_and_a_429_is_plain_for_an_unknown_link(): void
    {
        $old = $this->renewed();
        $net = ['REMOTE_ADDR' => '203.0.113.77'];
        for ($i = 0; $i < 60; $i++) {
            $this->withServerVariables($net)->get('/submissions/'.$old)->assertNotFound();
        }

        $this->withServerVariables($net)->post('/submissions/'.$old, ['do' => 'draft'] + $this->fields())->assertStatus(429)
            ->assertDontSee('My typed draft title');
    }
}
