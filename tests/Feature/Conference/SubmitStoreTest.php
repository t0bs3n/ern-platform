<?php

namespace Tests\Feature\Conference;

use App\Conference\SubmissionLimits;
use App\Mail\SubmissionReceived;
use App\Models\Conference;
use App\Models\Submission;
use App\Models\User;
use App\Support\LimitKey;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Tests\Support\MakesSubmitForm;
use Tests\TestCase;

/** R5-03: the preview, "Submit now", what is stored, the robot, the duplicate and the limits. Invented data only. */
class SubmitStoreTest extends TestCase
{
    use MakesSubmitForm;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeConference();
        config(['app.url' => 'https://configured.example.test']);
    }

    /** @return list<SubmissionReceived> */
    private function sent(): array
    {
        $list = [];
        Mail::assertSent(SubmissionReceived::class, function (SubmissionReceived $mail) use (&$list) {
            $list[] = $mail;

            return true;
        });

        return $list;
    }

    // Storing and the e-mail

    public function test_a_guest_submission_is_stored_with_the_token_hash_only(): void
    {
        Mail::fake();
        $data = $this->valid(['sub_email' => 'Ada.Beispiel@Example.Test', 'sub_days' => ['2027-11-09', '2027-11-11']]);

        $this->send($data)->assertOk()->assertSee('Thank you, your abstract is submitted')->assertSee($data['sub_title'])
            ->assertSee('Presentation, in person · Players and teams · Reference number EXNEXT-001')
            ->assertSee('We sent a confirmation to', false)->assertSee('ada.beispiel@example.test')
            ->assertSee('It holds the link to your submission page, where you follow the review.');

        $row = Submission::sole();
        $this->assertSame(Submission::SUBMITTED, $row->status);
        $this->assertSame('EXNEXT-001', $row->reference);
        $this->assertSame($this->conference->id, $row->conference_id);
        $this->assertNull($row->user_id);
        $this->assertSame('ada.beispiel@example.test', $row->email);
        $this->assertSame('Ada Beispiel', $row->author_name);
        $this->assertSame('Example University (example)', $row->affiliation);
        $this->assertSame($data['sub_title'], $row->title);
        $this->assertSame('talk', $row->format);
        $this->assertSame('Players and teams', $row->strand);
        $this->assertSame("Bo Beispiel, Other University (example)\nCy Beispiel, Third University (example)", $row->coauthors);
        $this->assertSame(['Introduction', 'Purpose', 'Methods', 'Results', 'Practical Implications', 'Conclusion'], array_column($row->sections, 'heading'));
        $this->assertSame('An invented method.', $row->sectionText('Methods'));
        $this->assertSame('games, teams, invented', $row->keywords);
        $this->assertSame(['2027-11-09', '2027-11-11'], $row->unavailable_days);
        $this->assertTrue($row->registration_promised);
        $this->assertTrue($row->coauthors_agreed);
        $this->assertTrue($row->submitted_at->equalTo(now()));
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', (string) $row->getAttributes()['token_hash']);
    }

    public function test_the_confirmation_goes_to_that_address_with_a_link_of_the_right_form(): void
    {
        Mail::fake();
        $this->withServerVariables(['HTTP_HOST' => 'localhost']);

        $this->send($this->valid(['sub_email' => 'Ada@Example.Test']))->assertOk();

        [$mail] = $this->sent();
        $this->assertTrue($mail->hasTo('ada@example.test'));
        $this->assertMatchesRegularExpression('#^https://configured\.example\.test/submissions/[A-Za-z0-9]{48}$#', $mail->link);
        $this->assertSame(hash('sha256', substr($mail->link, -48)), Submission::sole()->getAttributes()['token_hash']);
        $mail->assertSeeInHtml($mail->link);
        $mail->assertSeeInText($mail->link);
    }

    public function test_the_email_body_holds_no_title_name_or_typed_text(): void
    {
        Mail::fake();
        $typed = ['sub_title' => 'Zebra Pasta Title', 'sub_name' => 'Ximena Quillfeather', 'sub_affiliation' => 'Quokka University (example)', 'sub_coauthors' => 'Narwhal Coauthor, Wombat Institute (example)',
            'sub_s0' => 'Platypus words', 'sub_s1' => 'Axolotl words', 'sub_s2' => 'Capybara words', 'sub_s3' => 'Lemur words', 'sub_s4' => 'Okapi words', 'sub_s5' => 'Tapir words',
            'sub_references' => 'Pangolin references', 'sub_keywords' => 'ocelot, mongoose, tarsier', 'sub_strand' => 'Technology', 'sub_format' => 'poster'];

        $this->send($this->valid($typed + ['sub_email' => 'ximena@example.test']))->assertOk();

        [$mail] = $this->sent();
        foreach ([...array_diff_key($typed, ['sub_format' => 1]), 'Ximena', 'Poster', 'ximena@example.test'] as $value) {
            $mail->assertDontSeeInHtml($value);
            $mail->assertDontSeeInText($value);
        }
        $mail->assertDontSeeInHtml('2027-11-10');
        $mail->assertSeeInHtml('Open my submission page');
        foreach (['Hello,', 'Thank you. An abstract for EXNEXT was submitted with this e-mail address. Its reference number is EXNEXT-001.', 'Open your submission page to follow the review',
            'Anyone with this link can see your submission and, for a draft or a revision, change it. Do not forward it.', 'If you did not submit an abstract, ignore this e-mail or write to '.config('ern.conference_email').' and we delete it.', 'Esports Research Network'] as $text) {
            $mail->assertSeeInHtml($text);
            $mail->assertSeeInText($text);
        }
        $this->assertStringNotContainsString('<', view('mail.submission-received-text', ['conference' => 'EXNEXT', 'reference' => 'EXNEXT-001', 'link' => 'https://x.example.test/y', 'team' => 'a@example.test'])->render());
    }

    public function test_the_email_subject_names_conference_and_reference(): void
    {
        Mail::fake();
        $this->send($this->valid())->assertOk();

        [$mail] = $this->sent();
        $mail->assertHasSubject('EXNEXT: your abstract EXNEXT-001 is submitted');
    }

    public function test_the_email_is_not_queued_and_the_jobs_table_is_empty(): void
    {
        Mail::fake();
        $this->send($this->valid())->assertOk();

        $this->assertNotInstanceOf(ShouldQueue::class, new SubmissionReceived('EXNEXT', 'EXNEXT-001', 'https://x.example.test'));
        Mail::assertSentCount(1);
        Mail::assertNotQueued(SubmissionReceived::class);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_a_mail_failure_logs_id_kind_and_class_only(): void
    {
        Log::spy();
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('The server refused ximena@example.test'));

        $this->send($this->valid(['sub_email' => 'ximena@example.test', 'sub_name' => 'Ximena Quillfeather']))->assertOk()->assertSee('Thank you, your abstract is submitted');

        $row = Submission::sole();
        Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) use ($row) {
            $this->assertSame('A submission confirmation could not be sent.', $message);
            $this->assertSame(['submission' => $row->id, 'kind' => 'received', 'error' => \RuntimeException::class], $context);
            $this->assertStringNotContainsString('@', $message.json_encode($context));
            $this->assertStringNotContainsString('submissions/', $message.json_encode($context, JSON_UNESCAPED_SLASHES));

            return true;
        });
    }

    public function test_the_token_is_not_in_the_page_the_session_or_a_log(): void
    {
        Mail::fake();
        $lines = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$lines) {
            $lines[] = $event->message.json_encode($event->context);
        });

        $page = $this->send($this->valid())->assertOk();

        $token = substr($this->sent()[0]->link, -48);
        $this->assertStringNotContainsString($token, $page->getContent());
        $this->assertStringNotContainsString($token, json_encode(session()->all()));
        $this->assertStringNotContainsString($token, (string) json_encode(DB::table('sessions')->get()));
        $this->assertStringNotContainsString($token, implode("\n", $lines));
        // Only the fixed address of "Send me my link again" (R5-06) is allowed.
        $this->assertStringNotContainsString('/submissions/', str_replace('/submissions/link', '', $page->getContent()));
        foreach (Schema::getTableListing() as $table) {
            if ($table !== 'submissions') {
                $this->assertStringNotContainsString($token, (string) json_encode(DB::table($table)->get()), $table);
            }
        }
    }

    public function test_the_reference_numbers_count_per_conference(): void
    {
        Mail::fake();
        $other = Conference::factory()->upcoming()->create([
            'slug' => 'exother', 'name' => 'EXOTHER', 'submissions_on_platform' => true, 'submission_deadline_at' => '2027-03-10 04:59:00', 'submission_strands' => ['One strand'],
        ]);

        $this->send($this->valid())->assertOk();
        $this->send($this->valid())->assertOk();
        $this->post('/conferences/exother/submit', ['do' => 'submit'] + $this->valid(['sub_strand' => 'One strand', 'sub_days' => []]))->assertOk()->assertSee('Reference number EXOTHER-001');

        $this->assertSame(['EXNEXT-001', 'EXNEXT-002'], Submission::where('conference_id', $this->conference->id)->orderBy('id')->pluck('reference')->all());
        $this->assertSame(['EXOTHER-001'], Submission::where('conference_id', $other->id)->pluck('reference')->all());
    }

    public function test_the_conference_is_locked_before_the_first_insert(): void
    {
        Mail::fake();
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = strtolower($query->sql);
        });

        $this->send($this->valid())->assertOk();

        $insert = collect($queries)->search(fn (string $sql) => str_starts_with($sql, 'insert into "submissions"') || str_starts_with($sql, 'insert into `submissions`'));
        $lock = collect($queries)->search(fn (string $sql) => str_starts_with($sql, 'select') && str_contains($sql, 'conferences') && (str_contains($sql, '"id" = ?') || str_contains($sql, '`id` = ?')));
        $this->assertNotFalse($insert);
        $this->assertNotFalse($lock);
        $this->assertLessThan($insert, $lock);
        // On MySQL and MariaDB the first of these queries is the locking read.
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->assertStringContainsString('for update', $queries[$lock]);
        }
    }

    public function test_two_identical_posts_store_one_row(): void
    {
        Mail::fake();
        $data = $this->valid();

        $this->send($data)->assertOk()->assertSee('Reference number EXNEXT-001');
        $this->send($data)->assertOk()->assertSee('Thank you, your abstract is submitted')->assertSee('Reference number EXNEXT-001');

        $this->assertSame(1, Submission::count());
        Mail::assertSentCount(1);
    }

    // Members

    public function test_a_members_submission_gets_user_id_and_the_account_address(): void
    {
        Mail::fake();
        $member = User::factory()->create(['first_name' => 'Mina', 'last_name' => 'Invented', 'email' => 'Mina@Example.Test']);

        $data = $this->valid();
        unset($data['sub_name'], $data['sub_email']);
        $this->send($data, as: $member)->assertOk()->assertSee('mina@example.test');

        $row = Submission::sole();
        $this->assertSame($member->id, $row->user_id);
        $this->assertSame('mina@example.test', $row->email);
        $this->assertSame('Mina Invented', $row->author_name);
        [$mail] = $this->sent();
        $this->assertTrue($mail->hasTo('mina@example.test'));
    }

    public function test_a_name_and_address_posted_by_a_member_are_ignored(): void
    {
        Mail::fake();
        $member = User::factory()->create(['first_name' => 'Mina', 'last_name' => 'Invented', 'email' => 'mina@example.test']);

        $this->send($this->valid(['sub_name' => 'Someone Else', 'sub_email' => 'victim@example.test']), as: $member)->assertOk();

        $row = Submission::sole();
        $this->assertSame('Mina Invented', $row->author_name);
        $this->assertSame('mina@example.test', $row->email);
        Mail::assertSent(SubmissionReceived::class, fn (SubmissionReceived $mail) => $mail->hasTo('mina@example.test') && ! $mail->hasTo('victim@example.test'));
    }

    public function test_a_member_with_a_very_long_name_is_stored_at_120_characters(): void
    {
        Mail::fake();
        $member = User::factory()->create(['first_name' => str_repeat('F', 70), 'last_name' => str_repeat('L', 70), 'email' => 'long@example.test']);

        $this->send($this->valid(), as: $member)->assertOk();

        $this->assertSame(120, mb_strlen(Submission::sole()->author_name));
    }

    // The preview

    public function test_the_preview_shows_the_abstract_and_hidden_fields(): void
    {
        Mail::fake();
        $data = $this->valid(['sub_title' => 'A <b>bold</b> title', 'sub_s0' => "First paragraph, line one\nline two\n\nSecond paragraph", 'sub_days' => ['2027-11-10', '2027-11-11']]);

        $page = $this->send($data, 'preview')->assertOk()
            ->assertSee('Not submitted yet.')
            ->assertSee('Check your abstract. This is how the reviewers will see it.')
            ->assertSee('Presentation, in person · Players and teams')->assertSee('A &lt;b&gt;bold&lt;/b&gt; title', false)
            ->assertSee('Ada Beispiel, Example University (example); Bo Beispiel, Other University (example); Cy Beispiel, Third University (example)')
            ->assertSee('Practical Implications')->assertSee('References')->assertSee('Keywords:', false)->assertSee('games, teams, invented')
            ->assertSee('of 500 words')->assertSee('Submit now')->assertSee('Back to edit')
            ->assertSee('<p>First paragraph, line one<br>line two</p>', false)->assertSee('<p>Second paragraph</p>', false)
            ->assertSee('name="do" value="submit"', false)->assertSee('name="do" value="edit"', false)
            ->assertDontSee('Preview and submit');
        foreach (['sub_title', 'sub_format', 'sub_strand', 'sub_name', 'sub_email', 'sub_affiliation', 'sub_coauthors', 'sub_s0', 'sub_s5', 'sub_references', 'sub_keywords', 'sub_registration', 'sub_agreed'] as $name) {
            $this->assertMatchesRegularExpression('#<input type="hidden" name="'.$name.'" value="#', $page->getContent(), $name);
        }
        $page->assertSee('<input type="hidden" name="sub_days[]" value="2027-11-10">', false)->assertSee('<input type="hidden" name="sub_days[]" value="2027-11-11">', false)
            ->assertSee('value="A &lt;b&gt;bold&lt;/b&gt; title"', false)->assertDontSee('<b>bold</b>', false);
    }

    public function test_a_members_preview_uses_the_account_name(): void
    {
        $member = User::factory()->create(['first_name' => 'Mina', 'last_name' => 'Invented', 'email' => 'mina@example.test']);

        $page = $this->send($this->valid(['sub_name' => 'Someone Else']), 'preview', $member)->assertOk()->assertSee('Mina Invented, Example University (example)')->assertDontSee('Someone Else');
        $this->assertStringNotContainsString('name="sub_name"', $page->getContent());
        $this->assertStringNotContainsString('name="sub_email"', $page->getContent());
    }

    public function test_the_preview_stores_nothing_sends_nothing_and_leaves_no_marker(): void
    {
        Mail::fake();
        $lines = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$lines) {
            $lines[] = $event->message.json_encode($event->context);
        });
        $marker = 'zq7marker';
        $before = [];
        foreach (Schema::getTableListing() as $table) {
            $before[$table] = DB::table($table)->count();
        }

        $this->send($this->valid(['sub_title' => $marker.' title', 'sub_email' => $marker.'@example.test']), 'preview', ip: '203.0.113.9')->assertOk()->assertSee($marker.' title');

        $this->assertSame(0, Submission::count());
        Mail::assertNothingSent();
        $this->assertStringNotContainsString($marker, implode("\n", $lines));
        $this->assertStringNotContainsString($marker, json_encode(session()->all()));
        foreach (Schema::getTableListing() as $table) {
            if ($table === 'sessions') {
                continue;
            }
            $this->assertSame($before[$table], DB::table($table)->count(), $table);
            $this->assertStringNotContainsString($marker, (string) json_encode(DB::table($table)->get()), $table);
        }
        // The real limits count only a real "Submit now"; the preview leaves no counter of them.
        $this->assertSame(0, RateLimiter::attempts(LimitKey::for('submission-net', '203.0.113.9')));
        $this->assertSame(0, RateLimiter::attempts(LimitKey::for('submission-mail', $marker.'@example.test')));
    }

    public function test_back_to_edit_fills_the_form(): void
    {
        Mail::fake();
        $data = $this->valid(['sub_title' => 'My edited invented title', 'sub_days' => ['2027-11-10']]);

        $page = $this->send($data, 'edit')->assertOk()->assertSee('Preview and submit')->assertSee('value="My edited invented title"', false)
            ->assertSee('An invented introduction.')->assertSee('value="'.$data['sub_email'].'"', false)->assertSee('value="talk" selected', false)
            ->assertDontSee('Check your abstract.')->assertDontSee('Not sent.');
        $this->assertMatchesRegularExpression('#value="2027-11-10"\s+checked#', $page->getContent());
        $this->assertMatchesRegularExpression('#name="sub_registration" value="1" checked#', $page->getContent());
        $this->assertSame(0, Submission::count());
        Mail::assertNothingSent();

        // Any other word does the same, and stores nothing.
        $this->send($data, 'something')->assertOk()->assertSee('Preview and submit');
        $this->send($data, '')->assertOk()->assertSee('Preview and submit');
        $this->assertSame(0, Submission::count());
    }

    public function test_script_in_title_and_text_shows_as_text(): void
    {
        Mail::fake();
        $evil = '<script>alert(1)</script>';
        $data = $this->valid(['sub_title' => $evil.'T', 'sub_name' => $evil.'N', 'sub_affiliation' => $evil.'A', 'sub_coauthors' => $evil.'C, U', 'sub_s0' => $evil.'S', 'sub_references' => $evil.'R', 'sub_keywords' => $evil.'K, b, c', 'sub_strand' => 'Technology']);

        foreach (['edit', 'preview', 'submit'] as $do) {
            $this->assertStringNotContainsString('<script>alert(1)', $this->send($data, $do)->getContent(), $do);
        }
        // Refused: the form shows the text again, escaped.
        $this->assertStringNotContainsString('<script>alert(1)', $this->send(['sub_registration' => ''] + $data, 'submit')->assertStatus(422)->getContent());
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;T', $this->send($data, 'preview')->getContent());
        // After the deadline.
        $this->travelTo('2027-03-11 12:00:00');
        $this->assertStringNotContainsString('<script>alert(1)', $this->send($data, 'submit')->getContent());
    }

    // Robots, duplicates and limits

    public function test_the_honeypot_stores_nothing_and_answers_the_same(): void
    {
        Mail::fake();
        foreach (['x', '0', 'http://spam.example.test', ['a', 'b'], str_repeat('z', 5000)] as $value) {
            $page = $this->send($this->valid(['website' => $value]))->assertOk()->assertSee('Thank you, your abstract is submitted')->assertDontSee('Reference number');
            $this->assertStringContainsString('We sent a confirmation to', $page->getContent());
        }

        $this->assertSame(0, Submission::count());
        Mail::assertNothingSent();
        $this->assertSame(0, RateLimiter::attempts('submission-site'));
    }

    public function test_the_same_address_and_title_within_24_hours_stores_nothing_and_answers_the_same(): void
    {
        Mail::fake();
        $first = $this->valid(['sub_email' => 'same@example.test', 'sub_title' => 'The Same Invented Title']);

        $this->send($first)->assertOk()->assertSee('Reference number EXNEXT-001');
        $this->travelTo('2027-03-02 11:59:00');
        $this->send($first + [], 'submit')->assertOk()->assertSee('Reference number EXNEXT-001');
        $this->send(['sub_email' => 'SAME@example.test', 'sub_title' => '  the   same INVENTED title '] + $first)->assertOk()->assertSee('Reference number EXNEXT-001');

        $this->assertSame(1, Submission::count());
        Mail::assertSentCount(1);
        $this->assertSame(1, RateLimiter::attempts('submission-site'));
        // Another title, or another address, is another abstract.
        $this->send(['sub_title' => 'A different invented title'] + $first)->assertOk()->assertSee('Reference number EXNEXT-002');
        $this->send(['sub_email' => 'other@example.test'] + $first)->assertOk()->assertSee('Reference number EXNEXT-003');
        $this->assertSame(3, Submission::count());
    }

    public function test_after_24_hours_the_same_title_is_stored(): void
    {
        Mail::fake();
        $first = $this->valid(['sub_email' => 'same@example.test', 'sub_title' => 'The Same Invented Title']);

        $this->send($first)->assertOk();
        $this->travelTo('2027-03-02 12:00:01');
        $this->send($first)->assertOk()->assertSee('Reference number EXNEXT-002');

        $this->assertSame(2, Submission::count());
        Mail::assertSentCount(2);
    }

    public function test_a_draft_does_not_count_as_a_duplicate(): void
    {
        Mail::fake();
        Submission::factory()->draft()->create(['conference_id' => $this->conference->id, 'email' => 'same@example.test', 'title' => 'The Same Invented Title']);

        $this->send($this->valid(['sub_email' => 'same@example.test', 'sub_title' => 'The Same Invented Title']))->assertOk()->assertSee('Reference number');

        $this->assertSame(2, Submission::count());
    }

    public function test_the_network_limit_of_10_an_hour(): void
    {
        Mail::fake();
        for ($i = 0; $i < 10; $i++) {
            $this->send($this->valid(), ip: '203.0.113.7')->assertOk()->assertSee('Thank you, your abstract is submitted');
        }

        $eleventh = $this->valid(['sub_title' => 'The eleventh invented title']);
        $this->send($eleventh, ip: '203.0.113.7')->assertStatus(429)
            ->assertSee('You have sent several abstracts already. Please try again tomorrow, or write to '.config('ern.conference_email').'.')
            ->assertSee('The eleventh invented title')->assertSee('An invented introduction.')->assertSee('Preview and submit');
        $this->assertSame(10, Submission::count());

        // Another network is fine, and so is the same network an hour later.
        $this->send($this->valid(), ip: '203.0.113.8')->assertOk();
        $this->travelTo('2027-03-01 13:01:00');
        $this->send($this->valid(), ip: '203.0.113.7')->assertOk();
        $this->assertSame(12, Submission::count());
    }

    public function test_an_ipv6_network_counts_as_one(): void
    {
        Mail::fake();
        for ($i = 0; $i < 10; $i++) {
            $this->send($this->valid(), ip: '2001:db8:1:2:'.($i + 1).'::1')->assertOk();
        }

        $this->send($this->valid(), ip: '2001:db8:1:2:ffff::9')->assertStatus(429);
        $this->send($this->valid(), ip: '2001:db8:1:300::1')->assertOk();
    }

    public function test_the_address_and_member_limits_of_5_a_day(): void
    {
        Mail::fake();
        for ($i = 0; $i < 5; $i++) {
            $this->send($this->valid(['sub_email' => 'same@example.test']))->assertOk()->assertSee('Thank you, your abstract is submitted');
        }
        $this->send($this->valid(['sub_email' => 'SAME@example.test']))->assertStatus(429)->assertSee('You have sent several abstracts already.');
        $this->assertSame(5, Submission::count());
        $this->travelTo('2027-03-02 12:01:00');
        $this->send($this->valid(['sub_email' => 'same@example.test']))->assertOk();

        $member = User::factory()->create(['email' => 'noor@example.test']);
        for ($i = 0; $i < 5; $i++) {
            $this->send($this->valid(), as: $member)->assertOk();
        }
        $this->send($this->valid(), as: $member)->assertStatus(429)->assertSee('You have sent several abstracts already.');
        $this->assertSame(5, Submission::where('user_id', $member->id)->count());
        // Another member is fine.
        $this->send($this->valid(), as: User::factory()->create())->assertOk();
    }

    public function test_typing_mistakes_and_the_preview_use_no_limit(): void
    {
        Mail::fake();
        for ($i = 0; $i < 12; $i++) {
            $this->send($this->valid(['sub_title' => '']), ip: '203.0.113.7')->assertStatus(422);
            $this->send($this->valid(), 'preview', ip: '203.0.113.7')->assertOk();
        }
        $this->send($this->valid(), ip: '203.0.113.7')->assertOk();
    }

    public function test_the_site_cap_of_150_counts_stored_rows_only(): void
    {
        Mail::fake();
        // A robot and a duplicate do not use the cap.
        $this->send($this->valid(['website' => 'x']))->assertOk();
        $this->assertSame(0, RateLimiter::attempts('submission-site'));

        for ($i = 0; $i < SubmissionLimits::PER_SITE_PER_DAY; $i++) {
            RateLimiter::hit('submission-site', 86400);
        }
        $page = $this->send($this->valid(['sub_title' => 'The refused invented title']))->assertStatus(429)
            ->assertSee('We received many abstracts today. Please try again tomorrow.')->assertSee('The refused invented title')->assertSee('Preview and submit');
        $this->assertSame(0, Submission::count());
        Mail::assertNothingSent();
        $this->assertStringNotContainsString('Thank you, your abstract is submitted', $page->getContent());

        // A robot still gets its card, and a preview still works.
        $this->send($this->valid(['website' => 'x']))->assertOk()->assertSee('Thank you, your abstract is submitted');
        $this->send($this->valid(), 'preview')->assertOk();
        $this->travelTo('2027-03-02 12:01:00');
        $this->send($this->valid())->assertOk();
        $this->assertSame(1, Submission::count());
    }

    public function test_the_flood_guard_answers_429_and_keeps_the_text(): void
    {
        Mail::fake();
        for ($i = 0; $i < 60; $i++) {
            $this->send($this->valid(), 'edit', ip: '203.0.113.7')->assertOk();
        }

        $page = $this->send($this->valid(['sub_title' => 'My text after the flood']), 'preview', ip: '203.0.113.7')->assertStatus(429)
            ->assertSee('Too many tries. Please try again in', false)->assertSee('Your text is still here.')->assertSee('My text after the flood')->assertSee('Preview and submit');
        $this->assertSame('no-store, private', $page->headers->get('Cache-Control'));
        $this->assertSame(0, Submission::count());
        $this->send($this->valid(), 'edit', ip: '203.0.113.8')->assertOk();
    }

    public function test_the_flood_guard_does_not_show_text_from_another_site(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->send($this->valid(), 'edit', ip: '203.0.113.7')->assertOk();
        }

        $page = $this->withHeaders(['Sec-Fetch-Site' => 'cross-site'])->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->post('/conferences/exnext/submit', ['do' => 'edit'] + $this->valid(['sub_title' => 'Words from elsewhere']))->assertStatus(429);
        $this->assertStringNotContainsString('Words from elsewhere', $page->getContent());
    }

    public function test_limit_keys_hold_no_address(): void
    {
        Mail::fake();
        $this->send($this->valid(['sub_email' => 'Findable.Person@Example.Test']), ip: '203.0.113.77')->assertOk();

        $keys = [LimitKey::for('submission-net', '203.0.113.77'), LimitKey::for('submission-mail', 'findable.person@example.test'), 'submission-site'];
        foreach ($keys as $key) {
            $this->assertGreaterThan(0, RateLimiter::attempts($key), $key);
        }
        $this->assertStringNotContainsString('203.0.113.77', implode("\n", $keys));
        $this->assertStringNotContainsString('findable', strtolower(implode("\n", $keys)));
        // Nothing else the cache holds names the address or the network.
        $stored = Cache::getStore() instanceof DatabaseStore ? (string) json_encode(DB::table('cache')->get()) : '';
        $this->assertStringNotContainsString('203.0.113.77', $stored);
        $this->assertStringNotContainsString('findable', strtolower($stored));
    }

    public function test_no_internet_address_or_browser_detail_is_stored(): void
    {
        Mail::fake();
        $this->withHeaders(['User-Agent' => 'InventedBrowser/9.9 zq7agent'])->send($this->valid(), ip: '203.0.113.77')->assertOk();

        $row = (string) json_encode(DB::table('submissions')->get());
        $this->assertStringNotContainsString('203.0.113.77', $row);
        $this->assertStringNotContainsString('zq7agent', $row);
        $this->assertStringNotContainsString('InventedBrowser', $row);
        $columns = Schema::getColumnListing('submissions');
        foreach ($columns as $column) {
            $this->assertDoesNotMatchRegularExpression('/ip|agent|browser|network/i', $column, $column);
        }
        foreach (DB::table('sessions')->get() as $session) {
            $this->assertStringNotContainsString('203.0.113.77', (string) json_encode($session));
            $this->assertStringNotContainsString('zq7agent', (string) json_encode($session));
        }
    }

    public function test_the_site_cap_does_not_stop_a_signed_in_member(): void
    {
        Mail::fake();
        for ($i = 0; $i < SubmissionLimits::PER_SITE_PER_DAY; $i++) {
            RateLimiter::hit('submission-site', 86400);
        }
        $this->send($this->valid())->assertStatus(429);

        $this->actingAs(User::factory()->create());
        $this->send($this->valid())->assertOk();
        $this->assertSame(1, Submission::count());
    }
}
