<?php

namespace Tests\Feature\Conference;

use App\Conference\SubmissionLink;
use App\Conference\SubmissionLinkResender;
use App\Enums\Role;
use App\Mail\SubmissionLinks;
use App\Models\Conference;
use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\User;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use ReflectionMethod;
use Tests\Support\MakesSubmitForm;
use Tests\TestCase;

/**
 * R5-06: "Send me my link again" for submissions. The answer is equal for every address, the work runs after it, old links stop
 * only if the e-mail went out. The clock stands at 1 March 2027 (MakesSubmitForm). Invented people only.
 */
class SubmissionResendTest extends TestCase
{
    use MakesSubmitForm;
    use RefreshDatabase;

    private const ANSWER = 'If we have a submission from this address, we sent you the link.';

    private const ADDRESS = 'wren@example.test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeConference(['name' => 'ERNC99', 'slug' => 'ernc99']);
        Mail::fake();
    }

    /** @return array{0: Submission, 1: string} The row and the token that opens it. */
    private function row(array $override = [], string $status = Submission::SUBMITTED): array
    {
        $token = Str::random(48);
        $row = Submission::factory()->status($status)->create($override + [
            'conference_id' => $this->conference->id, 'token_hash' => hash('sha256', $token),
            'reference' => $status === Submission::DRAFT ? null : 'ERNC99-'.sprintf('%03d', ++$this->made), 'email' => self::ADDRESS,
        ]);

        return [$row, $token];
    }

    private function draftRow(array $override = []): array
    {
        return $this->row($override + ['draft_saved_at' => now(), 'submitted_at' => null], Submission::DRAFT);
    }

    private function ask(string $email = self::ADDRESS, array $more = [])
    {
        return $this->post('/submissions/link', ['email' => $email] + $more);
    }

    /** @return list<array{conference: string, reference: string|null, url: string}> */
    private function sentLinks(): array
    {
        $sent = Mail::sent(SubmissionLinks::class);
        $this->assertCount(1, $sent);

        return $sent->first()->links;
    }

    /** @return list<string> the HTML and the plain-text part of a mail */
    private function bothParts(SubmissionLinks $mail): array
    {
        return [$mail->render(), view('mail.submission-links-text', ['links' => $mail->links, 'team' => (string) config('ern.conference_email')])->render()];
    }

    private function tokenOf(string $url): string
    {
        return substr($url, strlen(rtrim((string) config('app.url'), '/').'/submissions/'));
    }

    public function test_a_known_address_gets_one_email_listing_every_submission_and_draft_with_a_new_link(): void
    {
        [$submitted, $old1] = $this->row();
        [$draft, $old2] = $this->draftRow();
        $before = [$submitted->fresh()->token_hash, $draft->fresh()->token_hash];

        $this->ask()->assertRedirect('/submissions/link')->assertSessionHas('status', self::ANSWER);

        Mail::assertSent(SubmissionLinks::class, 1);
        Mail::assertSent(SubmissionLinks::class, function (SubmissionLinks $mail) {
            return $mail->hasTo(self::ADDRESS) && count($mail->to) === 1 && $mail->to[0]['name'] === null
                && $mail->cc === [] && $mail->bcc === [] && $mail->envelope()->subject === 'Your new links to My submission';
        });
        $links = $this->sentLinks();
        $this->assertCount(2, $links);
        foreach ($links as $link) {
            $this->assertMatchesRegularExpression('#^'.preg_quote(rtrim((string) config('app.url'), '/'), '#').'/submissions/[A-Za-z0-9]{48}$#', $link['url']);
        }
        $this->assertNotSame($before[0], $submitted->fresh()->token_hash);
        $this->assertNotSame($before[1], $draft->fresh()->token_hash);
        $this->assertNotSame($old1, $old2);
    }

    public function test_items_show_conference_and_reference_or_draft_newest_first(): void
    {
        $other = Conference::factory()->upcoming()->create(['name' => 'ERNC98', 'slug' => 'ernc98']);
        $this->row(['reference' => 'ERNC99-001', 'created_at' => '2027-01-03 12:00:00']);
        $this->row(['conference_id' => $other->id, 'reference' => 'ERNC98-007', 'created_at' => '2027-02-10 12:00:00']);
        $this->draftRow(['created_at' => '2027-02-10 12:00:00']);

        $this->ask();

        $mail = Mail::sent(SubmissionLinks::class)->first();
        // Same creation time: the higher id first. Then the older one.
        $this->assertSame([['ERNC99', null], ['ERNC98', 'ERNC98-007'], ['ERNC99', 'ERNC99-001']], array_map(fn ($l) => [$l['conference'], $l['reference']], $mail->links));
        [$html, $text] = $this->bothParts($mail);
        $this->assertStringContainsString('ERNC99, Draft:', $text);
        $this->assertStringContainsString('ERNC98, ERNC98-007:', $text);
        $this->assertStringContainsString('ERNC99, ERNC99-001:', $text);
        $this->assertStringContainsString('ERNC99, Draft:', $html);
        $this->assertLessThan(strpos($text, 'ERNC98, ERNC98-007:'), strpos($text, 'ERNC99, Draft:'));
        $this->assertLessThan(strpos($text, 'ERNC99, ERNC99-001:'), strpos($text, 'ERNC98, ERNC98-007:'));
    }

    public function test_the_email_holds_no_title_name_institution_text_status_feedback_or_review(): void
    {
        [$row] = $this->row([
            'title' => 'ZZTitle <script>alert(1)</script>', 'author_name' => 'ZZAuthor Person', 'affiliation' => 'ZZInstitution (example)',
            'coauthors' => 'ZZCoauthor Person, ZZOther University (example)', 'keywords' => 'zzkeyword, zzother, zzthird', 'status' => Submission::REVISING,
            'sections' => [['heading' => 'Introduction', 'text' => 'ZZAbstractText']], 'reference_list' => 'ZZReference',
        ]);
        DB::table('submission_decisions')->insert([
            'submission_id' => $row->id, 'round' => 1, 'result' => SubmissionDecision::REVISE, 'feedback' => 'ZZFeedback',
            'saved_at' => now(), 'sent_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('submission_reviews')->insert([
            'submission_id' => $row->id, 'reviewer_id' => User::factory()->create()->id, 'status' => 'done', 'recommendation' => 'accept',
            'comments' => 'ZZReviewComment', 'completed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->ask();

        $mail = Mail::sent(SubmissionLinks::class)->first();
        [$html, $text] = $this->bothParts($mail);
        $all = $html.$text.$mail->envelope()->subject.json_encode($mail->links);
        // The random private-link tokens may contain any letters ("ZZ", "accept"): take them out before searching.
        foreach ($mail->links as $link) {
            $all = str_replace([$link['url'], json_encode($link['url'])], '', $all);
        }
        $all = preg_replace('~/submissions/[A-Za-z0-9]{20,}~', '/submissions/TOKEN', $all);
        foreach (['ZZ', 'zzkeyword', '<script', 'Revisions requested', 'Revising', 'revising', 'Accepted', 'Acceptance', 'accept', 'review', 'Review', 'reviewer', 'Reviewer', 'Scientific Committee', 'feedback', 'Feedback', self::ADDRESS, 'wren@'] as $never) {
            $this->assertStringNotContainsString($never, $all, $never);
        }
        $this->assertSame(['conference', 'reference', 'url'], array_keys($mail->links[0]));
    }

    public function test_old_links_answer_the_404_page_and_new_links_open_the_page(): void
    {
        [$submitted, $old1] = $this->row(['title' => 'A submitted invented title']);
        [, $old2] = $this->draftRow();
        $this->get('/submissions/'.$old1)->assertOk();
        $this->get('/submissions/'.$old2)->assertOk();

        $this->ask();
        $links = $this->sentLinks();

        $this->get('/submissions/'.$old1)->assertNotFound()->assertSee('This link does not work anymore.');
        $this->get('/submissions/'.$old2)->assertNotFound();
        $this->post('/submissions/'.$old2, ['do' => 'draft'])->assertNotFound();
        $byRef = collect($links)->keyBy(fn ($l) => $l['reference'] ?? 'draft');
        $this->get($byRef[$submitted->reference]['url'])->assertOk()->assertSee('A submitted invented title');
        $this->get($byRef['draft']['url'])->assertOk()->assertSee('Save the draft');
    }

    public function test_an_unknown_address_gets_no_email_and_no_row_changes(): void
    {
        $this->row();
        $this->draftRow();
        $before = DB::table('submissions')->orderBy('id')->get()->all();

        $this->ask('nobody@example.test')->assertRedirect('/submissions/link')->assertSessionHas('status', self::ANSWER);

        Mail::assertNothingSent();
        $this->assertEquals($before, DB::table('submissions')->orderBy('id')->get()->all());
    }

    public function test_known_unknown_and_robot_get_byte_equal_answers(): void
    {
        $this->row();
        $answers = [];
        foreach ([[self::ADDRESS, []], ['nobody@example.test', []], [self::ADDRESS, ['website' => 'http://spam.example']]] as $i => [$email, $more]) {
            $this->flushSession();
            $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.(60 + $i)])->ask($email, $more);
            $answers[$i] = [
                $response->getStatusCode(), $response->headers->get('Location'), session('status'), session('errors'),
                array_keys(session()->all()), $response->getContent(),
            ];
        }

        $this->assertSame($answers[0], $answers[1]);
        $this->assertSame($answers[0], $answers[2]);
        $this->assertSame([302, rtrim((string) config('app.url'), '/').'/submissions/link', self::ANSWER], array_slice($answers[0], 0, 3));
    }

    public function test_the_lookup_and_the_email_run_after_the_answer(): void
    {
        [$row] = $this->row();
        $hash = $row->fresh()->token_hash;

        $kernel = $this->app->make(Kernel::class);
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $response = $kernel->handle(Request::create(rtrim((string) config('app.url'), '/').'/submissions/link', 'POST', ['email' => self::ADDRESS]));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame([], array_values(array_filter($queries, fn ($sql) => str_contains($sql, 'submissions'))));
        Mail::assertNothingSent();
        $this->assertSame($hash, $row->fresh()->token_hash);

        $this->app->make(DeferredCallbackCollection::class)->invoke();

        Mail::assertSent(SubmissionLinks::class, 1);
        $this->assertNotSame($hash, $row->fresh()->token_hash);
    }

    public function test_the_address_is_matched_case_and_space_insensitively(): void
    {
        $this->row();

        $this->ask('  Wren@Example.TEST ');

        Mail::assertSent(SubmissionLinks::class, fn (SubmissionLinks $m) => $m->hasTo(self::ADDRESS));
    }

    public function test_a_members_submission_is_renewed_by_its_stored_address_only(): void
    {
        $member = User::factory()->create(['email' => 'account@example.test']);
        $this->row(['user_id' => $member->id, 'email' => 'stored@example.test']);

        // The address of the account is not the stored address: no match.
        $this->ask('account@example.test');
        Mail::assertNothingSent();

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])->ask('stored@example.test');
        Mail::assertSent(SubmissionLinks::class, fn ($m) => $m->hasTo('stored@example.test') && ! $m->hasTo('account@example.test'));
    }

    public function test_the_address_is_checked_again_under_the_lock(): void
    {
        [$row] = $this->row();
        $hash = $row->fresh()->token_hash;
        $changed = false;
        DB::listen(function ($query) use ($row, &$changed) {
            // The first read by address: the address changes right after it (as an admin's change in R5-13 could).
            if (! $changed && str_contains(str_replace(['`', '"'], '', $query->sql), 'from submissions where email')) {
                $changed = true;
                DB::table('submissions')->where('id', $row->id)->update(['email' => 'moved@example.test']);
            }
        });

        SubmissionLinkResender::send(self::ADDRESS);

        $this->assertTrue($changed);
        Mail::assertNothingSent();
        $this->assertSame($hash, $row->fresh()->token_hash);
        $this->assertSame(0, RateLimiter::attempts(SubmissionLinkResender::siteKey()));
    }

    public function test_the_rows_are_locked_by_id_never_by_address(): void
    {
        $this->row();
        $this->draftRow();
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = strtolower(str_replace(['`', '"'], '', $query->sql));
        });

        SubmissionLinkResender::send(self::ADDRESS);

        $locking = array_values(array_filter($queries, fn ($sql) => str_contains($sql, 'for update') && str_contains($sql, 'submissions')));
        // SQLite has no FOR UPDATE and drops it from the SQL: then only the shape of the query can be checked.
        foreach ($queries as $sql) {
            if (str_contains($sql, 'for update')) {
                $this->assertStringNotContainsString('email', $sql);
            }
        }
        $byId = array_values(array_filter($queries, fn ($sql) => str_contains($sql, 'from submissions') && str_contains($sql, 'id in')));
        $this->assertNotEmpty($byId);
        $this->assertStringNotContainsString('email', $byId[0]);
        $this->assertStringContainsString('order by id', $byId[0]);
        if (DB::getDriverName() !== 'sqlite') {
            $this->assertNotEmpty($locking);
        }
    }

    public function test_another_addresses_submissions_are_untouched(): void
    {
        $this->row();
        [$other] = $this->row(['email' => 'other@example.test']);
        $member = User::factory()->create();
        [$theirs] = $this->row(['email' => 'else@example.test', 'user_id' => $member->id]);
        $hashes = [$other->fresh()->token_hash, $theirs->fresh()->token_hash];
        $stamp = $other->fresh()->updated_at;

        $this->ask();

        $this->assertSame($hashes, [$other->fresh()->token_hash, $theirs->fresh()->token_hash]);
        $this->assertEquals($stamp, $other->fresh()->updated_at);
        $this->assertCount(1, $this->sentLinks());
    }

    public function test_a_failed_send_keeps_the_old_links_and_logs_only_the_error_class(): void
    {
        [$row, $old] = $this->row();
        $hash = $row->fresh()->token_hash;
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP said no to '.self::ADDRESS));
        $logged = [];
        Log::shouldReceive('warning')->andReturnUsing(function ($message, $context = []) use (&$logged) {
            $logged[] = [$message, $context];
        });

        SubmissionLinkResender::send(self::ADDRESS);

        $this->assertSame($hash, $row->fresh()->token_hash);
        $this->get('/submissions/'.$old)->assertOk();
        $this->assertSame([['A "Send me my link again" e-mail for a submission could not be sent.', ['error' => \RuntimeException::class]]], $logged);
        $this->assertStringNotContainsString('wren@', json_encode($logged));
    }

    public function test_the_email_is_sent_not_queued_and_the_jobs_table_stays_empty(): void
    {
        $this->assertNotInstanceOf(ShouldQueue::class, new SubmissionLinks([]));
        $this->row();

        $this->ask();

        Mail::assertNotQueued(SubmissionLinks::class);
        Mail::assertSent(SubmissionLinks::class);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_no_content_log_line_and_no_log_line_on_success(): void
    {
        $this->row();
        Log::spy();

        $this->ask();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50'])->ask('nobody@example.test');

        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('info');
        $this->assertSame(0, ContentLog::count());
    }

    public function test_no_token_or_address_in_session_cache_keys_jobs_or_log(): void
    {
        $this->row();
        $logFile = storage_path('logs/laravel.log');
        $before = is_file($logFile) ? filesize($logFile) : 0;

        $this->ask();
        $token = $this->tokenOf($this->sentLinks()[0]['url']);

        // The limit keys in the cache are checked on the real store in NoAddressesStoredTest.
        $stores = json_encode(session()->all()).json_encode(DB::table('sessions')->get()).json_encode(DB::table('jobs')->get());
        $this->assertStringNotContainsString($token, $stores);
        $this->assertStringNotContainsString(self::ADDRESS, $stores);
        $this->assertStringNotContainsString('wren%40', $stores);
        $this->assertSame($before, is_file($logFile) ? filesize($logFile) : 0);
        foreach (Cache::getStore() instanceof DatabaseStore ? DB::table('cache')->pluck('key') : [] as $key) {
            $this->assertStringNotContainsString($token, (string) $key);
            $this->assertStringNotContainsString('wren', (string) $key);
        }
    }

    public function test_draft_saved_at_and_status_unchanged_by_a_renewal(): void
    {
        [$draft] = $this->draftRow(['draft_saved_at' => '2027-02-20 10:00:00']);
        [$submitted] = $this->row(['status' => Submission::ACCEPTED]);
        $this->travelTo('2027-03-02 09:00:00');

        $this->ask();

        $draft->refresh();
        $this->assertSame('2027-02-20 10:00:00', $draft->draft_saved_at->format('Y-m-d H:i:s'));
        $this->assertSame(Submission::DRAFT, $draft->status);
        $this->assertSame(Submission::ACCEPTED, $submitted->fresh()->status);
        $this->assertSame('2027-03-02 09:00:00', $draft->updated_at->format('Y-m-d H:i:s'));
    }

    public function test_a_renewal_after_a_sent_decision_ends_the_decision_link(): void
    {
        [$row] = $this->row(['status' => Submission::REVISING]);
        $decisionToken = SubmissionLink::issue($row);
        $this->get('/submissions/'.$decisionToken)->assertOk();

        $this->ask();

        $this->get('/submissions/'.$decisionToken)->assertNotFound();
        $this->get($this->sentLinks()[0]['url'])->assertOk()->assertSee('Revisions requested');
    }

    public function test_singular_and_plural_wording(): void
    {
        $one = [['conference' => 'ERNC99', 'reference' => 'ERNC99-001', 'url' => 'https://example.test/submissions/'.str_repeat('a', 48)]];
        $two = [...$one, ['conference' => 'ERNC99', 'reference' => null, 'url' => 'https://example.test/submissions/'.str_repeat('b', 48)]];

        $this->assertSame('Your new link to My submission', (new SubmissionLinks($one))->envelope()->subject);
        $this->assertSame('Your new links to My submission', (new SubmissionLinks($two))->envelope()->subject);
        foreach ($this->bothParts(new SubmissionLinks($one)) as $text) {
            $this->assertStringContainsString('A new link to your submission page was requested for this e-mail address on the website of the Esports Research Network.', $text);
            $this->assertStringContainsString('Links you received earlier no longer work.', $text);
            $this->assertStringContainsString('Anyone with this link can see your submission and, for a draft or a revision, change it. Do not forward it.', $text);
            $this->assertStringContainsString('Use the new link from now on.', $text);
            $this->assertStringContainsString('Questions? Write to '.config('ern.conference_email').'.', $text);
        }
        foreach ($this->bothParts(new SubmissionLinks($two)) as $text) {
            $this->assertStringContainsString('Anyone with these links can see your submissions and, for a draft or a revision, change them. Do not forward them.', $text);
            $this->assertStringContainsString('Use the new links from now on.', $text);
            $this->assertStringNotContainsString('this link', $text);
        }
    }

    public function test_honeypot_text_list_and_long_value_send_nothing_and_answer_the_same(): void
    {
        [$row] = $this->row();
        $hash = $row->fresh()->token_hash;

        foreach (['x', ['a', 'b'], str_repeat('x', 5000)] as $i => $value) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.(20 + $i)])->ask("wren$i@example.test", ['website' => $value])
                ->assertRedirect('/submissions/link')->assertSessionHas('status', self::ANSWER)->assertSessionHasNoErrors();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.30'])->ask(self::ADDRESS, ['website' => 'x'])->assertSessionHas('status', self::ANSWER);

        Mail::assertNothingSent();
        $this->assertSame($hash, $row->fresh()->token_hash);
    }

    public function test_required_wrong_too_long_and_list_addresses_give_the_field_messages(): void
    {
        $wrong = 'Enter an e-mail address, for example you@university.edu.';
        $cases = [
            [[], 'This field is needed.'], [['email' => ''], 'This field is needed.'], [['email' => '   '], 'This field is needed.'],
            [['email' => 'not an address'], $wrong], [['email' => str_repeat('a', 250).'@example.test'], $wrong], [['email' => ['a@example.test']], $wrong],
        ];
        foreach ($cases as $i => [$input, $message]) {
            Cache::flush();
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.(40 + $i)])->post('/submissions/link', $input)
                ->assertRedirect('/submissions/link')->assertSessionHasErrors(['email' => $message]);
        }
        Mail::assertNothingSent();
    }

    public function test_validation_redirects_to_the_fixed_page_without_kept_input(): void
    {
        $this->from('/submissions/'.str_repeat('a', 48))->post('/submissions/link', ['email' => 'secret@@example.test'])
            ->assertRedirect('/submissions/link')->assertSessionHasErrors('email');

        $this->assertNull(session()->get('_old_input'));
        $this->assertStringNotContainsString('secret@', json_encode(session()->all()));
        $page = $this->followingRedirects()->from('/x')->post('/submissions/link', ['email' => 'secret@@example.test'])->assertOk();
        $page->assertSee('Enter an e-mail address, for example you@university.edu.')->assertSee('Not sent.')->assertSee('Please check the marked field.');
        $this->assertStringNotContainsString('secret@', $page->getContent());
    }

    public function test_post_without_csrf_is_refused_419(): void
    {
        [$row] = $this->row();
        $hash = $row->fresh()->token_hash;
        // The test run switches the check off; switch it back on for this request.
        $this->app->instance('env', 'staging');

        $this->ask()->assertStatus(419);

        Mail::assertNothingSent();
        $this->assertSame($hash, $row->fresh()->token_hash);
    }

    public function test_put_and_delete_on_the_address_answer_405(): void
    {
        $this->put('/submissions/link', ['email' => self::ADDRESS])->assertStatus(405);
        $this->delete('/submissions/link')->assertStatus(405);
        Mail::assertNothingSent();
    }

    public function test_answers_carry_no_store_no_referrer_and_noindex(): void
    {
        $this->row();
        $responses = [$this->get('/submissions/link'), $this->ask()];
        for ($i = 0; $i < 6; $i++) {
            $limited = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.77'])->ask("n$i@example.test");
        }
        $responses[] = $limited;

        // The limit answer is a redirect with the error, as in R3-16.
        $this->assertSame(302, $limited->getStatusCode());
        foreach ($responses as $response) {
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
            $this->assertStringContainsString('noindex', (string) $response->headers->get('X-Robots-Tag'));
        }
        $limited->assertSessionHasErrors('limit');
    }

    public function test_form_on_submit_tab_submitted_page_and_404_page_and_not_on_the_draft_page(): void
    {
        [, $submitted] = $this->row();
        [, $draft] = $this->draftRow(['email' => 'draft@example.test']);

        $tab = $this->get('/conferences/ernc99/submit')->assertOk()->assertSee('Lost the link to your draft or submission?')->getContent();
        $page = $this->get('/submissions/'.$submitted)->assertOk()->assertSee('Lost the link?')->getContent();
        $gone = $this->get('/submissions/'.str_repeat('z', 48))->assertNotFound()->assertSee('This link does not work anymore.')->assertSee('Lost the link?')->getContent();
        foreach ([$tab, $page, $gone] as $html) {
            $this->assertStringContainsString('Enter your e-mail address below and we send it again.', $html);
            $this->assertStringContainsString('Links you received earlier then stop working.', $html);
            $this->assertStringContainsString('Send me my link again</button>', $html);
            $this->assertStringContainsString('id="f-link-email"', $html);
            $this->assertStringContainsString('name="website"', $html);
            $this->assertSame(1, substr_count($html, '<h1'));
        }
        $this->get('/submissions/'.$draft)->assertOk()->assertSee('Save the draft')->assertDontSee('Lost the link')->assertDontSee('Send me my link again');
        // The preview and the closed page are drafts too.
        $this->post('/submissions/'.$draft, ['do' => 'preview'] + $this->valid(['sub_email' => 'draft@example.test']))->assertDontSee('Send me my link again');
        $this->travelTo('2027-03-20 12:00:00');
        $this->get('/submissions/'.$draft)->assertOk()->assertSee('The deadline has passed.')->assertDontSee('Send me my link again');
    }

    public function test_forms_post_to_the_fixed_address_and_the_pages_hold_no_token(): void
    {
        [, $submitted] = $this->row();
        $action = 'action="'.route('submissions.link.send').'"';

        foreach ([
            $this->get('/submissions/'.$submitted)->assertOk()->getContent(),
            $this->get('/submissions/'.str_repeat('z', 48))->assertNotFound()->getContent(),
            $this->get('/conferences/ernc99/submit')->assertOk()->getContent(),
            $this->get('/submissions/link')->assertOk()->getContent(),
        ] as $html) {
            $this->assertStringContainsString($action, $html);
        }
        $this->assertSame(url('/submissions/link'), route('submissions.link.send'));
        foreach ([$this->get('/submissions/'.$submitted)->getContent(), $this->get('/submissions/'.str_repeat('z', 48))->getContent()] as $html) {
            $this->assertStringNotContainsString('/submissions/'.$submitted, $html);
            $this->assertStringNotContainsString('/submissions/'.str_repeat('z', 48), $html);
        }
    }

    public function test_signed_in_member_and_admin_get_the_same_answer(): void
    {
        $this->row();
        $this->row(['email' => 'author@example.test']);
        $answers = [];
        foreach ([null, User::factory()->create(['email' => 'member@example.test']), User::factory()->withRoles(Role::Admin)->create(), User::factory()->withRoles(Role::ConferenceTeam)->create()] as $i => $user) {
            Cache::flush();
            $this->flushSession();
            $response = ($user ? $this->actingAs($user) : $this)->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.(80 + $i)])->ask();
            $answers[] = [$response->getStatusCode(), $response->headers->get('Location'), session('status')];
        }

        $this->assertSame([$answers[0], $answers[0], $answers[0], $answers[0]], $answers);
        Mail::assertSent(SubmissionLinks::class, 4);
        Mail::assertSent(SubmissionLinks::class, fn ($m) => ! $m->hasTo('author@example.test') && ! $m->hasTo('member@example.test'));
    }

    public function test_link_page_has_one_h1(): void
    {
        $html = $this->get('/submissions/link')->assertOk()->assertSee('Lost the link?')->assertSee('<title>', false)->getContent();
        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertStringContainsString('<h1>Lost the link?</h1>', $html);
        $this->assertStringContainsString('Conferences</a>', $html);
        $this->assertSame(1, substr_count($html, 'method="post"'), 'one form');
    }

    public function test_the_status_shows_on_the_landing_page_after_the_answer(): void
    {
        $this->followingRedirects()->ask()->assertOk()->assertSee(self::ANSWER);
    }

    public function test_sender_parameter_marked_sensitive(): void
    {
        $parameter = (new ReflectionMethod(SubmissionLinkResender::class, 'send'))->getParameters()[0];
        $this->assertNotEmpty($parameter->getAttributes(\SensitiveParameter::class));
        $constructor = (new ReflectionMethod(SubmissionLinks::class, '__construct'))->getParameters()[0];
        $this->assertNotEmpty($constructor->getAttributes(\SensitiveParameter::class));
    }

    public function test_no_raw_blade_output_in_new_views_and_mails(): void
    {
        foreach (['submissions/_link-form', 'submissions/link', 'mail/submission-links', 'mail/submission-links-text'] as $view) {
            $source = (string) file_get_contents(resource_path('views/'.$view.'.blade.php'));
            $this->assertStringNotContainsString('{!!', $source, $view);
        }
    }
}
