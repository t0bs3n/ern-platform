<?php

namespace App\Database;

use App\Enums\Role;
use App\Mail\SavedSearchDigest;
use App\Members\MailingSender;
use App\Members\SmtpAnswer;
use App\Models\MemberMailing;
use App\Models\SubmissionDecision;
use App\Models\SystemValue;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Sleep;
use Symfony\Component\Mime\Exception\ExceptionInterface as MimeException;
use Throwable;

/**
 * The only place that sends the saved-search e-mail (R6-08). One run of the every-minute job looks at the members with a due search,
 * the one waiting longest first, and sends at most one e-mail each, one member at a time, a new e-mail object for each. Never queued.
 *
 * Every member is one transaction: the member row is locked first (the same order as setFrequency(), remove() and stopAll(), so a stop
 * and a run never cross), the member and the due searches are read again under the lock, the new entries are looked up, then the stop
 * link is made, the times are moved and the e-mail is sent, last. A failed e-mail throws out of the transaction and rolls the stop
 * link and the times back. Two runs never send twice: the second finds nothing due. Only a process killed between "sent" and "commit"
 * makes a member get the e-mail twice (on purpose: losing entries silently would be worse).
 *
 * The job waits while an e-mail to all members or a decision is going out, so the three senders never add up against the mailbox limit.
 * Nothing about a search (words, label) is ever logged, printed or stored outside the e-mail itself.
 */
final class SearchDigestSender
{
    /**
     * After this many runs in a row in which the mail server refused the e-mail of the same member for good (550 to 554), that member is
     * skipped for this round. Never two members in a row (R6-22): an answer to everybody is about us, not about them.
     */
    public const REFUSALS = 3;

    /** While one member after the other is refused, so many minutes lie between two tries (R6-22). */
    public const RETRY_MINUTES = 15;

    /** Everything that is remembered about refusals. A sent e-mail and a restore forget all of it. */
    public const REFUSAL_VALUES = [SystemValue::DIGESTS_PAUSED_AT, SystemValue::DIGESTS_REFUSED_USER, SystemValue::DIGESTS_REFUSED_RUNS, SystemValue::DIGESTS_LAST_SKIPPED, SystemValue::DIGESTS_TRIED_AT];

    public function __construct(private readonly SearchDigest $digest) {}

    /** The job waits while an e-mail to all members or a decision that was marked is going out. */
    public static function mustWait(): bool
    {
        return MemberMailing::query()->whereIn('status', MemberMailing::ACTIVE)->exists()
            || SubmissionDecision::query()->whereNotNull('send_requested_at')->whereNull('sent_at')->exists();
    }

