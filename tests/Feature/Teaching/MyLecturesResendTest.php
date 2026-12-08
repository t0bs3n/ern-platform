<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Mail\MyLecturesLink;
use App\Models\LectureProposal;
use App\Models\LectureSeries;
use App\Models\ProposalFeedback;
use App\Models\TeachingLog;
use App\Models\User;
use App\Teaching\ProposalLink;
use App\Teaching\ProposalLinkResender;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use ReflectionMethod;
use Tests\TestCase;

/** R3-16: "Send me my link again". The answer is equal for every address, the work runs after it, old links stop only if the e-mail went out. */
class MyLecturesResendTest extends TestCase
{
    use MakesMyLectures;
    use RefreshDatabase;

    private const ANSWER = 'If we have a proposal from this address, we sent you the link.';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    /** The links in the one e-mail sent: url => date line. */
    private function sentLinks(): array
    {
        $sent = Mail::sent(MyLecturesLink::class);
        $this->assertCount(1, $sent);

        return $sent->first()->links;
    }

    /** @return list<string> the HTML and the plain-text part of a mail */
    private function bothParts(MyLecturesLink $mail): array
    {
        $team = (string) config('ern.lecture_team_email');

        return [$mail->render(), view('mail.my-lectures-link-text', ['links' => $mail->links, 'team' => $team])->render()];
    }

    private function tokenOf(string $url): string
    {
        return substr($url, strlen(rtrim((string) config('app.url'), '/').'/teaching/my-lectures/'));
    }

    public function test_a_known_address_gets_one_email_with_a_new_link_per_proposal(): void
    {
        [$old] = $this->proposalWithToken(['email' => 'speaker@example.test', 'created_at' => '2027-01-03 12:00:00']);
        [$new] = $this->proposalWithToken(['email' => 'speaker@example.test', 'created_at' => '2027-02-10 12:00:00']);

        $this->post('/teaching/my-lectures/link', ['email' => 'speaker@example.test'])
            ->assertRedirect('/teaching/my-lectures')->assertSessionHas('status', self::ANSWER);

        Mail::assertSent(MyLecturesLink::class, 1);
        Mail::assertSent(MyLecturesLink::class, function (MyLecturesLink $mail) {
            return $mail->hasTo('speaker@example.test') && count($mail->to) === 1 && $mail->to[0]['name'] === null
                && $mail->envelope()->subject === 'Your new link to My lectures';
        });
        $links = $this->sentLinks();
        $this->assertSame(['10 February 2027', '3 January 2027'], array_column($links, 'sent_on'));
        foreach ($links as $link) {
            $this->assertMatchesRegularExpression('#^'.preg_quote(rtrim((string) config('app.url'), '/'), '#').'/teaching/my-lectures/[A-Za-z0-9]{48}$#', $link['url']);
        }
        $this->assertSame($new->id, ProposalLink::find($this->tokenOf($links[0]['url']))->id);
        $this->assertSame($old->id, ProposalLink::find($this->tokenOf($links[1]['url']))->id);
        $rendered = Mail::sent(MyLecturesLink::class)->first()->render();
        $this->assertStringContainsString('Links you received earlier no longer work.', $rendered);
        $this->assertStringContainsString('Proposal sent on 3 January 2027', $rendered);
    }

    public function test_the_date_is_shown_in_the_zone_of_the_series(): void
    {
        $series = LectureSeries::factory()->create(['timezone' => 'Pacific/Auckland']);
        LectureProposal::factory()->create(['email' => 'speaker@example.test', 'lecture_series_id' => $series->id, 'created_at' => '2027-01-03 22:30:00']);

        $this->post('/teaching/my-lectures/link', ['email' => 'speaker@example.test']);

        $this->assertSame('4 January 2027', $this->sentLinks()[0]['sent_on']);
    }

