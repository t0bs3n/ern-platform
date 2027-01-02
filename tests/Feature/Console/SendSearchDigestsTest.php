<?php

namespace Tests\Feature\Console;

use App\Database\DigestStopLink;
use App\Database\SavedSearches;
use App\Database\SearchDigest;
use App\Database\SearchDigestSender;
use App\Models\MemberMailing;
use App\Models\Publication;
use App\Models\SystemValue;
use App\Models\User;
use App\Search\BasePublicationSearch;
use App\Search\PublicationQuery;
use App\Search\PublicationSearch;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Grammars\MariaDbGrammar;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Support\SendsDecisions;
use Tests\TestCase;

/**
 * R6-08: the job that sends the saved-search e-mails. Time is pinned to 10 February 2027, 10:00 UTC (the run's start; the cut-off is
 * 09:55). Invented members, addresses and entries only; nothing leaves the machine.
 */
class SendSearchDigestsTest extends TestCase
{
    // DatabaseMigrations, not RefreshDatabase: MySQL's full-text index only sees rows that are committed (as in SearchTest and AddedBetweenTest).
    use DatabaseMigrations;
    use SendsDecisions;

    private const START = '2027-02-10 10:00:00';

    private const CUT_OFF = '2027-02-10 09:55:00';

    /** A week and a bit before the start: due for "Every week". */
    private const OLD = '2027-02-02 09:00:00';

    /** @var list<array{string, string, array<string, mixed>}> */
    private array $logged = [];