    /** @return array{state: 'off'|'busy'|'waiting'|'ran', sent: int, quiet: int, unusable: int, errors: int, stopped: bool} Counts for this run only. */
    public function run(): array
    {
        $result = ['state' => 'ran', 'sent' => 0, 'quiet' => 0, 'unusable' => 0, 'errors' => 0, 'stopped' => false];
        if (! MailingSender::enabled()) {
            return ['state' => 'off'] + $result;
        }
        if (self::mustWait()) {
            return ['state' => 'busy'] + $result;
        }

        $start = CarbonImmutable::now('UTC');
        $until = SearchDigest::cutOff($start);
        $batch = max(1, min(20, (int) config('ern.digests.batch', 20)));
        $pauseMs = max(200, (int) config('ern.digests.pause_ms', 1000));
        $budget = max(1, (int) config('ern.digests.max_seconds', 30));
        $limit = max(1, (int) config('ern.digests.max_members', 200));
        $began = now()->getTimestamp();

        $candidates = $this->digest->candidates($start, $limit)->values();
        if ($candidates->isEmpty()) {
            // Nobody waits for an e-mail, so the overview has nothing to warn about (R1-86).
            SystemValue::forget(SystemValue::DIGESTS_PAUSED_AT);
        }
        if (self::isDoubtful()) {
            // Perhaps a block of all our e-mails: few tries, each with the next member, so that nobody stands in the way of the others.
            if (SystemValue::time(SystemValue::DIGESTS_TRIED_AT)?->gt($start->subMinutes(self::RETRY_MINUTES))) {
                return ['state' => 'waiting'] + $result;
            }
            $last = $candidates->search((int) SystemValue::query()->find(SystemValue::DIGESTS_REFUSED_USER)?->value, true);
            $candidates = $last === false ? $candidates : $candidates->slice($last + 1)->concat($candidates->take($last + 1))->values();
        }
        $attempts = 0;
        foreach ($candidates as $position => $userId) {
            // An attempt is an e-mail handed to the mail server, whether it was taken or refused: never more than `batch` of them.
            if ($attempts >= $batch || now()->getTimestamp() - $began >= $budget) {
                break;
            }

            $attempted = false;
            try {
                $outcome = $this->sendTo($userId, $start, $until);
                if ($outcome === 'sent') {
                    $result['sent']++;
                    $attempted = true;
                } elseif ($outcome === 'unconfirmed') {
                    $result['sent']++;
                    $attempted = true;
                    if (self::isDoubtful()) {
                        // Two in a row are about the server: the next try is a quarter of an hour later (R1-86).
                        SystemValue::put(SystemValue::DIGESTS_REFUSED_USER, (string) $userId);
                        SystemValue::put(SystemValue::DIGESTS_TRIED_AT, CarbonImmutable::now('UTC')->toIso8601String());
                        if (SystemValue::time(SystemValue::DIGESTS_PAUSED_AT) === null) {
                            SystemValue::put(SystemValue::DIGESTS_PAUSED_AT, CarbonImmutable::now('UTC')->toIso8601String());
                        }
                        $result['stopped'] = true;
                        break;
                    }
                    SystemValue::put(SystemValue::DIGESTS_LAST_SKIPPED, (string) $userId);
                } elseif ($outcome === 'quiet') {
                    $result['quiet']++;
                }
            } catch (DigestSendFailed $failed) {
                $next = $this->handleFailure($userId, $failed, $start, $until);
                if ($next === 'stop') {
                    $result['stopped'] = true;
                    break;
                }
                $result['unusable']++;
                $attempted = true;
            } catch (Throwable $e) {
                // Anything else that goes wrong with one member (a bug, a broken row): their transaction has rolled back. Class only, never the
                // message. The run goes on past them, so the oldest member never blocks the others for ever.
                Log::warning('A saved-search e-mail could not be handled; skipped for this run.', ['member' => $userId, 'error' => $e::class]);
                $result['errors']++;
                $attempted = true;
            }

            if ($attempted) {
                $attempts++;
                if ($attempts < $batch && $position < $candidates->count() - 1) {
                    Sleep::for($pauseMs)->milliseconds();
                }
            }
        }

        return $result;
    }

    /** A member was skipped because of refusals and no e-mail went out since. */
    private static function isDoubtful(): bool
    {
        return SystemValue::query()->find(SystemValue::DIGESTS_LAST_SKIPPED) !== null;
    }

    /**
     * One member, one transaction.
     *
     * @return 'sent'|'unconfirmed'|'quiet'|'none'|'skip' unconfirmed: the mail server had the whole e-mail and did not answer; skip: the member may not get it any more; none: nothing is due any more; quiet: nothing new
     *
     * @throws DigestSendFailed
     */
    public function sendTo(int $userId, CarbonImmutable $start, CarbonImmutable $until): string
    {
        return DB::transaction(function () use ($userId, $start, $until) {
            $user = User::query()->whereKey($userId)->lockForUpdate()->first();
            if ($user === null) {
                return 'skip';
            }
            $user->load('roles');
            if (! $user->isApproved() || $user->membership_ended_at !== null || $user->membership_end_requested_at !== null || ! $user->hasRole(Role::Member)) {
                return 'skip';
            }

            $searches = $this->digest->dueTogether($user->id, $start)->orderBy('id')->lockForUpdate()->get();
            if ($searches->isEmpty()) {
                return 'none';
            }

            $sections = [];
            $found = [];
            $base = rtrim((string) config('app.url'), '/');
            foreach ($searches as $search) {
                $new = $this->digest->newFor($search, $until);
                if ($new['ids'] === []) {
                    continue;
                }
                $found = array_merge($found, $new['ids']);
                $params = $search->toQuery()->toParams();
                $sections[] = [
                    'label' => $search->toQuery()->label(),
                    'searchUrl' => $base.'/database'.($params === [] ? '' : '?'.http_build_query($params)),
                    'entries' => $new['entries']->map(fn ($entry) => [
                        'title' => (string) $entry->title,
                        'url' => $base.'/database/'.$entry->slug,
                        'authors' => (string) $entry->authors,
                        'year' => $entry->year,
                        'type' => $entry->typeLabel(),
                    ])->all(),
                    'more' => count($new['ids']) - $new['entries']->count(),
                ];
            }

            $ids = $searches->pluck('id')->all();
            if ($sections === []) {
                DB::table('saved_searches')->whereIn('id', $ids)->update(['digest_checked_at' => $until]);

                return 'quiet';
            }

            $address = trim((string) $user->email);
            if ($address === '') {
                throw new DigestSendFailed('EmptyAddress', 0, true);
            }

            $token = DigestStopLink::issue($user);
            DB::table('saved_searches')->whereIn('id', $ids)->update(['digest_checked_at' => $until]);
            // A new e-mail object for every member, built outside the try: a mistake in it is a bug, not a mail server problem.
            $mail = new SavedSearchDigest(count(array_unique($found)), $sections, DigestStopLink::url($token), $base.'/saved');

            try {
                // One recipient: the bare address, no name, no Cc, no Bcc. Sent at once, never queued.
                Mail::to($address)->send($mail);
            } catch (Throwable $e) {
                if (SmtpAnswer::handedOver($e)) {
                    // Most likely sent: the times move on, so that the member does not get it again every minute (R1-86).
                    Log::warning('The mail server did not confirm a saved-search e-mail.', ['member' => $user->id, 'error' => $e::class]);

                    return 'unconfirmed';
                }
                // Never the message and never rethrown as it is (an answer of the mail server can hold the address): the class and the code only.
                throw new DigestSendFailed($e::class, SmtpAnswer::code($e), $e instanceof MimeException || SmtpAnswer::refusesRecipient($e), SmtpAnswer::refusesForGood($e));
            }

            SystemValue::forget(...self::REFUSAL_VALUES);

            return 'sent';
        });
    }