    public function test_the_email_holds_no_title_name_description_feedback_or_status(): void
    {
        $proposal = LectureProposal::factory()->create([
            'email' => 'speaker@example.test', 'title' => 'ZZTitle', 'name' => 'ZZName Person', 'description' => 'ZZDescription', 'level' => 'Doctoral',
            'outcome' => 'declined', 'internal_notes' => 'ZZNotes', 'expertise' => 'ZZExpertise',
        ]);
        ProposalFeedback::factory()->create(['lecture_proposal_id' => $proposal->id, 'body' => 'ZZFeedback']);

        $this->post('/teaching/my-lectures/link', ['email' => 'speaker@example.test']);

        $mail = Mail::sent(MyLecturesLink::class)->first();
        $all = $mail->render().$mail->buildViewData()['team'].json_encode($mail->links);
        $text = view('mail.my-lectures-link-text', ['links' => $mail->links, 'team' => 'team@example.test'])->render();
        foreach (['ZZTitle', 'ZZName', 'ZZDescription', 'ZZFeedback', 'ZZNotes', 'ZZExpertise', 'Declined', 'Doctoral', 'declined'] as $never) {
            $this->assertStringNotContainsString($never, $all.$text);
        }
        $this->assertSame(['sent_on', 'url'], array_keys($mail->links[0]));
    }

    public function test_the_old_links_answer_404_and_the_new_ones_work(): void
    {
        [$proposal, $old] = $this->proposalWithToken(['email' => 'speaker@example.test']);

        $this->get('/teaching/my-lectures/'.$old)->assertOk();
        $this->post('/teaching/my-lectures/link', ['email' => 'speaker@example.test']);
        $new = $this->tokenOf($this->sentLinks()[0]['url']);

        $this->get('/teaching/my-lectures/'.$old)->assertNotFound();
        $this->post('/teaching/my-lectures/'.$old, ['do' => 'withdraw'])->assertNotFound();
        $this->get('/teaching/my-lectures/'.$new)->assertOk()->assertSee($proposal->title);
        $this->assertNotSame($old, $new);
    }

    public function test_an_unknown_address_gets_no_email_and_no_row_changes(): void
    {
        LectureProposal::factory()->create(['email' => 'speaker@example.test']);
        $before = DB::table('lecture_proposals')->orderBy('id')->get()->all();

        $this->post('/teaching/my-lectures/link', ['email' => 'nobody@example.test'])->assertRedirect('/teaching/my-lectures');

        Mail::assertNothingSent();
        $this->assertEquals($before, DB::table('lecture_proposals')->orderBy('id')->get()->all());
    }

    public function test_known_and_unknown_and_robot_get_the_same_answer(): void
    {
        LectureProposal::factory()->create(['email' => 'speaker@example.test']);
        $answers = [];
        foreach ([['email' => 'speaker@example.test'], ['email' => 'nobody@example.test'], ['email' => 'speaker@example.test', 'website' => 'http://spam.example']] as $i => $input) {
            $this->flushSession();
            $response = $this->post('/teaching/my-lectures/link', $input);
            $answers[$i] = [
                $response->getStatusCode(), $response->headers->get('Location'), session('status'), session('errors'),
                array_keys(session()->all()),
            ];
        }

        $this->assertSame($answers[0], $answers[1]);
        $this->assertSame($answers[0], $answers[2]);
        $this->assertSame([302, rtrim((string) config('app.url'), '/').'/teaching/my-lectures', self::ANSWER], array_slice($answers[0], 0, 3));
    }

    public function test_the_lookup_and_the_email_run_after_the_answer(): void
    {
        [$proposal, $token] = $this->proposalWithToken(['email' => 'speaker@example.test']);
        $hash = $proposal->fresh()->token_hash;

        $kernel = $this->app->make(Kernel::class);
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $response = $kernel->handle(Request::create(rtrim((string) config('app.url'), '/').'/teaching/my-lectures/link', 'POST', ['email' => 'speaker@example.test']));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame([], array_values(array_filter($queries, fn ($sql) => str_contains($sql, 'lecture_proposals'))));
        Mail::assertNothingSent();
        $this->assertSame($hash, $proposal->fresh()->token_hash);

        $this->app->make(DeferredCallbackCollection::class)->invoke();

        Mail::assertSent(MyLecturesLink::class, 1);
        $this->assertNotSame($hash, $proposal->fresh()->token_hash);
    }

