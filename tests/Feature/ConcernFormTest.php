<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\ConcernReport;
use App\Models\User;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * R1-17: the concern form. One e-mail to the configured address and nothing stored anywhere.
 * All addresses and people here are invented.
 */
class ConcernFormTest extends TestCase
{
    use RefreshDatabase;

    private const ADDRESS = 'ombudsperson@example.test';

    /** A word that must not be found anywhere after a report. */
    private const MARKER = 'zq7marker';

    protected function setUp(): void
    {
        parent::setUp();
        config(['ern.concern.address' => self::ADDRESS]);
    }

    /** @param array<string, mixed> $over */
    private function report(array $over = []): array
    {
        return array_merge([
            'concern_events' => ['ERN Discord'],
            'concern_type' => 'Safety and security',
            'concern_description' => 'Something happened in a voice channel.',
        ], $over);
    }

    /** @param array<string, mixed> $over */
    private function everything(array $over = []): array
    {
        return array_merge([
            'concern_events' => ['ERN Discord', 'Other'],
            'concern_event_other' => self::MARKER.' event',
            'concern_type' => 'Other',
            'concern_type_other' => self::MARKER.' type',
            'concern_description' => self::MARKER.' description',
            'concern_more' => self::MARKER.' more',
            'concern_first' => self::MARKER.'first',
            'concern_last' => self::MARKER.'last',
            'concern_email' => self::MARKER.'@example.test',
        ], $over);
    }

    private function send(array $data): TestResponse
    {
        return $this->post('/report-a-concern', $data);
    }

    /** As on a server: the token is checked. The session holds a token, the form sends it back (or an old one). */
    private function sendChecked(array $data, string $sent = 'token'): TestResponse
    {
        $this->app->instance('env', 'staging');
        config(['mail.default' => 'smtp']);

        return $this->withSession(['_token' => 'token'])->post('/report-a-concern', $data + ['_token' => $sent]);
    }

