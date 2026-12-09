<?php

namespace App\Members;

use App\Mail\MemberMailingMail;
use App\Models\MemberAdminLog;
use App\Models\MemberMailing;
use App\Models\MemberMailingFailure;
use App\Models\User;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Sleep;
use LogicException;
use Symfony\Component\Mime\Exception\ExceptionInterface as MimeException;
use Throwable;

/**
 * The only place that sends an e-mail to all members (R8-06). One run (the every-minute job) works on the oldest
 * active mailing and sends a batch: one e-mail per member, one member at a time, a new e-mail object for each
 * (a reused object would collect the addresses of everybody before). Never queued, never an address in a log.
 *
 * Two runs never send twice: every e-mail is sent inside a transaction that holds the row lock of the mailing and
 * reads the cursor fresh, and the cursor moves in the same commit as the count. Only a process killed between
 * "sent" and "commit" makes one member get the e-mail twice on the next run (never more than one person). That
 * side was chosen on purpose: losing a member silently would be worse.
 */
final class MailingSender
{
    /** After this many runs in a row in which the server refused the address of the same member (bad mailbox), the member is listed and skipped. */
    public const PERMANENT_REFUSALS = 3;

    /** Sending is switched on only with the real mailer and a from address. */
    public static function enabled(): bool
    {
        return config('mail.default') === 'smtp' && filled(config('mail.from.address'));
    }

    /** @return array{mailing: ?int, sent: int, failed: int} Counts for this run only. */
    public function run(): array
    {
        $result = ['mailing' => null, 'sent' => 0, 'failed' => 0];
        if (! self::enabled()) {
            return $result;
        }

        $id = MemberMailing::query()->whereIn('status', MemberMailing::ACTIVE)->orderBy('started_at')->orderBy('id')->value('id');
        if ($id === null) {
            return $result;
        }
        $result['mailing'] = (int) $id;

        $batch = max(1, min(60, (int) config('ern.mailing.batch', 40)));
        $pauseMs = max(200, (int) config('ern.mailing.pause_ms', 1000));
        $budget = max(1, (int) config('ern.mailing.max_seconds', 50));
        $began = now()->getTimestamp();

        for ($i = 0; $i < $batch; $i++) {
            if ($i > 0 && now()->getTimestamp() - $began >= $budget) {
                break;
            }

            $outcome = DB::transaction(fn () => $this->sendOne((int) $id));

            if ($outcome === 'sent') {
                $result['sent']++;
                if ($i < $batch - 1) {
                    Sleep::for($pauseMs)->milliseconds();
                }
            } elseif ($outcome === 'skipped') {
                $result['failed']++;
            } else {
                // finished, paused or no longer active: this run is over.
                break;
            }
        }

        return $result;
    }