    public function test_the_address_is_matched_case_and_space_insensitively(): void
    {
        LectureProposal::factory()->create(['email' => 'speaker@example.test']);

        $this->post('/teaching/my-lectures/link', ['email' => '  Speaker@Example.TEST ']);

        Mail::assertSent(MyLecturesLink::class, fn (MyLecturesLink $m) => $m->hasTo('speaker@example.test'));
    }

    public function test_a_member_proposal_and_a_withdrawn_proposal_get_new_links_too(): void
    {
        $member = User::factory()->create(['email' => 'member@example.test']);
        LectureProposal::factory()->create(['email' => 'member@example.test', 'user_id' => $member->id]);
        LectureProposal::factory()->create(['email' => 'member@example.test', 'outcome' => 'withdrawn', 'outcome_at' => now()]);
        LectureProposal::factory()->create(['email' => 'member@example.test', 'outcome' => 'declined', 'outcome_at' => now()]);

        $this->post('/teaching/my-lectures/link', ['email' => 'member@example.test']);

        $this->assertCount(3, $this->sentLinks());
    }

    public function test_another_addresses_proposals_are_untouched(): void
    {
        LectureProposal::factory()->create(['email' => 'speaker@example.test']);
        $other = LectureProposal::factory()->create(['email' => 'other@example.test']);
        $member = User::factory()->create();
        $theirs = LectureProposal::factory()->create(['email' => 'else@example.test', 'user_id' => $member->id]);
        $hashes = [$other->fresh()->token_hash, $theirs->fresh()->token_hash];

        $this->post('/teaching/my-lectures/link', ['email' => 'speaker@example.test']);

        $this->assertSame($hashes, [$other->fresh()->token_hash, $theirs->fresh()->token_hash]);
        $this->assertCount(1, $this->sentLinks());
    }

    public function test_a_failed_send_keeps_the_old_links_and_logs_no_address_or_token(): void
    {
        [$proposal, $old] = $this->proposalWithToken(['email' => 'speaker@example.test']);
        $hash = $proposal->fresh()->token_hash;
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP said no to speaker@example.test'));
        $logged = [];
        Log::shouldReceive('warning')->andReturnUsing(function ($message, $context = []) use (&$logged) {
            $logged[] = [$message, $context];
        });

        ProposalLinkResender::send('speaker@example.test');

        $this->assertSame($hash, $proposal->fresh()->token_hash);
        $this->get('/teaching/my-lectures/'.$old)->assertOk();
        $this->assertSame([['A "Send me my link again" e-mail could not be sent.', ['error' => \RuntimeException::class]]], $logged);
        $this->assertStringNotContainsString('speaker@', json_encode($logged));
    }

