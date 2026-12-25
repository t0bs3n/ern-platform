<?php

namespace Tests\Feature\Conference;

use App\Conference\SubmissionLimits;
use App\Mail\SubmissionDraftSaved;
use App\Models\Submission;
use App\Models\User;
use App\Support\LimitKey;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Tests\Support\MakesSubmitForm;
use Tests\TestCase;

/**
 * R5-04: "Save as a draft" on the Submit tab. The clock stands at 1 March 2027, 12:00 UTC (07:00 in Raleigh); the deadline is
 * 9 March 2027, 23:59 in New York. Invented data only.
 */
class SubmitDraftTest extends TestCase
{
    use MakesSubmitForm;
    use RefreshDatabase;

    private const NEED = 'Enter your e-mail address. The link to your draft goes there.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeConference();
    }

    /** @return list<SubmissionDraftSaved> */
    private function sent(): array
    {
        $list = [];
        Mail::assertSent(SubmissionDraftSaved::class, function (SubmissionDraftSaved $mail) use (&$list) {
            $list[] = $mail;

            return true;
        });

        return $list;
    }

    public function test_the_submit_tab_shows_save_as_a_draft(): void
    {
        $this->get('/conferences/exnext/submit')->assertOk()
            ->assertSee('Preview and submit')->assertSee('name="do" value="draft"', false)->assertSee('Save as a draft')
            ->assertDontSee('Save the draft')->assertDontSee('Draft, last saved at');
    }

    public function test_a_guest_draft_needs_only_a_valid_address(): void
    {
        Mail::fake();

        $this->send(['sub_email' => 'Wren@Example.Test'], 'draft')->assertOk()->assertSee('Your draft is saved');

        $row = Submission::sole();
        $this->assertSame('wren@example.test', $row->email);
        $this->assertNull($row->title);
        $this->assertNull($row->format);
        $this->assertNull($row->strand);
        $this->assertNull($row->author_name);
        $this->assertNull($row->affiliation);
        $this->assertNull($row->keywords);
        $this->assertNull($row->coauthors);
        $this->assertNull($row->reference_list);
        $this->assertNull($row->unavailable_days);
        $this->assertCount(6, $row->sections);
        $this->assertSame(['Introduction', 'Purpose', 'Methods', 'Results', 'Practical Implications', 'Conclusion'], array_column($row->sections, 'heading'));
        $this->assertSame([''], array_values(array_unique(array_column($row->sections, 'text'))));
        Mail::assertSentCount(1);
    }

    public function test_a_missing_or_wrong_address_shows_the_draft_message_and_stores_nothing(): void
    {
        Mail::fake();

        foreach (['', 'not-an-address', str_repeat('a', 250).'@example.test'] as $address) {
            $this->send($this->valid(['sub_email' => $address]), 'draft')->assertStatus(422)->assertSee(self::NEED)
                ->assertSee('Save as a draft')->assertSee($this->valid()['sub_s0']);
        }
        $this->send(['sub_email' => ['a@example.test']], 'draft')->assertStatus(422)->assertSee(self::NEED);

        $this->assertSame(0, Submission::count());
        Mail::assertNothingSent();
    }

    public function test_each_length_on_a_draft_at_the_limit_and_one_above(): void
    {
        Mail::fake();
        $references = implode("\n", [str_repeat('r', 1000), ...array_fill(0, 15, str_repeat('r', 999))]);
        $keywords = implode(', ', array_fill(0, 6, str_repeat('k', 60))).', '.str_repeat('b', 28);
        $fine = [
            'sub_title' => str_repeat('t', 300), 'sub_name' => str_repeat('n', 120), 'sub_affiliation' => str_repeat('a', 150),
            'sub_coauthors' => 'Co Author, '.str_repeat('i', 639), 'sub_s0' => str_repeat('s', 6000), 'sub_s5' => str_repeat('s', 6000),
            'sub_references' => $references, 'sub_keywords' => $keywords,
        ];
        $this->assertSame(650, mb_strlen($fine['sub_coauthors']));
        $this->assertSame(16000, mb_strlen($references));
        $this->assertSame(400, mb_strlen($keywords));

        $this->send($fine + ['sub_email' => 'limit@example.test'], 'draft')->assertOk()->assertSee('Your draft is saved');
        $this->assertSame(1, Submission::count());

        $above = [
            'sub_title' => str_repeat('t', 301), 'sub_name' => str_repeat('n', 121), 'sub_affiliation' => str_repeat('a', 151),
            'sub_coauthors' => 'Co Author, '.str_repeat('i', 640), 'sub_s0' => str_repeat('s', 6001), 'sub_s5' => str_repeat('s', 6001),
            'sub_references' => $references.'r', 'sub_keywords' => $keywords.'b',
        ];
        foreach ($above as $field => $value) {
            $this->send([$field => $value, 'sub_email' => 'limit@example.test'], 'draft')->assertStatus(422)->assertSee('This is too long.');
        }
        $this->send(['sub_keywords' => str_repeat('k', 61), 'sub_email' => 'limit@example.test'], 'draft')->assertStatus(422)->assertSee('Each keyword can have at most 60 characters.');
        $this->send(['sub_references' => implode("\n", array_fill(0, 81, 'r')), 'sub_email' => 'limit@example.test'], 'draft')->assertStatus(422)->assertSee('Use at most 80 lines.');
        $this->send(['sub_coauthors' => implode("\n", array_fill(0, 30, 'Co Author')), 'sub_email' => 'limit@example.test'], 'draft')->assertStatus(422)->assertSee('Use at most 29 lines.');
        $this->assertSame(1, Submission::count());
    }

    public function test_the_number_of_keywords_and_the_boxes_are_not_checked_on_a_draft(): void
    {
        Mail::fake();

        $this->send(['sub_email' => 'few@example.test', 'sub_keywords' => 'one'], 'draft')->assertOk();
        $this->send(['sub_email' => 'many@example.test', 'sub_keywords' => 'a, b, c, d, e, f, g'], 'draft')->assertOk();

        $this->assertSame(2, Submission::count());
    }

    public function test_a_forged_format_strand_or_day_is_refused_on_a_draft(): void
    {
        Mail::fake();

        foreach ([['sub_format' => 'keynote'], ['sub_strand' => 'No such strand'], ['sub_days' => ['2030-01-01']], ['sub_days' => ['2027-11-10', '2027-11-10']]] as $forged) {
            $this->send($forged + ['sub_email' => 'forged@example.test'], 'draft')->assertStatus(422)->assertSee('Please choose one.');
        }
        $this->assertSame(0, Submission::count());
        $this->send(['sub_format' => 'poster', 'sub_strand' => 'Technology', 'sub_days' => ['2027-11-11'], 'sub_email' => 'fine@example.test'], 'draft')->assertOk();
        $this->assertSame(['2027-11-11'], Submission::sole()->unavailable_days);
    }

    public function test_a_draft_above_the_word_limit_is_saved(): void
    {
        Mail::fake();
        $words = implode(' ', array_fill(0, 600, 'word'));

        $this->send(['sub_email' => 'long@example.test', 'sub_s0' => $words], 'draft')->assertOk()->assertSee('Your draft is saved');

        $this->assertSame($words, Submission::sole()->sectionText('Introduction'));
    }

    public function test_a_draft_row_has_status_draft_token_hash_no_reference_and_unticked_boxes(): void
    {
        Mail::fake();
        $data = $this->valid(['sub_email' => 'Row@Example.Test', 'sub_days' => ['2027-11-09', '2027-11-11']]);

        $this->send($data, 'draft')->assertOk();

        $row = Submission::sole();
        $this->assertSame(Submission::DRAFT, $row->status);
        $this->assertNull($row->reference);
        $this->assertNull($row->submitted_at);
        $this->assertNull($row->user_id);
        $this->assertSame($this->conference->id, $row->conference_id);
        $this->assertSame('row@example.test', $row->email);
        $this->assertFalse($row->registration_promised);
        $this->assertFalse($row->coauthors_agreed);
        $this->assertTrue($row->draft_saved_at->equalTo(now()));
        $this->assertSame($data['sub_title'], $row->title);
        $this->assertSame('Ada Beispiel', $row->author_name);
        $this->assertSame('An invented method.', $row->sectionText('Methods'));
        $this->assertSame('games, teams, invented', $row->keywords);
        $this->assertSame(['2027-11-09', '2027-11-11'], $row->unavailable_days);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', (string) $row->getAttributes()['token_hash']);
        // A draft takes no number and does not move the counter.
        $this->assertSame(1, (int) $this->conference->fresh()->submissions_next_number);
    }

    public function test_a_members_draft_gets_user_id_and_the_accounts_contact_and_ignores_posted_ones(): void
    {
        Mail::fake();
        $member = User::factory()->create(['first_name' => 'Mina', 'last_name' => 'Invented', 'email' => 'Mina@Example.Test']);

        $this->send(['sub_title' => 'A member draft', 'sub_name' => 'Someone Else', 'sub_email' => 'victim@example.test'], 'draft', $member)->assertOk()->assertSee('mina@example.test');

        $row = Submission::sole();
        $this->assertSame($member->id, $row->user_id);
        $this->assertSame('mina@example.test', $row->email);
        $this->assertSame('Mina Invented', $row->author_name);
        Mail::assertSent(SubmissionDraftSaved::class, fn (SubmissionDraftSaved $mail) => $mail->hasTo('mina@example.test') && ! $mail->hasTo('victim@example.test'));

        // A signed-in account without the member role is a guest.
        $user = User::factory()->create(['email' => 'nomember@example.test']);
        $user->roles()->delete();
        $this->send(['sub_email' => 'typed@example.test'], 'draft', $user)->assertOk();
        $this->assertNull(Submission::where('email', 'typed@example.test')->sole()->user_id);
    }

    public function test_the_saved_card_shows_time_address_and_deadline_in_the_conference_zone(): void
    {
        Mail::fake();

        $page = $this->send(['sub_email' => 'card@example.test'], 'draft')->assertOk()
            ->assertSee('Your draft is saved')
            ->assertSee('Saved at 07:00 (Raleigh time). We sent a link to', false)->assertSee('card@example.test')
            ->assertSee('You can close this page. The link brings you back to your draft until the deadline on Tuesday 9 March 2027, 23:59 (Raleigh time).');
        $this->assertSame('no-store, private', $page->headers->get('Cache-Control'));
        $html = $page->getContent();
        // The only address of a submission in the page is the fixed one of "Send me my link again" (R5-06), in the aside.
        $this->assertStringNotContainsString('/submissions/', str_replace('/submissions/link', '', $html));
        $this->assertSame(1, substr_count($html, '<form'));
        $this->assertStringContainsString('action="'.route('submissions.link.send').'"', $html);
        $this->assertStringNotContainsString('Reference number', $html);
    }

    public function test_the_draft_mail_goes_at_once_not_queued_with_a_link_whose_hash_is_stored(): void
    {
        Mail::fake();
        config(['app.url' => 'https://configured.example.test']);
        $this->withServerVariables(['HTTP_HOST' => 'localhost']);

        $this->send(['sub_email' => 'Link@Example.Test'], 'draft')->assertOk();

        [$mail] = $this->sent();
        $this->assertTrue($mail->hasTo('link@example.test'));
        $this->assertMatchesRegularExpression('#^https://configured\.example\.test/submissions/[A-Za-z0-9]{48}$#', $mail->link);
        $this->assertSame(hash('sha256', substr($mail->link, -48)), Submission::sole()->getAttributes()['token_hash']);
        $this->assertNotInstanceOf(ShouldQueue::class, $mail);
        Mail::assertNotQueued(SubmissionDraftSaved::class);
        $this->assertSame(0, DB::table('jobs')->count());
        $mail->assertHasSubject('EXNEXT: your draft is saved');
        $mail->assertSeeInHtml($mail->link);
        $mail->assertSeeInText($mail->link);
    }

    public function test_the_draft_mail_and_subject_hold_no_typed_text(): void
    {
        Mail::fake();
        $typed = ['sub_title' => 'Zebra Pasta Title', 'sub_name' => 'Ximena Quillfeather', 'sub_affiliation' => 'Quokka University (example)', 'sub_coauthors' => 'Narwhal Coauthor, Wombat Institute (example)',
            'sub_s0' => 'Platypus words', 'sub_s1' => 'Axolotl words', 'sub_s2' => 'Capybara words', 'sub_s3' => 'Lemur words', 'sub_s4' => 'Okapi words', 'sub_s5' => 'Tapir words',
            'sub_references' => 'Pangolin references', 'sub_keywords' => 'ocelot, mongoose, tarsier', 'sub_strand' => 'Technology', 'sub_format' => 'poster'];

        $this->send($typed + ['sub_email' => 'ximena@example.test'], 'draft')->assertOk();

        [$mail] = $this->sent();
        foreach ([...array_diff_key($typed, ['sub_format' => 1]), 'Ximena', 'Poster', 'ximena@example.test'] as $value) {
            $mail->assertDontSeeInHtml($value);
            $mail->assertDontSeeInText($value);
            $this->assertStringNotContainsString($value, (string) $mail->envelope()->subject);
        }
        foreach (['Hello,', 'A draft abstract for EXNEXT was saved with this e-mail address.', 'Open your draft to continue',
            'The link brings you back to your draft until the deadline on Tuesday 9 March 2027, 23:59 (Raleigh time). Drafts that were not submitted are deleted 30 days after the deadline.',
            'Anyone with this link can change your draft. Do not forward it.', 'If you did not save a draft, ignore this e-mail or write to '.config('ern.conference_email').' and we delete it.', 'Esports Research Network'] as $text) {
            $mail->assertSeeInHtml($text);
            $mail->assertSeeInText($text);
        }
    }

    public function test_a_draft_mail_failure_logs_id_kind_and_class_only(): void
    {
        Log::spy();
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('The server refused ximena@example.test'));

        $this->send(['sub_email' => 'ximena@example.test'], 'draft')->assertOk()->assertSee('Your draft is saved');

        $row = Submission::sole();
        Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) use ($row) {
            $this->assertSame('A draft link could not be sent.', $message);
            $this->assertSame(['submission' => $row->id, 'kind' => 'draft', 'error' => \RuntimeException::class], $context);
            $this->assertStringNotContainsString('@', $message.json_encode($context));
            $this->assertStringNotContainsString('submissions/', $message.json_encode($context, JSON_UNESCAPED_SLASHES));

            return true;
        });
    }

    public function test_a_robot_draft_stores_and_sends_nothing_and_answers_the_same(): void
    {
        Mail::fake();

        $real = $this->send(['sub_email' => 'real@example.test'], 'draft', ip: '203.0.113.5')->assertOk();
        $robot = $this->send(['sub_email' => 'robot@example.test', 'website' => 'x'], 'draft', ip: '203.0.113.6')->assertOk();

        $this->assertSame(1, Submission::count());
        Mail::assertSentCount(1);
        $this->assertStringContainsString('Saved at 07:00 (Raleigh time)', $robot->getContent());
        $this->assertStringContainsString('robot@example.test', $robot->getContent());
        $this->assertSame(substr_count($real->getContent(), 'Your draft is saved'), substr_count($robot->getContent(), 'Your draft is saved'));
        // The robot used a personal limit, and no site cap.
        $this->assertSame(1, RateLimiter::attempts(LimitKey::for('submission-mail', 'robot@example.test')));
        $this->assertSame(1, RateLimiter::attempts('submission-draft-site'));
    }

    public function test_drafts_and_submits_share_the_network_and_address_limits(): void
    {
        Mail::fake();

        // The network: 10 an hour, drafts and submits together.
        for ($i = 0; $i < 6; $i++) {
            $this->send(['sub_email' => 'net'.$i.'@example.test'], 'draft', ip: '203.0.113.250')->assertOk();
        }
        for ($i = 0; $i < 4; $i++) {
            $this->send($this->valid(), 'submit', ip: '203.0.113.250')->assertOk();
        }
        $this->send(['sub_email' => 'net-more@example.test', 'sub_title' => 'Kept text'], 'draft', ip: '203.0.113.250')->assertStatus(429)
            ->assertSee('You have sent several abstracts already. Please try again tomorrow, or write to '.config('ern.conference_email').'.')->assertSee('Kept text')->assertSee('Save as a draft');
        $this->assertSame(10, Submission::count());

        // The address: 5 a day, drafts and submits together.
        for ($i = 0; $i < 3; $i++) {
            $this->send(['sub_email' => 'same@example.test'], 'draft')->assertOk();
        }
        for ($i = 0; $i < 2; $i++) {
            $this->send($this->valid(['sub_email' => 'same@example.test']), 'submit')->assertOk();
        }
        $this->send(['sub_email' => 'same@example.test'], 'draft')->assertStatus(429);

    }

    public function test_drafts_count_against_the_member_limit(): void
    {
        Mail::fake();
        $member = User::factory()->create(['email' => 'mina@example.test']);
        for ($i = 0; $i < SubmissionLimits::PER_MEMBER_PER_DAY; $i++) {
            $this->send(['sub_title' => 'Draft '.$i], 'draft', $member)->assertOk();
        }
        $this->send(['sub_title' => 'One more'], 'draft', $member)->assertStatus(429);
        $this->assertSame(SubmissionLimits::PER_MEMBER_PER_DAY, Submission::count());
    }

    public function test_drafts_have_their_own_site_cap_and_a_robot_does_not_count(): void
    {
        Mail::fake();
        $this->send(['sub_email' => 'one@example.test'], 'draft')->assertOk();
        $this->assertSame(1, RateLimiter::attempts('submission-draft-site'));
        $this->assertSame(0, RateLimiter::attempts('submission-site'));
        for ($i = 0; $i < SubmissionLimits::DRAFTS_PER_SITE_PER_DAY; $i++) {
            RateLimiter::hit('submission-draft-site', 86400);
        }
        $this->send(['sub_email' => 'late@example.test', 'sub_title' => 'Refused'], 'draft')->assertStatus(429)
            ->assertSee('We received many abstracts today. Please try again tomorrow.')->assertSee('Refused');
        $this->send(['sub_email' => 'robot2@example.test', 'website' => 'x'], 'draft')->assertOk()->assertSee('Your draft is saved');
        $this->assertSame(0, Submission::where('email', 'late@example.test')->count());

        // Full drafts never close "Submit now" (R1-72).
        $this->assertFalse(SubmissionLimits::siteReached(null));
        // A signed-in member is not stopped by what strangers did.
        $this->assertFalse(SubmissionLimits::draftsReached(User::factory()->create()));
    }

    public function test_typing_mistakes_use_no_limit(): void
    {
        Mail::fake();

        for ($i = 0; $i < 12; $i++) {
            $this->send(['sub_email' => 'bad'], 'draft', ip: '203.0.113.60')->assertStatus(422);
        }
        $this->send(['sub_email' => 'ok@example.test'], 'draft', ip: '203.0.113.60')->assertOk();
    }

    public function test_a_draft_one_second_before_the_deadline_is_saved_and_at_the_deadline_nothing(): void
    {
        Mail::fake();

        $this->travelTo('2027-03-10 04:58:59');
        $this->send(['sub_email' => 'in@example.test'], 'draft')->assertOk()->assertSee('Your draft is saved')->assertSee('Saved at 23:58 (Raleigh time)');
        $this->assertSame(1, Submission::count());

        $this->travelTo('2027-03-10 04:59:00');
        $this->send($this->valid(['sub_title' => 'Late invented title']), 'draft')->assertOk()
            ->assertSee('The deadline has passed.')->assertSee('Late invented title')->assertDontSee('Your draft is saved');
        $this->assertSame(1, Submission::count());
        Mail::assertSentCount(1);
    }

    public function test_a_419_on_a_draft_post_shows_the_text_again(): void
    {
        $this->app->instance('env', 'staging');

        $page = $this->withSession(['_token' => 'token'])->post('/conferences/exnext/submit', ['do' => 'draft', '_token' => 'old', 'sub_title' => 'My long draft title', 'sub_s0' => 'My long text'])
            ->assertStatus(419)->assertSee('The page was open for a long time. Your text is still here: please send it again.')
            ->assertSee('My long draft title')->assertSee('My long text')->assertSee('Save as a draft');
        $this->assertSame(0, Submission::count());
    }

    public function test_the_token_is_not_in_the_saved_page_the_session_a_log_or_another_table(): void
    {
        config(['session.driver' => 'database']);
        Mail::fake();
        $lines = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$lines) {
            $lines[] = $event->message.json_encode($event->context);
        });

        $page = $this->send($this->valid(['sub_title' => 'A marker title zq9']), 'draft')->assertOk();

        $token = substr($this->sent()[0]->link, -48);
        $this->assertStringNotContainsString($token, $page->getContent());
        $this->assertStringNotContainsString($token, json_encode(session()->all()));
        $this->assertGreaterThan(0, DB::table('sessions')->count(), 'No session row was written, so this check could not fail.');
        foreach (DB::table('sessions')->get() as $row) {
            $text = json_encode($row).base64_decode((string) $row->payload);
            $this->assertStringNotContainsString($token, $text);
            $this->assertStringNotContainsString('zq9', $text);
        }
        $this->assertStringNotContainsString('zq9', json_encode(session()->all()));
        $this->assertStringNotContainsString($token, implode("\n", $lines));
        foreach (Schema::getTableListing() as $table) {
            if ($table !== 'submissions') {
                $this->assertStringNotContainsString($token, (string) json_encode(DB::table($table)->get()), $table);
            }
        }
    }

    public function test_a_draft_post_without_csrf_is_refused(): void
    {
        $this->app->instance('env', 'staging');

        $this->withSession(['_token' => 'token'])->post('/conferences/exnext/submit', ['do' => 'draft', 'sub_email' => 'csrf@example.test'])->assertStatus(419);
        $this->assertSame(0, Submission::count());
        Mail::fake();
        $this->withSession(['_token' => 'token'])->post('/conferences/exnext/submit', ['do' => 'draft', '_token' => 'token', 'sub_email' => 'csrf@example.test'])->assertOk()->assertSee('Your draft is saved');
        $this->assertSame(1, Submission::count());
    }

    public function test_a_second_draft_of_the_same_address_makes_a_second_row(): void
    {
        Mail::fake();

        $this->send(['sub_email' => 'twice@example.test', 'sub_title' => 'Same'], 'draft')->assertOk();
        $this->send(['sub_email' => 'twice@example.test', 'sub_title' => 'Same'], 'draft')->assertOk();

        $this->assertSame(2, Submission::count());
        Mail::assertSentCount(2);
    }
}