    /** @return 'sent'|'skipped'|'paused'|'finished'|'stop' */
    private function sendOne(int $id): string
    {
        $mailing = MemberMailing::query()->lockForUpdate()->find($id);
        if ($mailing === null || ! $mailing->isActive()) {
            return 'stop';
        }

        $member = (new MailingRecipients)->query()->where('id', '>', $mailing->cursor_user_id)->orderBy('id')->first();
        if ($member === null) {
            $mailing->forceFill(['status' => MemberMailing::SENT, 'finished_at' => now(), 'pause_reason' => null, 'paused_at' => null, 'refused_runs' => 0, 'refused_user_id' => null])->save();
            MemberAdminLog::write(MemberAdminLog::MAILING_SENT, $mailing->sent_by, null, null, 'mailing:'.$mailing->id.' sent:'.$mailing->sent_count);

            return 'finished';
        }

        // A new e-mail object for every member, built outside the try: a wrong kind is a bug, not a mail server problem.
        $mail = $this->mailFor($mailing);

        try {
            // One recipient: the bare address, no name, no Cc, no Bcc. Sent at once, never queued.
            Mail::to($member->email)->send($mail);
        } catch (MimeException $e) {
            // This one address cannot be used. It must not block the others.
            $this->listAsFailed($mailing, $member);
            Log::warning('An e-mail to all members could not be addressed.', ['mailing' => $mailing->id, 'member' => $member->id, 'error' => $e::class]);

            return 'skipped';
        } catch (Throwable $e) {
            // Never the message (an answer of the mail server can hold the address), never rethrown: the class and the numeric code only.
            // The message is read only to classify the answer (the enhanced status code), never stored or logged.
            $code = $this->serverCode($e);
            $refusedMember = $this->refusesThisRecipient($e);

            // The count belongs to one member: another member than the one counted starts at one again.
            $runs = 0;
            if ($refusedMember) {
                $runs = ((int) $mailing->refused_user_id === (int) $member->id ? $mailing->refused_runs : 0) + 1;
                if ($runs >= self::PERMANENT_REFUSALS) {
                    $this->listAsFailed($mailing, $member);
                    Log::warning('An e-mail to all members: a member is listed as could not be sent; sending goes on.', ['mailing' => $mailing->id, 'member' => $member->id, 'code' => $code]);

                    return 'skipped';
                }
            }

            Log::warning('An e-mail to all members could not be sent. Sending paused.', ['mailing' => $mailing->id, 'member' => $member->id, 'error' => $e::class, 'code' => $code]);

            $mailing->forceFill([
                'status' => MemberMailing::PAUSED,
                'pause_reason' => MemberMailing::PAUSE_MAIL_SERVER,
                'paused_at' => $mailing->paused_at ?? now(),
                'refused_runs' => $runs,
                'refused_user_id' => $refusedMember ? $member->id : null,
            ])->save();

            return 'paused';
        }

        $mailing->forceFill([
            'sent_count' => $mailing->sent_count + 1,
            'cursor_user_id' => $member->id,
            'status' => MemberMailing::SENDING,
            'pause_reason' => null,
            'paused_at' => null,
            'refused_runs' => 0,
            'refused_user_id' => null,
        ])->save();

        return 'sent';
    }

    /** The member is listed as "could not be sent" and sending goes on after them. */
    private function listAsFailed(MemberMailing $mailing, User $member): void
    {
        MemberMailingFailure::query()->insertOrIgnore(['mailing_id' => $mailing->id, 'user_id' => $member->id]);
        $mailing->forceFill(['failed_count' => $mailing->failed_count + 1, 'cursor_user_id' => $member->id, 'refused_runs' => 0, 'refused_user_id' => null])->save();
    }

    /** The answer code of the mail server (0 for a broken connection or anything else). */
    private function serverCode(Throwable $e): int
    {
        for ($next = $e; $next !== null; $next = $next->getPrevious()) {
            $code = $next->getCode();
            if (is_int($code) && $code >= 100 && $code <= 599) {
                return $code;
            }
        }

        return 0;
    }

    /**
     * True only when the server refused this recipient's address: SMTP 550, 551 or 553 together with an enhanced status
     * code 5.1.x (bad mailbox or address). Every other answer (policy, 5.7.x, 552, 554, sender rejection, a block of the
     * hosting, a connection error) is not about this member. The message is read here for the classification only.
     */
    private function refusesThisRecipient(Throwable $e): bool
    {
        for ($next = $e; $next !== null; $next = $next->getPrevious()) {
            $code = $next->getCode();
            if (is_int($code) && in_array($code, [550, 551, 553], true) && preg_match('/(?<![\d.])5\.1\.\d{1,3}(?![\d.])/', $next->getMessage()) === 1) {
                return true;
            }
        }

        return false;
    }

    private function mailFor(MemberMailing $mailing): Mailable
    {
        return match ($mailing->kind) {
            MemberMailing::KIND_GENERAL => new MemberMailingMail($mailing->subject, $mailing->body),
            default => throw new LogicException('Unknown kind of e-mail to all members.'),
        };
    }
}