    public function test_the_email_is_sent_not_queued_and_the_jobs_table_stays_empty(): void
    {
        $this->assertNotInstanceOf(ShouldQueue::class, new MyLecturesLink([]));
        LectureProposal::factory()->create(['email' => 'speaker@example.test']);

        $this->post('/teaching/my-lectures/link', ['email' => 'speaker@example.test']);

        Mail::assertNotQueued(MyLecturesLink::class);
        Mail::assertSent(MyLecturesLink::class);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_nothing_is_logged_and_no_teaching_log_line_is_written(): void
    {
        LectureProposal::factory()->create(['email' => 'speaker@example.test']);
        Log::spy();

        $this->post('/teaching/my-lectures/link', ['email' => 'speaker@example.test']);
        $this->post('/teaching/my-lectures/link', ['email' => 'nobody@example.test']);

        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('info');
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_the_token_and_the_address_are_not_in_session_cache_keys_or_log(): void
    {
        LectureProposal::factory()->create(['email' => 'speaker@example.test']);
        $logFile = storage_path('logs/laravel.log');
        $before = is_file($logFile) ? filesize($logFile) : 0;

        $this->post('/teaching/my-lectures/link', ['email' => 'speaker@example.test']);
        $token = $this->tokenOf($this->sentLinks()[0]['url']);

        // The limit keys in the cache are checked on the real store in NoAddressesStoredTest.
        $stores = json_encode(session()->all()).json_encode(DB::table('sessions')->get()).json_encode(DB::table('jobs')->get());
        $this->assertStringNotContainsString($token, $stores);
        $this->assertStringNotContainsString('speaker@example.test', $stores);
        $this->assertStringNotContainsString('speaker%40', $stores);
        $this->assertSame($before, is_file($logFile) ? filesize($logFile) : 0);
    }

    public function test_the_mail_says_link_or_links_by_their_number(): void
    {
        $one = [['sent_on' => '3 January 2027', 'url' => 'https://example.test/teaching/my-lectures/'.str_repeat('a', 48)]];
        $two = [...$one, ['sent_on' => '4 January 2027', 'url' => 'https://example.test/teaching/my-lectures/'.str_repeat('b', 48)]];

        foreach ($this->bothParts(new MyLecturesLink($one)) as $text) {
            $this->assertStringContainsString('Anyone with this link can see and change this proposal. Do not forward it.', $text);
            $this->assertStringContainsString('Use the new link from now on.', $text);
        }
        foreach ($this->bothParts(new MyLecturesLink($two)) as $text) {
            $this->assertStringContainsString('Anyone with these links can see and change your proposals. Do not forward them.', $text);
            $this->assertStringContainsString('Use the new links from now on.', $text);
            $this->assertStringNotContainsString('this proposal', $text);
        }
    }

    public function test_the_honeypot_sends_nothing_and_answers_the_same(): void
    {
        $proposal = LectureProposal::factory()->create(['email' => 'speaker@example.test']);
        $hash = $proposal->fresh()->token_hash;

        foreach (['x', ['a', 'b'], str_repeat('x', 5000)] as $i => $value) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.(20 + $i)])->post('/teaching/my-lectures/link', ['email' => "speaker$i@example.test", 'website' => $value])
                ->assertRedirect('/teaching/my-lectures')->assertSessionHas('status', self::ANSWER)->assertSessionHasNoErrors();
        }