    private int $counter = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSending();
        $this->travelTo(CarbonImmutable::parse(self::START, 'UTC'));
        config(['app.url' => 'https://ern.test', 'ern.digests' => ['batch' => 20, 'pause_ms' => 1000, 'max_seconds' => 30, 'max_members' => 200]]);
        Events::listen(MessageLogged::class, function (MessageLogged $e) {
            $this->logged[] = [$e->level, $e->message, $e->context];
        });
    }

    private function member(?string $email = null, array $more = []): User
    {
        $this->counter++;

        return User::factory()->create($more + ['email' => $email ?? 'digest'.$this->counter.'@example.test']);
    }

    /** @param  array<string, string>  $input */
    private function search(User $user, array $input = ['q' => 'esports'], string $frequency = 'week', ?string $checked = self::OLD): int
    {
        $params = PublicationQuery::fromArray($input)->toParams();

        return DB::table('saved_searches')->insertGetId([
            'user_id' => $user->id, 'params' => json_encode($params), 'params_hash' => SavedSearches::hash($params),
            'email_frequency' => $frequency, 'digest_checked_at' => $frequency === 'none' ? null : $checked,
            'created_at' => '2027-01-01 08:00:00', 'updated_at' => '2027-01-01 08:00:00',
        ]);
    }

    private function entry(string $title = 'Esports and stress (example)', string $added = '2027-02-05 12:00:00', array $more = []): Publication
    {
        return Publication::factory()->create($more + ['title' => $title, 'added_at' => $added, 'summary' => null, 'language' => 'en', 'type' => 'article', 'topic' => 'Psychology', 'open_access' => false, 'year' => 2026]);
    }

    /** @return array{int, string} */
    private function runJob(): array
    {
        $code = Artisan::call('ern:send-search-digests');

        return [$code, Artisan::output()];
    }

    /** @return list<string> */
    private function addressesSent(): array
    {
        return array_map(fn ($m) => $m['to'][0], $this->transport->messages);
    }

    private function checked(int $searchId): ?string
    {
        return DB::table('saved_searches')->where('id', $searchId)->value('digest_checked_at');
    }

    private function utc(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC');
    }

    private function answer(int $code, ?string $enhanced = null): TransportException
    {
        return new TransportException('Expected response code "250" but got code "'.$code.'", with message "'.$code.($enhanced !== null ? ' '.$enhanced : '').' refused".', $code);
    }

    /** The slugs listed in the text of the e-mail at this position. @return list<string> */
    private function slugsIn(int $position = 0): array
    {
        preg_match_all('~https://ern\.test/database/([a-z0-9-]+)~', $this->transport->messages[$position]['text'], $found);

        return $found[1];
    }

    // What is due

    public function test_a_weekly_search_is_due_after_seven_days_and_not_a_second_before(): void
    {
        $this->entry();
        $exact = $this->search($this->member(), checked: '2027-02-03 10:00:00');
        $early = $this->search($this->member(), checked: '2027-02-03 10:00:01');

        $this->runJob();

        $this->assertSame(['digest1@example.test'], $this->addressesSent());
        $this->assertSame(self::CUT_OFF, $this->checked($exact));
        $this->assertSame('2027-02-03 10:00:01', $this->checked($early));
    }

    public function test_a_monthly_search_is_due_after_one_calendar_month_and_not_before(): void
    {
        $this->entry('Old news (example)', '2027-01-31 12:00:00');
        $this->entry('New news (example)', '2027-02-28 12:00:00');
        $jan31 = $this->search($this->member(), ['q' => 'news'], 'month', '2027-01-31 10:00:00');
        $feb28 = $this->search($this->member(), ['q' => 'news'], 'month', '2027-02-28 10:00:00');

        foreach (['2027-02-28 10:00:00', '2027-03-01 09:59:59'] as $now) {
            $this->travelTo(CarbonImmutable::parse($now, 'UTC'));
            $this->runJob();
        }
        // 31 January is not yet a month back on 28 February, and on 1 March at 09:59:59 only a second away from "due" on 1 February 10:00.
        $this->assertCount(1, $this->transport->messages, 'Due on the first of March (a month back from then is the first of February).');
        $this->assertSame(['digest1@example.test'], $this->addressesSent());
        $this->assertSame('2027-03-01 09:54:59', $this->checked($jan31));
        $this->assertSame('2027-02-28 10:00:00', $this->checked($feb28));

        $this->transport->messages = [];
        $this->travelTo(CarbonImmutable::parse('2027-03-28 09:59:59', 'UTC'));
        $this->runJob();
        $this->assertSame([], $this->transport->messages, 'A second short of a month after 28 February.');

        $this->travelTo(CarbonImmutable::parse('2027-03-28 10:00:00', 'UTC'));
        $this->runJob();
        $this->assertSame(['digest2@example.test'], $this->addressesSent());
        $this->assertSame('2027-03-28 09:55:00', $this->checked($feb28));
    }

    public function test_nothing_new_sends_nothing_but_moves_the_time_to_the_cut_off(): void
    {
        $id = $this->search($this->member());

        [, $out] = $this->runJob();

        $this->assertSame([], $this->transport->messages);
        $this->assertSame(self::CUT_OFF, $this->checked($id));
        $this->assertSame(0, DB::table('digest_stop_links')->count());
        $this->assertSame("Saved-search e-mails: sent 0, nothing new 1, not addressable 0.\n", $out);
    }

    public function test_an_entry_added_before_the_time_is_never_sent_again(): void
    {
        $this->entry('Esports once (example)', '2027-02-09 08:00:00');
        $this->search($this->member());

        $this->runJob();
        $this->assertCount(1, $this->transport->messages);

        $this->travelTo(CarbonImmutable::parse(self::START, 'UTC')->addDays(7));
        $this->runJob();
        $this->travelTo(CarbonImmutable::parse(self::START, 'UTC')->addDays(14));
        $this->runJob();

        $this->assertCount(1, $this->transport->messages);
    }

    public function test_an_entry_added_in_the_last_five_minutes_comes_in_the_next_e_mail(): void
    {
        $in = $this->entry('Esports at the cut-off (example)', self::CUT_OFF);
        $out = $this->entry('Esports one second later (example)', '2027-02-10 09:55:01');
        $this->search($this->member());

        $this->runJob();
        $this->assertSame([$in->slug], $this->slugsIn(0));

        $this->travelTo(CarbonImmutable::parse(self::START, 'UTC')->addDays(7));
        $this->runJob();
        $this->assertCount(2, $this->transport->messages);
        $this->assertSame([$out->slug], $this->slugsIn(1));
    }

    public function test_a_hidden_or_merged_entry_is_never_sent(): void
    {
        $shown = $this->entry('Esports shown (example)');
        $this->entry('Esports hidden (example)')->forceFill(['status' => Publication::HIDDEN])->save();
        $this->entry('Esports merged (example)')->forceFill(['status' => Publication::MERGED])->save();
        $this->search($this->member());

        $this->runJob();

        $this->assertSame([$shown->slug], $this->slugsIn(0));
    }

    public function test_the_search_matches_like_the_feed(): void
    {
        $this->entry('Esports psychology (example)', '2027-02-05 10:00:00', ['year' => 2022, 'authors' => 'Scholz, T. M.', 'open_access' => true]);
        $this->entry('Esports law (example)', '2027-02-05 11:00:00', ['year' => 2022, 'authors' => 'Weber, K.', 'topic' => 'Law and governance', 'language' => 'de', 'type' => 'book']);
        $this->entry('Gaming spectators (example)', '2027-02-05 12:00:00', ['year' => 2008, 'authors' => 'Okafor, N.']);
        $this->entry('Esports too late (example)', '2027-02-10 09:56:00');
        $search = app(PublicationSearch::class);

        foreach ([['q' => 'esports'], ['type' => 'book'], ['topic' => 'Psychology'], ['years' => 'y20'], ['oa' => '1'], ['author' => 'Weber'], ['lang' => 'de'], ['q' => 'esports', 'years' => 'y20']] as $input) {
            $this->transport->messages = [];
            $user = $this->member();
            $id = $this->search($user, $input);
            $query = PublicationQuery::fromArray($input);
            $expected = $search->newest($query, 50)->filter(fn ($p) => $p->added_at > CarbonImmutable::parse(self::OLD, 'UTC') && $p->added_at <= CarbonImmutable::parse(self::CUT_OFF, 'UTC'))->pluck('slug')->all();

            $this->runJob();

            $this->assertNotSame([], $expected, json_encode($input));
            $this->assertSame($expected, $this->slugsIn(0), json_encode($input));
            $this->assertSame(self::CUT_OFF, $this->checked($id));
        }
    }

    public function test_a_search_for_an_earlier_topic_mails_a_new_entry_and_none_from_the_literature_database(): void
    {
        $new = $this->entry('Esports and sleep (example)', '2027-02-05 12:00:00', ['topic' => null]);
        $new->setTopics(['mental-health']);
        Publication::factory()->literature()->create(['title' => 'From the literature database (example)'])->setTopics(['mental-health']);
        $this->search($this->member(), ['topic' => 'Psychology']);

        $this->runJob();

        $this->assertSame([$new->slug], $this->slugsIn(0));
        $this->assertStringContainsString('Psychology (earlier topic)', $this->transport->messages[0]['text']);
    }

    public function test_at_most_ten_per_search_and_and_k_more_with_the_search_link(): void
    {
        foreach (range(1, 13) as $n) {
            $this->entry('Esports entry '.sprintf('%02d', $n).' (example)', '2027-02-05 '.sprintf('%02d', $n).':00:00');
        }
        $this->search($this->member(), ['q' => 'esports', 'type' => 'article']);

        $this->runJob();

        $message = $this->transport->messages[0];
        $this->assertSame('New in the ERN database: 13 entries for your saved searches', $message['subject']);
        $this->assertCount(10, $this->slugsIn(0));
        $this->assertStringContainsString('Esports entry 13 (example)', $message['text']);
        $this->assertStringNotContainsString('Esports entry 03 (example)', $message['text']);
        $this->assertStringContainsString('and 3 more. See them in the database: https://ern.test/database?q=esports&type=article', $message['text']);
        $this->assertStringContainsString('and 3 more', $message['html']);
    }

    public function test_one_e_mail_per_member_covering_all_due_searches_and_none_that_is_not_due(): void
    {
        $this->entry('Esports stress (example)');
        $this->entry('Gaming law (example)', '2027-02-06 12:00:00', ['topic' => 'Law and governance']);
        $user = $this->member();
        $a = $this->search($user, ['q' => 'stress']);
        $b = $this->search($user, ['topic' => 'Law and governance'], 'week', '2027-02-01 00:00:00');
        $notDue = $this->search($user, ['q' => 'gaming'], 'week', '2027-02-08 00:00:00');

        $this->runJob();

        $this->assertCount(1, $this->transport->messages);
        $text = $this->transport->messages[0]['text'];
        $this->assertStringContainsString('“stress”', $text);
        $this->assertStringContainsString('Law and governance', $text);
        $this->assertStringNotContainsString('“gaming”', $text);
        $this->assertSame('New in the ERN database: 2 entries for your saved searches', $this->transport->messages[0]['subject']);
        $this->assertSame(self::CUT_OFF, $this->checked($a));
        $this->assertSame(self::CUT_OFF, $this->checked($b));
        $this->assertSame('2027-02-08 00:00:00', $this->checked($notDue));
    }

    public function test_only_searches_with_new_entries_appear_and_all_due_times_move(): void
    {
        $this->entry('Esports stress (example)');
        $user = $this->member();
        $withNew = $this->search($user, ['q' => 'stress']);
        $without = $this->search($user, ['q' => 'burnout']);

        $this->runJob();

        $text = $this->transport->messages[0]['text'];
        $this->assertStringContainsString('“stress”', $text);
        $this->assertStringNotContainsString('burnout', $text);
        $this->assertSame(self::CUT_OFF, $this->checked($withNew));
        $this->assertSame(self::CUT_OFF, $this->checked($without));
    }

    public function test_an_entry_under_two_searches_counts_once(): void
    {
        $this->entry('Esports stress (example)');
        $user = $this->member();
        $this->search($user, ['q' => 'stress']);
        $this->search($user, ['q' => 'esports']);

        $this->runJob();

        $this->assertSame('New in the ERN database: 1 entry for your saved searches', $this->transport->messages[0]['subject']);
        $this->assertSame(2, substr_count($this->transport->messages[0]['text'], 'Esports stress (example)'));
    }

    public function test_the_subject_counts_entries_that_are_not_listed_once_too(): void
    {
        foreach (range(1, 12) as $n) {
            $this->entry('Esports stress '.$n.' (example)');
        }
        $user = $this->member();
        $this->search($user, ['q' => 'stress']);
        $this->search($user, ['q' => 'esports']);

        $this->runJob();

        $this->assertSame('New in the ERN database: 12 entries for your saved searches', $this->transport->messages[0]['subject']);
        $this->assertSame(2, substr_count($this->transport->messages[0]['text'], 'and 2 more.'));
    }

    public function test_searches_saved_one_after_the_other_come_in_one_e_mail_from_then_on(): void
    {
        $this->entry('Esports stress (example)', '2027-02-09 12:00:00');
        $user = $this->member();
        $first = $this->search($user, ['q' => 'stress'], 'week', '2027-02-03 10:00:00');
        $second = $this->search($user, ['q' => 'esports'], 'week', '2027-02-03 10:00:50');
        $within = $this->search($user, ['q' => 'example'], 'month', '2027-01-11 10:00:00');
        $later = $this->search($user, ['q' => 'gaming'], 'week', '2027-02-04 10:00:01');

        $this->runJob();

        $this->assertCount(1, $this->transport->messages);
        $this->assertStringContainsString('“stress”', $this->transport->messages[0]['text']);
        $this->assertStringContainsString('“esports”', $this->transport->messages[0]['text']);
        foreach ([$first, $second, $within] as $search) {
            $this->assertSame(self::CUT_OFF, $this->checked($search));
        }
        $this->assertSame('2027-02-04 10:00:01', $this->checked($later));
    }

    public function test_a_search_that_is_almost_due_does_not_start_an_e_mail(): void
    {
        $this->entry('Esports stress (example)', '2027-02-09 12:00:00');
        $search = $this->search($this->member(), ['q' => 'stress'], 'week', '2027-02-03 10:00:50');

        $this->runJob();

        $this->assertSame([], $this->transport->messages);
        $this->assertSame('2027-02-03 10:00:50', $this->checked($search));
    }

    // The e-mail

    public function test_one_recipient_the_bare_address_no_cc_no_bcc_and_a_plain_text_part(): void
    {
        $this->entry();
        $this->search($this->member('maja.zeller@example.test', ['first_name' => 'Maja', 'last_name' => 'Zeller']));

        $this->runJob();

        $message = $this->transport->messages[0];
        $this->assertSame(['maja.zeller@example.test'], $message['recipients']);
        $this->assertSame(['maja.zeller@example.test'], $message['to']);
        $this->assertSame([''], $message['to_names']);
        $this->assertSame([], $message['cc']);
        $this->assertSame([], $message['bcc']);
        $this->assertStringContainsString('New entries in the ERN database match your saved searches.', $message['text']);
        $this->assertNotSame('', $message['html']);
        $this->assertStringNotContainsString('Maja', $message['text'].$message['html']);
        $this->assertStringNotContainsString('Zeller', $message['text'].$message['html']);
        $this->assertStringNotContainsString('esports', strtolower($message['subject']));
    }

    public function test_both_list_unsubscribe_headers_and_their_link_stops_the_e_mails(): void
    {
        $this->entry();
        $user = $this->member();
        $a = $this->search($user);
        $b = $this->search($user, ['q' => 'stress']);

        $this->runJob();

        $message = $this->transport->messages[0];
        $this->assertSame('List-Unsubscribe=One-Click', $message['list_unsubscribe_post']);
        $this->assertMatchesRegularExpression('~^<https://ern\.test/saved/stop-emails/[A-Za-z0-9]{48}>$~', $message['list_unsubscribe']);
        $path = substr(trim($message['list_unsubscribe'], '<>'), strlen('https://ern.test'));
        $this->assertStringContainsString(substr($path, -48), $message['text']);

        $this->post($path, ['List-Unsubscribe' => 'One-Click'])->assertOk();

        $this->assertSame(['none', 'none'], DB::table('saved_searches')->whereIn('id', [$a, $b])->orderBy('id')->pluck('email_frequency')->all());
    }

    public function test_each_e_mail_has_its_own_stop_link_row_and_token(): void
    {
        $this->entry();
        $one = $this->member();
        $two = $this->member();
        $this->search($one);
        $this->search($two);

        $this->runJob();
        $this->travelTo(CarbonImmutable::parse(self::START, 'UTC')->addDays(7));
        $this->entry('Esports again (example)', '2027-02-12 12:00:00');
        $this->runJob();

        $this->assertCount(4, $this->transport->messages);
        $tokens = array_map(fn ($m) => substr(trim($m['list_unsubscribe'], '<>'), -48), $this->transport->messages);
        $this->assertCount(4, array_unique($tokens));
        $this->assertSame(4, DB::table('digest_stop_links')->count());
        foreach ([0 => $one, 1 => $two, 2 => $one, 3 => $two] as $position => $owner) {
            $this->assertSame($owner->id, DigestStopLink::find($tokens[$position])?->id, 'Position '.$position);
        }
    }

    // Who may get it

    public function test_a_member_who_asked_to_end_an_ended_member_an_unapproved_account_and_one_without_the_member_role_get_nothing(): void
    {
        $this->entry();
        $ids = [];
        foreach ([
            'requested' => ['membership_end_requested_at' => now()->subDay()],
            'ended' => ['membership_ended_at' => now()->subDay()],
            'unapproved' => ['approved_at' => null],
        ] as $name => $attributes) {
            $ids[$name] = $this->search($this->member(null, $attributes));
        }
        $noRole = $this->member();
        $noRole->roles()->delete();
        $ids['no role'] = $this->search($noRole);
        $fine = $this->search($this->member('fine@example.test'));

        $this->runJob();

        $this->assertSame(['fine@example.test'], $this->addressesSent());
        foreach ($ids as $name => $id) {
            $this->assertSame(self::OLD, $this->checked($id), $name);
        }
        $this->assertSame(self::CUT_OFF, $this->checked($fine));
    }

    public function test_a_member_who_lost_the_right_between_choosing_and_sending_gets_nothing(): void
    {
        $this->entry();
        $digest = app(SearchDigest::class);
        $cases = [
            'asked to end' => fn (User $u) => $u->forceFill(['membership_end_requested_at' => now()])->save(),
            'ended' => fn (User $u) => $u->forceFill(['membership_ended_at' => now()])->save(),
            'unapproved' => fn (User $u) => $u->forceFill(['approved_at' => null])->save(),
            'role taken' => fn (User $u) => $u->roles()->delete(),
        ];
        foreach ($cases as $name => $change) {
            $user = $this->member();
            $id = $this->search($user);
            $this->assertContains($user->id, $digest->candidates($this->utc(), 200)->all(), $name);

            $change($user);

            $this->assertSame('skip', app(SearchDigestSender::class)->sendTo($user->id, $this->utc(), SearchDigest::cutOff($this->utc())), $name);
            $this->assertSame(self::OLD, $this->checked($id), $name);
        }
        $this->assertSame([], $this->transport->messages);
        $this->assertSame(0, DB::table('digest_stop_links')->count());
    }

    public function test_a_member_whose_searches_are_all_no_e_mail_gets_nothing(): void
    {
        $this->entry();
        $this->search($this->member(), frequency: 'none');

        [, $out] = $this->runJob();

        $this->assertSame([], $this->transport->messages);
        $this->assertSame("Saved-search e-mails: sent 0, nothing new 0, not addressable 0.\n", $out);
    }

    // Waiting for the other senders

    public function test_the_job_waits_while_an_e_mail_to_all_members_is_waiting_sending_or_paused(): void
    {
        $this->entry();
        $this->search($this->member());
        foreach ([MemberMailing::WAITING, MemberMailing::SENDING, MemberMailing::PAUSED] as $status) {
            $mailing = (new MemberMailing)->fill(['subject' => 'News', 'body' => 'Text'])->forceFill([
                'kind' => MemberMailing::KIND_GENERAL, 'status' => $status, 'created_by' => $this->admin->id, 'sent_by' => $this->admin->id,
                'started_at' => now(), 'recipients_count' => 1, 'cursor_user_id' => 0,
            ]);
            $mailing->save();

            [, $out] = $this->runJob();

            $this->assertSame("Another e-mail is going out: saved-search e-mails wait.\n", $out, $status);
            $this->assertSame([], $this->transport->messages, $status);
            $mailing->forceFill(['status' => MemberMailing::SENT, 'finished_at' => now()])->save();
        }

        $this->runJob();
        $this->assertCount(1, $this->transport->messages);
    }

    public function test_the_job_waits_while_a_decision_is_marked_and_not_sent(): void
    {
        $this->entry();
        $this->search($this->member());
        $decision = $this->saved('accept', $this->another(), ['send_requested_at' => now(), 'send_requested_by' => $this->editor->id]);

        [, $out] = $this->runJob();

        $this->assertSame("Another e-mail is going out: saved-search e-mails wait.\n", $out);
        $this->assertSame([], $this->transport->messages);

        $decision->forceFill(['sent_at' => now()])->save();
        $this->runJob();
        $this->assertCount(1, $this->transport->messages);
    }

    public function test_the_job_does_nothing_without_the_smtp_mailer_and_a_from_address(): void
    {
        $this->entry();
        $id = $this->search($this->member());

        foreach ([['mail.default' => 'log'], ['mail.from.address' => '']] as $change) {
            config($change);
            [$code, $out] = $this->runJob();

            $this->assertSame(0, $code);
            $this->assertSame("Sending is switched off: the mail settings are not complete.\n", $out);
            $this->assertSame(self::OLD, $this->checked($id));
        }
    }

    // Limits

    public function test_the_batch_limit_and_the_clamp_and_oldest_first(): void
    {
        $this->entry('Esports (example)', '2027-02-09 12:00:00');
        // Checked times in a different order than the ids, so "oldest first" is not "lowest id first".
        $times = ['2027-02-05 09:00:00', '2027-02-03 09:00:00', '2027-02-04 09:00:00', '2027-02-01 09:00:00', '2027-02-02 09:00:00'];
        $members = [];
        foreach ($times as $i => $time) {
            $members[$i] = $this->member('m'.$i.'@example.test');
            $this->search($members[$i], checked: $time);
        }
        config(['ern.digests.batch' => 3]);

        $this->runJob();

        $this->assertSame(['m3@example.test', 'm4@example.test', 'm1@example.test'], $this->addressesSent());
    }

    public function test_the_batch_is_clamped_to_one_to_twenty(): void
    {
        $this->entry('Esports (example)', '2027-02-09 12:00:00');
        foreach (range(1, 22) as $i) {
            $this->search($this->member(), checked: '2027-02-02 09:00:00');
        }

        config(['ern.digests.batch' => 0]);
        $this->runJob();
        $this->assertCount(1, $this->transport->messages);

        config(['ern.digests.batch' => 99]);
        $this->runJob();
        $this->assertCount(21, $this->transport->messages, 'One earlier plus twenty.');

        config(['ern.digests.batch' => 99]);
        $this->runJob();
        $this->assertCount(22, $this->transport->messages);
    }

    public function test_the_time_budget_and_the_member_limit_end_a_run(): void
    {
        $this->entry('Esports (example)', '2027-02-09 12:00:00');
        foreach (range(1, 5) as $i) {
            $this->search($this->member(), checked: '2027-02-02 09:00:00');
        }

        config(['ern.digests.max_seconds' => 2]);
        $this->runJob();
        $this->assertCount(2, $this->transport->messages, 'Each e-mail is followed by a pause of one second; after two seconds the run is over.');

        config(['ern.digests.max_seconds' => 30, 'ern.digests.max_members' => 2]);
        $this->runJob();
        $this->assertCount(4, $this->transport->messages);
    }

    public function test_the_pause_between_e_mails(): void
    {
        $this->entry('Esports (example)', '2027-02-09 12:00:00');
        foreach (range(1, 3) as $i) {
            $this->search($this->member(), checked: '2027-02-02 09:00:00');
        }
        config(['ern.digests.pause_ms' => 10]);

        $this->runJob();

        Sleep::assertSleptTimes(2);
        Sleep::assertSequence([Sleep::for(200)->milliseconds(), Sleep::for(200)->milliseconds()]);
    }

    // Failures

    public function test_a_mail_server_error_rolls_back_the_stop_link_and_the_times_and_stops_the_run(): void
    {
        $this->entry('Esports (example)', '2027-02-09 12:00:00');
        $one = $this->search($this->member('ok@example.test'), checked: '2027-02-02 09:00:00');
        $two = $this->search($this->member('fails@example.test'), checked: '2027-02-02 10:00:00');
        $three = $this->search($this->member('later@example.test'), checked: '2027-02-02 11:00:00');
        $this->transport->failure = fn (string $to) => $to === 'fails@example.test' ? $this->answer(421) : null;

        [, $out] = $this->runJob();

        $this->assertSame(['ok@example.test'], $this->addressesSent());
        $this->assertSame(1, DB::table('digest_stop_links')->count());
        $this->assertSame('2027-02-02 10:00:00', $this->checked($two));
        $this->assertSame('2027-02-02 11:00:00', $this->checked($three));
        $this->assertSame(self::CUT_OFF, $this->checked($one));
        $this->assertSame("Saved-search e-mails: sent 1, nothing new 0, not addressable 0. The mail server refused an e-mail or did not confirm it: the run stopped.\n", $out);
        $this->assertNotNull(SystemValue::time(SystemValue::DIGESTS_PAUSED_AT));

        $this->transport->failure = null;
        $this->runJob();
        $this->assertSame(['ok@example.test', 'fails@example.test', 'later@example.test'], $this->addressesSent());
    }

    public function test_paused_at_is_set_once_and_emptied_by_the_next_sent_e_mail(): void
    {
        $this->entry('Esports (example)', '2027-02-09 12:00:00');
        $this->search($this->member());
        $this->transport->failure = fn () => $this->answer(421);

        $this->runJob();
        $first = SystemValue::time(SystemValue::DIGESTS_PAUSED_AT);
        $this->assertSame(self::START, $first->utc()->format('Y-m-d H:i:s'));

        $this->travelTo($this->utc()->addHour());
        $this->runJob();
        $this->assertEquals($first, SystemValue::time(SystemValue::DIGESTS_PAUSED_AT));

        $this->transport->failure = null;
        $this->runJob();
        $this->assertCount(1, $this->transport->messages);
        $this->assertNull(SystemValue::time(SystemValue::DIGESTS_PAUSED_AT));
    }

    public function test_an_unusable_address_and_a_refusal_for_good_move_the_times_on_and_the_others_go_on(): void
    {
        $this->entry('Esports (example)', '2027-02-09 12:00:00');
        $bad = $this->search($this->member('gone@example.test'), checked: '2027-02-02 09:00:00');
        $empty = $this->search($this->member(''), checked: '2027-02-02 10:00:00');
        $good = $this->search($this->member('good@example.test'), checked: '2027-02-02 11:00:00');
        $this->transport->failure = fn (string $to) => $to === 'gone@example.test' ? $this->answer(550, '5.1.1') : null;

        [, $out] = $this->runJob();

        $this->assertSame(['good@example.test'], $this->addressesSent());
        $this->assertSame(self::CUT_OFF, $this->checked($bad));
        $this->assertSame(self::CUT_OFF, $this->checked($empty));
        $this->assertSame(self::CUT_OFF, $this->checked($good));
        $this->assertSame(1, DB::table('digest_stop_links')->count(), 'Only the e-mail that went out has a stop link.');
        $this->assertNull(SystemValue::time(SystemValue::DIGESTS_PAUSED_AT));
        $this->assertSame("Saved-search e-mails: sent 1, nothing new 0, not addressable 2.\n", $out);
        $warnings = array_values(array_filter($this->logged, fn ($l) => $l[0] === 'warning'));
        $this->assertSame('A saved-search e-mail could not be addressed.', $warnings[0][1]);
        $this->assertSame(['member' => User::where('email', 'gone@example.test')->value('id'), 'error' => TransportException::class, 'code' => 550], $warnings[0][2]);
    }

    public function test_a_temporary_refusal_451_and_a_5_7_x_answer_stop_without_moving_the_times(): void
    {
        $this->entry('Esports (example)', '2027-02-09 12:00:00');
        $id = $this->search($this->member());

        foreach ([$this->answer(451, '4.7.1'), $this->answer(550, '5.7.1'), $this->answer(554)] as $error) {
            $this->transport->failure = fn () => $error;
            [, $out] = $this->runJob();

            $this->assertSame('2027-02-02 09:00:00', $this->checked($id));
            $this->assertStringContainsString('the run stopped', $out);
            $this->assertSame(0, DB::table('digest_stop_links')->count());
        }
        $this->assertSame([], $this->transport->messages);
    }

    public function test_a_5xx_refusal_three_runs_in_a_row_skips_that_member_and_a_connection_error_never_counts(): void
    {
        $this->entry('Esports (example)', '2027-02-09 12:00:00');
        $stuck = $this->search($this->member('stuck@example.test'), checked: '2027-02-02 09:00:00');
        $other = $this->search($this->member('other@example.test'), checked: '2027-02-02 10:00:00');
        $this->transport->failure = fn (string $to) => $to === 'stuck@example.test' ? $this->answer(554) : null;

        $this->runJob();
        $this->assertSame('1', SystemValue::query()->find(SystemValue::DIGESTS_REFUSED_RUNS)->value);
        // A connection error in between never counts and never resets.
        $this->transport->failure = fn () => new TransportException('Connection could not be established with host "mail.example.test".');
        $this->runJob();
        $this->assertSame('1', SystemValue::query()->find(SystemValue::DIGESTS_REFUSED_RUNS)->value);

        $this->transport->failure = fn (string $to) => $to === 'stuck@example.test' ? $this->answer(554) : null;
        $this->runJob();
        $this->assertSame('2', SystemValue::query()->find(SystemValue::DIGESTS_REFUSED_RUNS)->value);
        $this->assertSame([], $this->transport->messages);
        $this->assertSame('2027-02-02 09:00:00', $this->checked($stuck));

        [, $out] = $this->runJob();

        $this->assertSame(['other@example.test'], $this->addressesSent());
        $this->assertSame(self::CUT_OFF, $this->checked($stuck));
        $this->assertSame(self::CUT_OFF, $this->checked($other));
        $this->assertNull(SystemValue::query()->find(SystemValue::DIGESTS_REFUSED_RUNS));
        $this->assertNull(SystemValue::query()->find(SystemValue::DIGESTS_REFUSED_USER));
        $this->assertSame("Saved-search e-mails: sent 1, nothing new 0, not addressable 1.\n", $out);
        $warning = collect($this->logged)->first(fn ($l) => $l[1] === 'A saved-search e-mail was refused three times; skipped.');
        $this->assertSame(['member', 'error', 'code'], array_keys($warning[2]));
    }

    /** R6-22: an answer that everybody gets is about our mailbox. Nobody may lose their entries because of it. */
    public function test_a_sign_in_error_at_the_mailbox_loses_nothing(): void
    {
        $this->entry('Esports (example)', '2027-02-09 12:00:00');
        $a = $this->search($this->member('a@example.test'), checked: '2027-02-02 09:00:00');
        $b = $this->search($this->member('b@example.test'), checked: '2027-02-02 10:00:00');
        foreach ([530, 535, 504] as $code) {
            $this->transport->failure = fn () => $this->answer($code);
            for ($run = 0; $run < 5; $run++) {
                $this->assertStringContainsString('the run stopped', $this->runJob()[1]);
            }
        }
        $this->assertSame(['2027-02-02 09:00:00', '2027-02-02 10:00:00'], [$this->checked($a), $this->checked($b)]);
        $this->assertNull(SystemValue::query()->find(SystemValue::DIGESTS_REFUSED_RUNS));

        $this->transport->failure = null;
        $this->runJob();
        $this->assertSame(['a@example.test', 'b@example.test'], $this->addressesSent());
    }

    public function test_a_block_of_all_e_mails_skips_one_member_at_most(): void
    {
        $this->entry('Esports (example)', '2027-02-09 12:00:00');
        $searches = [];
        foreach (['a', 'b', 'c', 'd'] as $i => $name) {
            $searches[] = $this->search($this->member($name.'@example.test'), checked: '2027-02-02 0'.($i + 5).':00:00');
        }
        $this->transport->failure = fn () => $this->answer(554);
        for ($run = 0; $run < 30; $run++) {
            $this->runJob();
        }

        $this->assertSame([self::CUT_OFF, '2027-02-02 06:00:00', '2027-02-02 07:00:00', '2027-02-02 08:00:00'], array_map(fn ($id) => $this->checked($id), $searches));
        $this->assertNotNull(SystemValue::time(SystemValue::DIGESTS_PAUSED_AT));

        $this->transport->failure = null;
        $this->travel(16)->minutes();
        $this->runJob();
        $this->assertSame(['c@example.test', 'd@example.test', 'b@example.test'], $this->addressesSent());
        $this->assertNull(SystemValue::query()->find(SystemValue::DIGESTS_LAST_SKIPPED));
    }

    public function test_refused_members_in_a_row_do_not_hold_up_the_others_and_lose_nothing(): void
    {
        $this->entry('Esports (example)', '2027-02-09 12:00:00');
        $searches = [];
        foreach (['a', 'b', 'c', 'd'] as $hour => $name) {
            $searches[$name] = $this->search($this->member($name.'@example.test'), checked: '2027-02-02 0'.($hour + 5).':00:00');
        }
        $tries = [];
        $this->transport->failure = function (string $to) use (&$tries) {
            $tries[] = $to[0];

            return $to === 'd@example.test' ? null : $this->answer(554);
        };

        // A is refused three times and skipped, B is tried once and waits. Nothing more within a quarter of an hour.
        for ($run = 0; $run < 10; $run++) {
            $this->runJob();
        }
        $this->assertSame(['a', 'a', 'a', 'b'], $tries);
        $this->assertSame('2027-02-02 06:00:00', $this->checked($searches['b']));

        // The next try is with C, not with B again, then D gets the e-mail.
        $this->travel(16)->minutes();
        $this->runJob();
        $this->assertSame(['a', 'a', 'a', 'b', 'c'], $tries);
        $this->travel(16)->minutes();
        $this->runJob();
        $this->assertSame(['d@example.test'], $this->addressesSent());
        $this->assertSame('2027-02-02 07:00:00', $this->checked($searches['c']));
        $this->assertNull(SystemValue::query()->find(SystemValue::DIGESTS_LAST_SKIPPED));
    }

    public function test_a_block_of_everybody_is_tried_four_times_an_hour_at_most(): void
    {
        $this->entry('Esports (example)', '2027-02-09 12:00:00');
        $a = $this->search($this->member('a@example.test'), checked: '2027-02-02 05:00:00');
        $b = $this->search($this->member('b@example.test'), checked: '2027-02-02 06:00:00');
        $tries = 0;
        $this->transport->failure = function () use (&$tries) {
            $tries++;

            return $this->answer(554);
        };
        for ($minute = 0; $minute < 60; $minute++) {
            $this->runJob();
            $this->travel(1)->minutes();
        }
        $this->assertLessThanOrEqual(8, $tries);
        $this->assertSame('2027-02-02 06:00:00', $this->checked($b));
        $this->assertNotNull(SystemValue::time(SystemValue::DIGESTS_PAUSED_AT));
    }

    public function test_the_count_of_refusals_belongs_to_one_member_and_a_sent_e_mail_resets_it(): void
    {
        $this->entry('Esports (example)', '2027-02-09 12:00:00');
        $a = $this->member('a@example.test');
        $b = $this->member('b@example.test');
        $this->search($a, checked: '2027-02-02 09:00:00');
        $this->search($b, checked: '2027-02-02 10:00:00');

        $this->transport->failure = fn (string $to) => $to === 'a@example.test' ? $this->answer(554) : null;
        $this->runJob();
        $this->runJob();
        $this->assertSame('2', SystemValue::query()->find(SystemValue::DIGESTS_REFUSED_RUNS)->value);

        // A is sent now, then B is refused: the sent e-mail reset the count of A, and B starts at one.
        $this->transport->failure = fn (string $to) => $to === 'a@example.test' ? null : $this->answer(554);
        $this->runJob();
        $this->assertSame(['a@example.test'], $this->addressesSent());
        $this->assertSame((string) $b->id, SystemValue::query()->find(SystemValue::DIGESTS_REFUSED_USER)->value);
        $this->assertSame('1', SystemValue::query()->find(SystemValue::DIGESTS_REFUSED_RUNS)->value);

        $this->runJob();
        $this->assertSame('2', SystemValue::query()->find(SystemValue::DIGESTS_REFUSED_RUNS)->value);
    }

    public function test_an_address_that_cannot_be_used_moves_the_almost_due_search_on_too(): void
    {
        $this->entry('Esports (example)', '2027-02-09 12:00:00');
        $user = $this->member('not an address');
        $due = $this->search($user, checked: '2027-02-03 10:00:00');
        $almost = $this->search($user, ['q' => 'stress'], 'week', '2027-02-03 10:00:50');
        $later = $this->search($user, ['q' => 'gaming'], 'week', '2027-02-04 10:00:01');

        $this->runJob();

        $this->assertSame([], $this->transport->messages);
        $this->assertSame(self::CUT_OFF, $this->checked($due));
        $this->assertSame(self::CUT_OFF, $this->checked($almost));
        $this->assertSame('2027-02-04 10:00:01', $this->checked($later));
    }

    public function test_a_malformed_address_moves_the_time_on_and_the_run_goes_on(): void
    {
        $this->entry('Esports (example)', '2027-02-09 12:00:00');
        $bad = $this->search($this->member('not an address'), checked: '2027-02-02 09:00:00');
        $good = $this->search($this->member('good@example.test'), checked: '2027-02-02 10:00:00');

        [, $out] = $this->runJob();

        $this->assertSame(['good@example.test'], $this->addressesSent());
        $this->assertSame(self::CUT_OFF, $this->checked($bad));
        $this->assertSame(self::CUT_OFF, $this->checked($good));
        $this->assertSame(1, DB::table('digest_stop_links')->count());
        $this->assertNull(SystemValue::time(SystemValue::DIGESTS_PAUSED_AT));
        $this->assertSame("Saved-search e-mails: sent 1, nothing new 0, not addressable 1.\n", $out);
    }

    public function test_addresses_that_cannot_be_used_count_against_the_batch_and_the_pause(): void
    {
        $this->entry('Esports (example)', '2027-02-09 12:00:00');
        foreach (range(1, 22) as $i) {
            $this->search($this->member('bad address '.$i), checked: '2027-02-02 09:00:00');
        }

        [, $out] = $this->runJob();

        $this->assertSame("Saved-search e-mails: sent 0, nothing new 0, not addressable 20.\n", $out);
        $this->assertSame(2, DB::table('saved_searches')->where('digest_checked_at', '2027-02-02 09:00:00')->count());
        Sleep::assertSleptTimes(19);
    }

    public function test_any_other_error_with_one_member_skips_them_for_this_run_and_the_others_go_on(): void
    {
        $this->entry('Esports (example)', '2027-02-09 12:00:00');
        app()->bind(PublicationSearch::class, fn () => new class extends BasePublicationSearch
        {
            public function addedBetween(PublicationQuery $query, CarbonInterface $from, CarbonInterface $to, int $limit): Collection
            {
                if ($query->q === 'boom') {
                    throw new RuntimeException('secret message boom@example.test');
                }

                return parent::addedBetween($query, $from, $to, $limit);
            }

            protected function matchWords(Builder $builder, array $words): bool
            {
                $this->likeWords($builder, $words);

                return false;
            }
        });
        $broken = $this->member('broken@example.test');
        $brokenId = $this->search($broken, ['q' => 'boom'], checked: '2027-02-02 09:00:00');
        $good = $this->search($this->member('good@example.test'), checked: '2027-02-02 10:00:00');

        [, $out] = $this->runJob();

        $this->assertSame(['good@example.test'], $this->addressesSent());
        $this->assertSame('2027-02-02 09:00:00', $this->checked($brokenId), 'Their times stay: the next run tries again.');
        $this->assertSame(self::CUT_OFF, $this->checked($good));
        $this->assertSame("Saved-search e-mails: sent 1, nothing new 0, not addressable 0. Could not be handled: 1.\n", $out);
        $this->assertSame([['warning', 'A saved-search e-mail could not be handled; skipped for this run.', ['member' => $broken->id, 'error' => RuntimeException::class]]], $this->logged);
        $this->assertNull(SystemValue::time(SystemValue::DIGESTS_PAUSED_AT));
    }

    // Races

    public function test_two_runs_send_once(): void
    {
        $this->entry();
        $this->search($this->member());

        $this->runJob();
        $this->runJob();

        $this->assertCount(1, $this->transport->messages);
        $this->assertSame(1, DB::table('digest_stop_links')->count());
    }

    public function test_a_stop_between_choosing_and_sending_sends_nothing(): void
    {
        $this->entry();
        $user = $this->member();
        $id = $this->search($user);
        $start = $this->utc();
        $this->assertSame([$user->id], app(SearchDigest::class)->candidates($start, 200)->all());

        app(SavedSearches::class)->stopAll($user);

        $this->assertSame('none', app(SearchDigestSender::class)->sendTo($user->id, $start, SearchDigest::cutOff($start)));
        $this->assertSame([], $this->transport->messages);
        $this->assertSame(0, DB::table('digest_stop_links')->count());
        $this->assertNull($this->checked($id));
    }

    public function test_a_change_to_no_e_mail_between_choosing_and_sending_sends_nothing(): void
    {
        $this->entry();
        $user = $this->member();
        $id = $this->search($user);
        $start = $this->utc();

        app(SavedSearches::class)->setFrequency($user, $id, 'none');

        $this->assertSame('none', app(SearchDigestSender::class)->sendTo($user->id, $start, SearchDigest::cutOff($start)));
        $this->assertSame([], $this->transport->messages);
        $this->assertSame(0, DB::table('digest_stop_links')->count());
    }

    public function test_the_member_row_is_locked_first(): void
    {
        $this->entry();
        $user = $this->member();
        $this->search($user);
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        // A grammar that notes every table a query asks to lock "for update" (SQLite itself has no such clause, MySQL does).
        LockRecordingGrammar::$locked = [];
        $grammar = match (DB::getDriverName()) {
            'mariadb' => new LockRecordingMariaDbGrammar(DB::connection()),
            'mysql' => new LockRecordingMySqlGrammar(DB::connection()),
            default => new LockRecordingGrammar(DB::connection()),
        };
        DB::connection()->setQueryGrammar($grammar);

        app(SearchDigestSender::class)->sendTo($user->id, $this->utc(), SearchDigest::cutOff($this->utc()));

        $this->assertMatchesRegularExpression('/^select \* from ["`]users["`] where ["`]users["`]\.["`]id["`] = \?/', $queries[0]);
        $firstSearchQuery = collect($queries)->search(fn ($q) => str_contains($q, 'saved_searches'));
        $this->assertGreaterThan(0, $firstSearchQuery);
        $this->assertSame(['users', 'saved_searches'], LockRecordingGrammar::$locked, 'The member row, then the due searches, both locked.');
    }

    public function test_the_number_of_queries_per_member_is_bounded(): void
    {
        $this->entry();
        $user = $this->member();
        $this->search($user, ['q' => 'esports']);
        $this->search($user, ['q' => 'stress']);
        $count = 0;
        DB::listen(function () use (&$count) {
            $count++;
        });

        app(SearchDigestSender::class)->sendTo($user->id, $this->utc(), SearchDigest::cutOff($this->utc()));

        // Lock 1, roles 1, is one due 1, due searches 1, entries 1 per search, stop link 1, times 1, forget the keys 1.
        $this->assertSame(9, $count);
    }

    // What is never done

    public function test_nothing_is_queued_and_the_jobs_table_stays_empty(): void
    {
        Queue::fake();
        $this->entry();
        $this->search($this->member());

        $this->runJob();

        Queue::assertNothingPushed();
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertCount(1, $this->transport->messages);
    }

    public function test_no_address_token_or_search_word_in_any_log_line_the_output_or_system_values(): void
    {
        $this->entry('Zebrafish study (example)');
        $word = 'zebrafish';
        $good = $this->member('good@example.test');
        $this->search($good, ['q' => $word], checked: '2027-02-02 09:00:00');
        $bad = $this->member('gone@example.test');
        $this->search($bad, ['q' => $word], checked: '2027-02-02 10:00:00');
        $this->transport->failure = fn (string $to) => $to === 'gone@example.test' ? $this->answer(550, '5.1.1') : null;

        [, $out] = $this->runJob();
        $this->transport->failure = fn () => $this->answer(421);
        $this->search($this->member('later@example.test'), ['q' => $word], checked: '2027-02-02 11:00:00');
        $this->runJob();

        $token = substr(trim($this->transport->messages[0]['list_unsubscribe'], '<>'), -48);
        $everything = $out.json_encode($this->logged).json_encode(DB::table('system_values')->get()).json_encode(DB::table('digest_stop_links')->get());
        foreach (['@example.test', $word, $token] as $secret) {
            $this->assertStringNotContainsString($secret, $everything);
        }
        $this->assertNotEmpty($this->logged);
        // The searches table holds the word (it is the member's own row) but never the token.
        $this->assertStringNotContainsString($token, json_encode(DB::table('saved_searches')->get()));
    }

    public function test_an_exception_message_is_never_logged(): void
    {
        $this->entry('Esports (example)', '2027-02-09 12:00:00');
        $this->search($this->member('boom@example.test'));
        $this->transport->failure = fn () => new RuntimeException('boom boom@example.test secretword', 421);

        $this->runJob();

        $this->assertNotEmpty($this->logged);
        $this->assertStringNotContainsString('boom', json_encode($this->logged));
        $this->assertStringNotContainsString('secretword', json_encode($this->logged));
    }

    public function test_the_schedule_runs_every_minute_without_overlapping_for_ten_minutes(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn (Event $e) => str_contains((string) $e->command, 'ern:send-search-digests'));

        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(10, $event->expiresAt);
    }

    public function test_the_mail_is_a_new_object_for_every_member(): void
    {
        $this->entry();
        $this->search($this->member('one@example.test'));
        $this->search($this->member('two@example.test'));
        Mail::purge('smtp');

        $this->runJob();

        $this->assertSame([['one@example.test'], ['two@example.test']], array_map(fn ($m) => $m['recipients'], $this->transport->messages));
        $this->assertStringNotContainsString('one@example.test', $this->transport->messages[1]['text'].$this->transport->messages[1]['html']);
    }

    /** R1-86: the member most likely has the e-mail, so the times move on. Two in a row are about the server: then the run stops. */
    public function test_unconfirmed_e_mails_are_not_repeated_and_two_in_a_row_stop_the_run(): void
    {
        $this->entry('Esports (example)', '2027-02-09 12:00:00');
        $ids = [];
        foreach (['a', 'b', 'c'] as $i => $name) {
            $ids[] = $this->search($this->member($name.'@example.test'), checked: '2027-02-02 0'.($i + 1).':00:00');
        }
        $silent = true;
        $this->transport->failure = function () use (&$silent) {
            $e = new TransportException('Connection to "mail.example.test:465" timed out.');
            $e->appendDebug("> DATA\r\n< 354 go ahead\r\n> .\r\n");

            return $silent ? $e : null;
        };

        $this->runJob();
        $this->assertSame([self::CUT_OFF, self::CUT_OFF, '2027-02-02 03:00:00'], array_map($this->checked(...), $ids));
        $this->assertNotNull(SystemValue::time(SystemValue::DIGESTS_PAUSED_AT));

        $silent = false;
        $this->travel(10)->minutes();
        $this->runJob();
        $this->assertSame([], $this->addressesSent());
        $this->travel(6)->minutes();
        $this->runJob();
        $this->assertSame(['c@example.test'], $this->addressesSent());
        $this->assertNull(SystemValue::time(SystemValue::DIGESTS_PAUSED_AT));
    }

    public function test_the_warning_goes_when_nobody_waits_for_an_e_mail(): void
    {
        SystemValue::put(SystemValue::DIGESTS_PAUSED_AT, now()->subDay()->toIso8601String());

        $this->runJob();

        $this->assertNull(SystemValue::time(SystemValue::DIGESTS_PAUSED_AT));
    }
}

/** Notes the tables a query locks "for update" and leaves the clause out, so that SQLite can run it. */
final class LockRecordingGrammar extends SQLiteGrammar
{
    /** @var list<string> */
    public static array $locked = [];

    protected function compileLock(QueryBuilder $query, $value)
    {
        if ($value === true) {
            self::$locked[] = (string) $query->from;
        }

        return '';
    }
}

/** The same for MySQL and MariaDB (the test runs there too). The tables are kept in the one list the test reads. */
final class LockRecordingMySqlGrammar extends MySqlGrammar
{
    protected function compileLock(QueryBuilder $query, $value)
    {
        if ($value === true) {
            LockRecordingGrammar::$locked[] = (string) $query->from;
        }

        return '';
    }
}

final class LockRecordingMariaDbGrammar extends MariaDbGrammar
{
    protected function compileLock(QueryBuilder $query, $value)
    {
        if ($value === true) {
            LockRecordingGrammar::$locked[] = (string) $query->from;
        }

        return '';
    }
}