    /**
     * What a failed e-mail means for the run (outside the member's transaction, which has rolled back).
     *
     * @return 'skipped'|'stop' skipped: this member's times moved on; stop: the run stops, paused
     */
    private function handleFailure(int $userId, DigestSendFailed $failed, CarbonImmutable $start, CarbonImmutable $until): string
    {
        if ($failed->unusable) {
            $this->moveOn($userId, $start, $until);
            Log::warning('A saved-search e-mail could not be addressed.', ['member' => $userId, 'error' => $failed->errorClass, 'code' => $failed->smtpCode]);

            return 'skipped';
        }

        // The count belongs to one member and only a refusal for good counts: a sign-in error at our own mailbox (530, 535), a connection
        // problem or a 4xx answer never does.
        if (self::isDoubtful()) {
            // The member before was skipped too, and nothing was sent since. Nobody loses anything: this member waits, and the next
            // try, a quarter of an hour later, is with the one after. The first e-mail that goes out ends this.
            SystemValue::forget(SystemValue::DIGESTS_REFUSED_RUNS);
            SystemValue::put(SystemValue::DIGESTS_REFUSED_USER, (string) $userId);
            SystemValue::put(SystemValue::DIGESTS_TRIED_AT, CarbonImmutable::now('UTC')->toIso8601String());
        } elseif ($failed->forGood) {
            $same = (int) SystemValue::query()->find(SystemValue::DIGESTS_REFUSED_USER)?->value === $userId;
            $runs = ($same ? (int) SystemValue::query()->find(SystemValue::DIGESTS_REFUSED_RUNS)?->value : 0) + 1;
            if ($runs >= self::REFUSALS) {
                $this->moveOn($userId, $start, $until);
                SystemValue::forget(SystemValue::DIGESTS_REFUSED_USER, SystemValue::DIGESTS_REFUSED_RUNS);
                SystemValue::put(SystemValue::DIGESTS_LAST_SKIPPED, (string) $userId);
                Log::warning('A saved-search e-mail was refused three times; skipped.', ['member' => $userId, 'error' => $failed->errorClass, 'code' => $failed->smtpCode]);

                return 'skipped';
            }
            SystemValue::put(SystemValue::DIGESTS_REFUSED_USER, (string) $userId);
            SystemValue::put(SystemValue::DIGESTS_REFUSED_RUNS, (string) $runs);
        }

        Log::warning('Saved-search e-mails could not be sent. Sending paused.', ['member' => $userId, 'error' => $failed->errorClass, 'code' => $failed->smtpCode]);
        if (SystemValue::time(SystemValue::DIGESTS_PAUSED_AT) === null) {
            SystemValue::put(SystemValue::DIGESTS_PAUSED_AT, CarbonImmutable::now('UTC')->toIso8601String());
        }

        return 'stop';
    }

    /** The times of the member's due searches move to the cut-off, without an e-mail and without a stop link. Member row first. */
    private function moveOn(int $userId, CarbonImmutable $start, CarbonImmutable $until): void
    {
        DB::transaction(function () use ($userId, $start, $until) {
            User::query()->whereKey($userId)->lockForUpdate()->first();
            $ids = $this->digest->dueTogether($userId, $start)->lockForUpdate()->pluck('id')->all();
            DB::table('saved_searches')->whereIn('id', $ids)->update(['digest_checked_at' => $until]);
        });
    }
}