        Mail::assertNothingSent();
        $this->assertSame($hash, $proposal->fresh()->token_hash);
    }

    public function test_required_and_wrong_and_too_long_and_list_addresses_give_the_field_messages(): void
    {
        $wrong = 'Enter an e-mail address, for example you@university.edu.';
        $cases = [
            [[], 'This field is needed.'], [['email' => ''], 'This field is needed.'], [['email' => '   '], 'This field is needed.'],
            [['email' => 'not an address'], $wrong], [['email' => str_repeat('a', 250).'@example.test'], $wrong], [['email' => ['a@example.test']], $wrong],
        ];
        foreach ($cases as $i => [$input, $message]) {
            Cache::flush();
            $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.(40 + $i)])->post('/teaching/my-lectures/link', $input);
            $response->assertRedirect('/teaching/my-lectures')->assertSessionHasErrors(['email' => $message]);
        }
        Mail::assertNothingSent();
    }

    public function test_validation_errors_redirect_to_the_fixed_page_and_flash_no_input(): void
    {
        $this->from('/teaching/my-lectures/'.str_repeat('a', 48))
            ->post('/teaching/my-lectures/link', ['email' => 'secret@@example.test'])
            ->assertRedirect('/teaching/my-lectures')->assertSessionHasErrors('email');

        $this->assertNull(session()->get('_old_input'));
        $this->assertStringNotContainsString('secret@', json_encode(session()->all()));
        $page = $this->followingRedirects()->from('/x')->post('/teaching/my-lectures/link', ['email' => 'secret@@example.test'])->assertOk();
        $page->assertSee('Enter an e-mail address, for example you@university.edu.')->assertSee('Not sent.');
        $this->assertStringNotContainsString('secret@', $page->getContent());
    }

    public function test_a_post_without_csrf_is_refused_with_419(): void
    {
        $proposal = LectureProposal::factory()->create(['email' => 'speaker@example.test']);
        $hash = $proposal->fresh()->token_hash;
        // The test run switches the check off; switch it back on for this request.
        $this->app->instance('env', 'staging');

        $this->post('/teaching/my-lectures/link', ['email' => 'speaker@example.test'])->assertStatus(419);

        Mail::assertNothingSent();
        $this->assertSame($hash, $proposal->fresh()->token_hash);
    }

    public function test_a_get_on_the_link_address_is_refused(): void
    {
        $this->get('/teaching/my-lectures/link')->assertStatus(405);
    }

    public function test_the_answer_carries_no_store_no_referrer_and_noindex(): void
    {
        $response = $this->post('/teaching/my-lectures/link', ['email' => 'speaker@example.test']);

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        $this->assertStringContainsString('noindex', (string) $response->headers->get('X-Robots-Tag'));
    }

    public function test_the_guest_page_and_a_signed_in_non_member_show_the_form_and_a_member_page_does_not(): void
    {
        foreach ([null, $this->withoutMemberRole(Role::LectureTeam)] as $user) {
            $html = ($user ? $this->actingAs($user) : $this)->get('/teaching/my-lectures')->assertOk()->getContent();
            $this->assertStringContainsString('<h2 id="resend-title">Lost your link?</h2>', $html);
            $this->assertStringContainsString('Enter the e-mail address you used for your proposal. We send you a new link. Links you received earlier then stop working.', $html);
            $this->assertStringContainsString('id="f-resend-email"', $html);
            $this->assertStringContainsString('type="email"', $html);
            $this->assertStringContainsString('name="website"', $html);
            $this->assertStringContainsString('Send me my link again</button>', $html);
            $this->assertStringContainsString('action="'.route('teaching.my-lectures.link').'"', $html);
            $this->assertSame(1, substr_count($html, '<h1'));
        }

        $member = User::factory()->create();
        $this->actingAs($member)->get('/teaching/my-lectures')->assertOk()->assertDontSee('Lost your link?');
        LectureProposal::factory()->create(['user_id' => $member->id]);
        $this->actingAs($member)->get('/teaching/my-lectures')->assertOk()->assertDontSee('Lost your link?');
    }

    public function test_a_signed_in_member_posting_gets_the_same_answer_and_only_the_typed_address_is_mailed(): void
    {
        $member = User::factory()->create(['email' => 'member@example.test']);
        LectureProposal::factory()->create(['user_id' => $member->id, 'email' => 'member@example.test']);
        LectureProposal::factory()->create(['email' => 'speaker@example.test']);

        $this->actingAs($member)->post('/teaching/my-lectures/link', ['email' => 'speaker@example.test'])
            ->assertRedirect('/teaching/my-lectures')->assertSessionHas('status', self::ANSWER);

        Mail::assertSent(MyLecturesLink::class, 1);
        Mail::assertSent(MyLecturesLink::class, fn ($m) => $m->hasTo('speaker@example.test') && ! $m->hasTo('member@example.test'));
    }

    public function test_the_sender_parameter_is_marked_sensitive(): void
    {
        $parameter = (new ReflectionMethod(ProposalLinkResender::class, 'send'))->getParameters()[0];
        $this->assertNotEmpty($parameter->getAttributes(\SensitiveParameter::class));
        $constructor = (new ReflectionMethod(MyLecturesLink::class, '__construct'))->getParameters()[0];
        $this->assertNotEmpty($constructor->getAttributes(\SensitiveParameter::class));
    }

    public function test_no_raw_blade_output_in_the_new_views_and_mails(): void
    {
        foreach (['teaching/partials/resend-form', 'mail/my-lectures-link', 'mail/my-lectures-link-text'] as $view) {
            $source = (string) file_get_contents(resource_path('views/'.$view.'.blade.php'));
            $this->assertStringNotContainsString('{!!', $source, $view);
            $this->assertStringNotContainsString('@php', $source, $view);
        }
    }
}