    /** @return list<MessageLogged> */
    private function listenToLog(): array
    {
        $log = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$log) {
            $log[] = $event;
        });

        return $log;
    }

    // The page

    public function test_guest_sees_the_form(): void
    {
        $page = $this->get('/report-a-concern');

        $page->assertOk()->assertSee('ERN Concern Submission Form')->assertSee('Anonymous, and read by the ERN Ombudsperson.')
            ->assertSee('This anonymous form is monitored by the ERN Ombudsperson.')->assertSee('Fields marked with')
            ->assertSee('Please select which ERN event or platform your concern relates to')
            ->assertSee('Name (not required)')->assertSee('Email (not required)')->assertSee('Submit')->assertSee('Good to know')
            ->assertSee('name="concern_events[]"', false)->assertSee('type="radio"', false)->assertSee('name="concern_trap_hp"', false)->assertDontSee('name="website"', false);
        foreach (config('ern.concern.events') as $label) {
            $page->assertSee($label);
        }
        $this->assertSame('no-store, private', $page->headers->get('Cache-Control'));
    }

    public function test_member_sees_the_form(): void
    {
        $this->actingAs(User::factory()->create())->get('/report-a-concern')->assertOk()->assertSee('ERN Concern Submission Form');
    }

    public function test_admin_without_two_factor_reaches_the_form(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->withoutTwoFactor()->create();
        Mail::fake();

        $this->actingAs($admin)->get('/report-a-concern')->assertOk();
        $this->actingAs($admin)->send($this->report())->assertRedirect('/report-a-concern');
        Mail::assertSentCount(1);
    }

    public function test_missing_or_invalid_address_refuses_and_sends_nothing(): void
    {
        Mail::fake();
        foreach (['', 'not an address', null] as $address) {
            config(['ern.concern.address' => $address]);

            $this->get('/report-a-concern')->assertStatus(503)->assertSee('The form cannot send reports at the moment')
                ->assertSee('ernc@esportsresearch.net')->assertDontSee('name="concern_description"', false);

            $this->send($this->report(['concern_description' => self::MARKER.' kept']))->assertStatus(503)
                ->assertSee('Your report could not be sent. Your text is still here. Please try again later, or write to ernc@esportsresearch.net.')
                ->assertSee(self::MARKER.' kept');
        }
        Mail::assertNothingSent();
    }

    public function test_log_mailer_on_production_refuses(): void
    {
        Mail::fake();
        $this->app->instance('env', 'production');
        config(['mail.default' => 'log']);

        $this->withSession(['_token' => 'token'])->post('/report-a-concern', $this->report() + ['_token' => 'token'])->assertStatus(503);
        $this->get('/report-a-concern')->assertStatus(503);
        Mail::assertNothingSent();

        config(['mail.default' => 'smtp']);
        $this->withSession(['_token' => 'token'])->post('/report-a-concern', $this->report() + ['_token' => 'token'])->assertRedirect('/report-a-concern');
        Mail::assertSentCount(1);
    }

    // The e-mail

    public function test_report_goes_to_the_configured_address_only(): void
    {
        Mail::fake();

        $this->send($this->everything())->assertRedirect('/report-a-concern');

        Mail::assertSentCount(1);
        Mail::assertNothingQueued();
        Mail::assertSent(ConcernReport::class, function (ConcernReport $mail) {
            $this->assertCount(1, $mail->to);
            $this->assertSame(self::ADDRESS, $mail->to[0]['address']);
            $this->assertSame([], $mail->cc);
            $this->assertSame([], $mail->bcc);

            return true;
        });
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertNotInstanceOf(ShouldQueue::class, new ConcernReport([]));
    }

    public function test_recipient_cannot_be_changed_by_the_request(): void
    {
        Mail::fake();

        $this->send($this->report(['to' => 'other@example.test', 'cc' => 'x@example.test', 'concern_address' => 'y@example.test']));

        Mail::assertSent(ConcernReport::class, fn (ConcernReport $m) => $m->hasTo(self::ADDRESS) && ! $m->hasTo('other@example.test') && ! $m->hasCc('x@example.test'));
    }

    public function test_subject_holds_no_content(): void
    {
        Mail::fake();
        $this->send($this->everything());

        Mail::assertSent(ConcernReport::class, function (ConcernReport $mail) {
            $this->assertSame('A concern was reported through the ERN website', $mail->envelope()->subject);
            $this->assertStringNotContainsString(self::MARKER, $mail->envelope()->subject);

            return true;
        });
    }

    public function test_mail_has_plain_text_with_all_fields(): void
    {
        Mail::fake();
        $this->send($this->everything());

        Mail::assertSent(ConcernReport::class, function (ConcernReport $mail) {
            $this->assertSame('mail.concern-report-text', $mail->content()->text);
            $this->assertNull($mail->content()->view);
            $text = $mail->render();
            foreach (['- ERN Discord', '- Other', self::MARKER.' event', 'Type of concern: Other', self::MARKER.' type', 'Description:', self::MARKER.' description',
                'Anything else:', self::MARKER.' more', 'Name: '.self::MARKER.'first '.self::MARKER.'last', 'E-mail: '.self::MARKER.'@example.test',
                'Answer this e-mail to reply.', 'The website kept no copy of this report.'] as $part) {
                $this->assertStringContainsString($part, $text);
            }

            return true;
        });
    }

    public function test_reply_to_only_with_a_valid_address(): void
    {
        Mail::fake();
        $this->send($this->report(['concern_email' => 'reporter@example.test']));

        Mail::assertSent(ConcernReport::class, function (ConcernReport $mail) {
            $this->assertCount(1, $mail->envelope()->replyTo);
            $this->assertSame('reporter@example.test', $mail->envelope()->replyTo[0]->address);
            $this->assertSame([], $mail->envelope()->from === null ? [] : [$mail->envelope()->from]);

            return true;
        });
    }

    public function test_invalid_email_is_refused_and_nothing_sent(): void
    {
        Mail::fake();

        $page = $this->send($this->report(['concern_email' => 'not an address', 'concern_description' => self::MARKER.' kept']));

        $page->assertStatus(422)->assertSee('This does not look like an e-mail address. Correct it or leave the field empty.')->assertSee(self::MARKER.' kept');
        Mail::assertNothingSent();
    }

    public function test_anonymous_report_works(): void
    {
        Mail::fake();

        $this->send($this->report())->assertRedirect('/report-a-concern');

        Mail::assertSent(ConcernReport::class, function (ConcernReport $mail) {
            $this->assertSame([], $mail->envelope()->replyTo);
            $text = $mail->render();
            $this->assertStringContainsString('Name: Not given', $text);
            $this->assertStringContainsString('E-mail: Not given. The person cannot be answered.', $text);
            $this->assertStringContainsString('Anything else:'."\n\n".'Nothing', $text);
            $this->assertStringNotContainsString('Answer this e-mail to reply.', $text);

            return true;
        });
    }

    public function test_signed_in_member_is_not_identified_in_the_mail(): void
    {
        Mail::fake();
        $member = User::factory()->create(['first_name' => 'Zelda', 'last_name' => 'Quillfeather', 'email' => 'zelda.q@example.test']);

        $this->actingAs($member)->withServerVariables(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_USER_AGENT' => 'QuillBrowser/9'])->send($this->report());

        Mail::assertSent(ConcernReport::class, function (ConcernReport $mail) use ($member) {
            $text = $mail->render();
            foreach (['Zelda', 'Quillfeather', 'zelda.q@example.test', '203.0.113.9', 'QuillBrowser', (string) $member->slug, 'http://', 'https://'] as $leak) {
                $this->assertStringNotContainsString($leak, $text);
            }
            $this->assertSame([], $mail->envelope()->replyTo);

            return true;
        });
    }

    public function test_the_message_as_sent_has_one_recipient_and_the_reply_to(): void
    {
        $this->send($this->everything(['concern_email' => 'reporter@example.test']))->assertRedirect('/report-a-concern');

        $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $email = $messages[0]->getOriginalMessage();
        $this->assertSame([self::ADDRESS], array_map(fn ($a) => $a->getAddress(), $email->getTo()));
        $this->assertSame([], $email->getCc());
        $this->assertSame([], $email->getBcc());
        $this->assertSame(['reporter@example.test'], array_map(fn ($a) => $a->getAddress(), $email->getReplyTo()));
        $this->assertNotContains('reporter@example.test', array_map(fn ($a) => $a->getAddress(), $email->getFrom()));
        $this->assertSame('A concern was reported through the ERN website', $email->getSubject());
        $this->assertNull($email->getHtmlBody());
        $this->assertStringContainsString(self::MARKER.' description', (string) $email->getTextBody());
    }

    public function test_return_path_is_the_configured_address(): void
    {
        $this->send($this->everything(['concern_email' => 'reporter@example.test']))->assertRedirect('/report-a-concern');

        $sent = Mail::mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $sent);
        $this->assertSame(self::ADDRESS, $sent[0]->getOriginalMessage()->getReturnPath()->getAddress());
        // The envelope sender, which is what a bounce goes to.
        $this->assertSame(self::ADDRESS, $sent[0]->getEnvelope()->getSender()->getAddress());
    }

    public function test_other_texts_are_sent(): void
    {
        Mail::fake();
        // Filled although "Other" is not ticked: still sent.
        $this->send($this->report(['concern_event_other' => 'A small meetup', 'concern_type_other' => 'Something else entirely']));

        Mail::assertSent(ConcernReport::class, function (ConcernReport $mail) {
            $text = $mail->render();
            $this->assertStringContainsString('A small meetup', $text);
            $this->assertStringContainsString('Something else entirely', $text);

            return true;
        });
    }

    // Nothing is kept

    public function test_nothing_is_stored(): void
    {
        Mail::fake();
        config(['session.driver' => 'database', 'session.encrypt' => false]);

        $tables = Schema::getTableListing(null, false);
        $this->assertContains('sessions', $tables);
        $count = fn () => collect($tables)->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
        $before = $count();

        $this->send($this->everything())->assertRedirect('/report-a-concern');
        // The Thank You page too, and a refused post (the form shown again).
        $this->get('/report-a-concern')->assertOk()->assertSee('Thank You');
        $this->send($this->everything(['concern_description' => '']))->assertStatus(422);

        $after = $count();
        foreach ($tables as $table) {
            if (! in_array($table, ['sessions', 'cache', 'cache_locks'], true)) {
                $this->assertSame($before[$table], $after[$table], "table $table changed");
            }
            foreach (DB::table($table)->get() as $row) {
                $this->assertStringNotContainsStringIgnoringCase(self::MARKER, json_encode($row), "table $table holds the report");
            }
        }
        foreach (DB::table('sessions')->get() as $row) {
            $payload = (string) base64_decode((string) $row->payload);
            $this->assertStringNotContainsStringIgnoringCase(self::MARKER, $payload);
            $this->assertStringNotContainsString('concern_', $payload);
            $this->assertStringNotContainsString('_old_input', $payload);
        }
    }

    public function test_nothing_is_logged_on_success(): void
    {
        Mail::fake();
        $log = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$log) {
            $log[] = $event->message.' '.json_encode($event->context);
        });

        $this->send($this->everything())->assertRedirect('/report-a-concern');
        $this->get('/report-a-concern');
        $this->send($this->everything(['concern_trap_hp' => 'http://spam.example.test']))->assertRedirect('/report-a-concern');

        $this->assertSame([], $log);
    }

    public function test_send_failure_is_shown_and_keeps_text(): void
    {
        config(['session.driver' => 'database', 'session.encrypt' => false]);
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('SMTP refused '.self::MARKER.'@example.test'));
        $log = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$log) {
            $log[] = $event;
        });
        $before = DB::table('users')->count() + DB::table('jobs')->count() + DB::table('failed_jobs')->count();

        $page = $this->send($this->everything());

        $page->assertStatus(503)->assertSee('Not sent.')
            ->assertSee('Your report could not be sent. Your text is still here. Please try again later, or write to ernc@esportsresearch.net.')
            ->assertSee(self::MARKER.' description')->assertSee(self::MARKER.' more')->assertSee(self::MARKER.'first')->assertSee(self::MARKER.'@example.test', false);
        $this->assertSame($before, DB::table('users')->count() + DB::table('jobs')->count() + DB::table('failed_jobs')->count());
        $this->assertCount(1, $log);
        $this->assertSame('warning', $log[0]->level);
        $this->assertSame('A concern report could not be sent.', $log[0]->message);
        $this->assertSame(['error' => \RuntimeException::class], $log[0]->context);
        foreach (DB::table('sessions')->get() as $row) {
            $this->assertStringNotContainsStringIgnoringCase(self::MARKER, (string) base64_decode((string) $row->payload));
        }
    }

    public function test_validation_error_shows_form_again_without_session(): void
    {
        Mail::fake();
        config(['session.driver' => 'database', 'session.encrypt' => false]);

        $page = $this->send($this->everything(['concern_description' => '']));

        $page->assertStatus(422)->assertSee('Please describe what happened.')->assertSee('Not sent.')
            ->assertSee(self::MARKER.' more')->assertSee(self::MARKER.' event')->assertSee(self::MARKER.'first');
        $this->assertCount(1, DB::table('sessions')->get());
        foreach (DB::table('sessions')->get() as $row) {
            $payload = (string) base64_decode((string) $row->payload);
            $this->assertStringNotContainsStringIgnoringCase(self::MARKER, $payload);
            $this->assertStringNotContainsString('concern_', $payload);
            $this->assertStringNotContainsString('_old_input', $payload);
        }
        Mail::assertNothingSent();
    }

    // Checks of the fields

    public function test_events_required(): void
    {
        Mail::fake();

        $this->send($this->report(['concern_events' => [], 'concern_description' => self::MARKER.' kept']))->assertStatus(422)
            ->assertSee('Please choose the event or platform.')->assertSee(self::MARKER.' kept');
        $page = $this->send(array_diff_key($this->report(), ['concern_events' => 1]));
        $page->assertStatus(422)->assertSee('Please choose the event or platform.');
        $this->assertStringContainsString('href="#f-concern_events"', $page->getContent());
        $this->assertStringContainsString('id="f-concern_events-err"', $page->getContent());
        Mail::assertNothingSent();
    }

    public function test_type_required(): void
    {
        Mail::fake();

        $page = $this->send(array_diff_key($this->report(), ['concern_type' => 1]));

        $page->assertStatus(422)->assertSee('Please choose the type of concern.');
        $this->assertStringContainsString('href="#f-concern_type"', $page->getContent());
        Mail::assertNothingSent();
    }

    public function test_description_required(): void
    {
        Mail::fake();

        foreach ([null, '', '   '] as $empty) {
            $this->send($this->report(['concern_description' => $empty]))->assertStatus(422)->assertSee('Please describe what happened.');
        }
        Mail::assertNothingSent();
    }

    public function test_forged_event_or_type_refused(): void
    {
        Mail::fake();

        $this->send($this->report(['concern_events' => ['ERN Conference 1999']]))->assertStatus(422)->assertSee('Please choose the event or platform.');
        $this->send($this->report(['concern_events' => ['ERN Discord', 'ERN Discord']]))->assertStatus(422);
        $this->send($this->report(['concern_events' => 'ERN Discord']))->assertStatus(422);
        $this->send($this->report(['concern_events' => [['ERN Discord']]]))->assertStatus(422);
        $this->send($this->report(['concern_type' => 'Anything']))->assertStatus(422)->assertSee('Please choose the type of concern.');
        $this->send($this->report(['concern_type' => ['Other']]))->assertStatus(422);
        $this->send($this->report(['concern_description' => ['x']]))->assertStatus(422);
        Mail::assertNothingSent();
    }

    public function test_length_limits(): void
    {
        Mail::fake();
        $limits = ['concern_event_other' => 200, 'concern_type_other' => 200, 'concern_description' => 20000, 'concern_more' => 10000,
            'concern_first' => 100, 'concern_last' => 100];

        foreach ($limits as $field => $max) {
            Cache::flush(); // the limit of the form is not what is tested here
            $this->send($this->report([$field => str_repeat('a', $max + 1)]))->assertStatus(422)
                ->assertSee('This is too long. Please keep it under '.$max.' characters.');
            $this->send($this->report([$field => str_repeat('a', $max)]))->assertRedirect('/report-a-concern');
        }
        Mail::assertSentCount(count($limits));
    }

    // Robots, limits, protection

    public function test_honeypot_answers_like_success_and_sends_nothing(): void
    {
        Mail::fake();

        $this->send($this->report(['concern_trap_hp' => 'https://spam.example.test']))->assertRedirect('/report-a-concern');
        $this->followingRedirects()->send($this->report(['concern_trap_hp' => 'x']))->assertSee('Thank You');

        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_success_shows_thank_you_once(): void
    {
        Mail::fake();

        $this->followingRedirects()->send($this->report())->assertSee('Thank You')
            ->assertSee('Your concern has been submitted successfully. The ERN Ombudsperson will review your submission and take appropriate action as needed.');
        $this->get('/report-a-concern')->assertDontSee('Thank You')->assertSee('name="concern_description"', false);
    }

    public function test_rate_limit_answers_429_keeps_text_and_sends_nothing(): void
    {
        Mail::fake();

        // Every post counts, also the refused ones.
        for ($i = 0; $i < 10; $i++) {
            $this->send($this->report(['concern_description' => '']))->assertStatus(422);
        }
        $page = $this->send($this->report(['concern_description' => self::MARKER.' kept']));

        $page->assertStatus(429)->assertSee('Too many tries. Please try again in')->assertSee('Your text is still here.')->assertSee(self::MARKER.' kept');
        Mail::assertNothingSent();
    }

    public function test_the_daily_limit_of_30(): void
    {
        Mail::fake();
        $this->travelTo(now()->startOfDay()->addHours(1));

        // Three hours with 10 posts each (the hourly limit is not reached); the 31st post of the day is refused.
        for ($hour = 0; $hour < 3; $hour++) {
            for ($i = 0; $i < 10; $i++) {
                $this->send($this->report(['concern_description' => '']))->assertStatus(422);
            }
            $this->travel(61)->minutes();
        }
        $this->send($this->report(['concern_description' => self::MARKER.' kept']))->assertStatus(429)
            ->assertSee('Too many tries. Please try again in')->assertSee(self::MARKER.' kept');
        Mail::assertNothingSent();
    }

    public function test_expired_form_keeps_the_text(): void
    {
        Mail::fake();

        $page = $this->sendChecked($this->report(['concern_description' => self::MARKER.' kept']), 'an-old-token');

        $page->assertStatus(419)->assertSee('The page was open for a long time. Your text is still here: please send it again.')->assertSee(self::MARKER.' kept')
            ->assertSee('name="_token"', false);
        Mail::assertNothingSent();

        // The fresh token of that page, sent again with the same text, goes through.
        $this->assertSame(1, preg_match('/name="_token" value="([^"]+)"/', $page->getContent(), $found));
        $this->sendChecked($this->report(['concern_description' => self::MARKER.' kept']), $found[1])->assertRedirect('/report-a-concern');
        Mail::assertSentCount(1);
    }

    public function test_expired_form_from_another_site_is_not_answered_with_its_text(): void
    {
        Mail::fake();

        $this->withHeaders(['Sec-Fetch-Site' => 'cross-site'])
            ->sendChecked($this->report(['concern_description' => self::MARKER.' injected']), 'an-old-token')
            ->assertStatus(419)->assertDontSee(self::MARKER)->assertDontSee('Your text is still here')->assertDontSee('name="concern_description"', false);

        $this->withHeaders(['Origin' => 'https://evil.example.test'])
            ->sendChecked($this->report(['concern_description' => self::MARKER.' injected']), 'an-old-token')
            ->assertStatus(419)->assertDontSee(self::MARKER)->assertDontSee('name="concern_description"', false);

        Mail::assertNothingSent();
    }

    public function test_refused_posts_leave_nothing_in_the_log(): void
    {
        Mail::fake();
        $log = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$log) {
            $log[] = $event->message.' '.json_encode($event->context);
        });

        $this->send($this->report(['concern_description' => '']))->assertStatus(422);
        for ($i = 0; $i < 9; $i++) {
            $this->send($this->report(['concern_description' => '']));
        }
        $this->send($this->report())->assertStatus(429);
        // The token is checked before the limiter, so the expired form is answered (and not counted) at any time.
        $this->sendChecked($this->report(['concern_description' => self::MARKER]), 'an-old-token')->assertStatus(419);

        $this->assertSame([], $log);
    }

    public function test_refused_post_with_database_cache_and_sessions_leaves_no_marker(): void
    {
        Mail::fake();
        config(['session.driver' => 'database', 'session.encrypt' => false, 'cache.default' => 'database']);
        // The limiter was built with the array store at boot: build it again on the database store.
        $old = $this->app->make(RateLimiter::class);
        $limiters = (new \ReflectionProperty($old, 'limiters'))->getValue($old);
        $new = new RateLimiter(Cache::driver('database'));
        (new \ReflectionProperty($new, 'limiters'))->setValue($new, $limiters);
        $this->app->instance(RateLimiter::class, $new);
        $tables = Schema::getTableListing(null, false);

        $this->send($this->everything(['concern_description' => '']))->assertStatus(422);
        $this->get('/report-a-concern')->assertOk();

        foreach ($tables as $table) {
            foreach (DB::table($table)->get() as $row) {
                $this->assertStringNotContainsStringIgnoringCase(self::MARKER, json_encode($row), "table $table holds the report");
                $this->assertStringNotContainsStringIgnoringCase(self::MARKER, (string) base64_decode((string) ($row->payload ?? '')), "table $table holds the report");
            }
        }
        $this->assertGreaterThan(0, DB::table('cache')->count(), 'the limiter counters were expected in the database cache');
        Mail::assertNothingSent();
    }

    public function test_csrf_is_required(): void
    {
        Mail::fake();

        $this->app->instance('env', 'staging');
        config(['mail.default' => 'smtp']);

        $this->post('/report-a-concern', $this->report())->assertStatus(419);
        $this->sendChecked($this->report())->assertRedirect('/report-a-concern');
        Mail::assertSentCount(1);
    }

    /** R1-69: the exception handler must name every field of the form, in case one day an error does send the form back. */
    public function test_no_field_of_the_form_is_ever_kept_in_the_session(): void
    {
        $handler = app(ExceptionHandler::class);
        $dontFlash = (new \ReflectionProperty($handler, 'dontFlash'))->getValue($handler);
        $html = $this->get('/report-a-concern')->assertOk()->getContent();
        preg_match_all('/name="(concern_[a-z_]+)(?:\[\])?"/', $html, $m);

        $this->assertNotEmpty($m[1]);
        $this->assertSame([], array_values(array_diff(array_unique($m[1]), $dontFlash)));
    }

    /** R1-95: the staging site writes to the real address, so a tester's report says at first sight that it is one. */
    public function test_on_staging_the_subject_and_the_first_line_say_test_and_elsewhere_not(): void
    {
        $mail = fn () => new ConcernReport(['events' => ['ERNC'], 'event_other' => '', 'type' => 'Other', 'type_other' => '', 'description' => 'Invented.', 'more' => '', 'first' => '', 'last' => '', 'email' => '']);

        foreach (['production', 'testing'] as $environment) {
            $this->app->detectEnvironment(fn () => $environment);
            $this->assertSame('A concern was reported through the ERN website', $mail()->envelope()->subject);
            $this->assertStringStartsWith('A concern was reported through the ERN website.', $mail()->render());
        }

        $this->app->detectEnvironment(fn () => 'staging');
        $this->assertSame('[Test, staging] A concern was reported through the ERN website', $mail()->envelope()->subject);
        $this->assertStringStartsWith("This is a test from the staging site, not a real concern.\n\nA concern was reported through the ERN website.", $mail()->render());
    }
}
