<?php

namespace App\Members;

use App\Mail\AssemblyInvitation;
use App\Mail\MemberMailingMail;
use App\Models\Assembly;
use App\Models\MemberAdminLog;
use App\Models\MemberMailing;
use App\Models\MemberMailingFailure;
use App\Models\User;
use App\Rules\SendableAddress;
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
 *
 * R8-08: an invitation (kind `invitation`) goes first, before an ordinary e-mail that is going out (which then waits and
 * is not touched), so that the 14 days of statutes § 13 (4) are not eaten by a long queue. A member with the switch
 * "invitations by post" gets no e-mail: they are recorded (reason `by_post`) and counted, so the board can invite them
 * by letter. The switch is read at the moment of the member's turn.
 */
final class MailingSender
{
    /** After this many runs in a row in which the server refused the address of the same member (bad mailbox), the member is listed and skipped. */
    public const PERMANENT_REFUSALS = 3;

    /** While the mail server confirms nothing, so many minutes lie between two tries, each with the next member (R1-86). */
    public const UNCONFIRMED_WAIT_MINUTES = 60;

    /** Said wherever something would be sent while `enabled()` is false. */
    public const OFF_MESSAGE = 'Sending is switched off: the mail settings are not complete.';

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

        $id = MemberMailing::query()->whereIn('status', MemberMailing::ACTIVE)
            ->orderByRaw("case when kind = 'invitation' then 0 else 1 end")->orderBy('started_at')->orderBy('id')->value('id');
        if ($id === null) {
            return $result;
        }
        $result['mailing'] = (int) $id;
        if (MemberMailing::query()->whereKey($id)->where('status', MemberMailing::PAUSED)->where('pause_reason', MemberMailing::PAUSE_UNCONFIRMED)
            ->where('updated_at', '>', now()->subMinutes(self::UNCONFIRMED_WAIT_MINUTES))->exists()) {
            return $result;
        }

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
            } elseif ($outcome === 'by_post') {
                // No e-mail, so no pause: the next member is handled in the next step of this run.
                continue;
            } else {
                // finished, paused or no longer active: this run is over.
                break;
            }
        }

        return $result;
    }

    /** @return 'sent'|'skipped'|'by_post'|'paused'|'finished'|'stop' */
    private function sendOne(int $id): string
    {
        $mailing = MemberMailing::query()->lockForUpdate()->find($id);
        if ($mailing === null || ! $mailing->isActive()) {
            return 'stop';
        }

        // An invitation of an assembly that is gone, canceled or past its invitation stage sends nothing more.
        $assembly = null;
        if ($mailing->isInvitation()) {
            $assembly = $mailing->assembly_id === null ? null : Assembly::query()->find($mailing->assembly_id);
            if ($assembly === null || ! in_array($assembly->status, [Assembly::INVITED, Assembly::OPEN], true)) {
                $mailing->forceFill(MemberMailing::stopValues())->save();

                return 'stop';
            }
        }

        $member = (new MailingRecipients)->query()->where('id', '>', $mailing->cursor_user_id)->orderBy('id')->first();
        if ($member === null) {
            $mailing->forceFill(['status' => MemberMailing::SENT, 'finished_at' => now(), 'pause_reason' => null, 'paused_at' => null, 'refused_runs' => 0, 'refused_user_id' => null])->save();
            if ($mailing->isInvitation()) {
                MemberAdminLog::write(MemberAdminLog::INVITATION_SENT, $mailing->sent_by, null, null, 'mailing:'.$mailing->id.' sent:'.$mailing->sent_count.' post:'.$mailing->by_post_count);
            } else {
                MemberAdminLog::write(MemberAdminLog::MAILING_SENT, $mailing->sent_by, null, null, 'mailing:'.$mailing->id.' sent:'.$mailing->sent_count);
            }

            return 'finished';
        }

        // The switch "invitations by post" is read now, at this member's turn: no e-mail, a record, a count.
        if ($mailing->isInvitation() && $member->invite_by_post) {
            MemberMailingFailure::query()->insertOrIgnore(['mailing_id' => $mailing->id, 'user_id' => $member->id, 'reason' => MemberMailingFailure::BY_POST]);
            $mailing->forceFill(['by_post_count' => $mailing->by_post_count + 1, 'cursor_user_id' => $member->id, 'status' => MemberMailing::SENDING])->save();

            return 'by_post';
        }

        // An address that no mail server takes (R1-83): found out here, so that the answer of the server does not matter. Forms and
        // imports refuse it now, but an older one or one from a backup can still be there.
        if (! SendableAddress::accepts((string) $member->email)) {
            $this->listAsFailed($mailing, $member);
            Log::warning('An e-mail to all members could not be addressed.', ['mailing' => $mailing->id, 'member' => $member->id]);

            return 'skipped';
        }

        // A new e-mail object for every member, built outside the try: a wrong kind is a bug, not a mail server problem.
        $mail = $this->mailFor($mailing, $assembly);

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
            $code = SmtpAnswer::code($e);
            if (SmtpAnswer::handedOver($e)) {
                // Most likely sent. The member is listed, so that somebody can ask, and does not get it again every minute (R1-86).
                // Two in a row are about the server, not about the member: then sending pauses, or everybody would be listed within minutes.
                $again = $this->lastWasListed($mailing);
                $this->listAsFailed($mailing, $member);
                if ($again) {
                    Log::warning('An e-mail to all members: the mail server confirms nothing. Sending paused.', ['mailing' => $mailing->id, 'member' => $member->id, 'error' => $e::class]);
                    $mailing->forceFill(['status' => MemberMailing::PAUSED, 'pause_reason' => MemberMailing::PAUSE_UNCONFIRMED, 'paused_at' => $mailing->paused_at ?? now()])->save();

                    return 'paused';
                }
                Log::warning('An e-mail to all members: the mail server did not confirm one e-mail; sending goes on.', ['mailing' => $mailing->id, 'member' => $member->id, 'error' => $e::class]);

                return 'skipped';
            }
            $refused = SmtpAnswer::refusesForGood($e);

            // The count belongs to one member: another member than the one counted starts at one again.
            $runs = 0;
            if ($refused) {
                $runs = min(self::PERMANENT_REFUSALS, ((int) $mailing->refused_user_id === (int) $member->id ? $mailing->refused_runs : 0) + 1);
                // An answer that does not say "this address" can also be a block of our own e-mails. Then the next member gets it
                // too, and listing one after the other would quietly leave everybody out: so never two in a row (R8-39).
                if ($runs >= self::PERMANENT_REFUSALS && (SmtpAnswer::refusesRecipient($e) || ! $this->lastWasListed($mailing))) {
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
                'refused_user_id' => $refused ? $member->id : null,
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

    /** True when the member handled just before was listed as "could not be sent". Members who got no e-mail at this mailing do not count. */
    private function lastWasListed(MemberMailing $mailing): bool
    {
        $noEMail = MemberMailingFailure::query()->where('mailing_id', $mailing->id)->whereIn('reason', [MemberMailingFailure::BY_POST, MemberMailingFailure::MISSED])->select('user_id');
        $listed = MemberMailingFailure::query()->where('mailing_id', $mailing->id)->where('reason', MemberMailingFailure::UNUSABLE)->max('user_id');

        return $listed !== null && ! (new MailingRecipients)->query()->where('id', '>', $listed)->where('id', '<=', $mailing->cursor_user_id)->whereNotIn('id', $noEMail)->exists();
    }

    /** The member is listed as "could not be sent" and sending goes on after them. */
    private function listAsFailed(MemberMailing $mailing, User $member): void
    {
        MemberMailingFailure::query()->insertOrIgnore(['mailing_id' => $mailing->id, 'user_id' => $member->id, 'reason' => MemberMailingFailure::UNUSABLE]);
        $mailing->forceFill(['failed_count' => $mailing->failed_count + 1, 'cursor_user_id' => $member->id, 'refused_runs' => 0, 'refused_user_id' => null])->save();
    }

    private function mailFor(MemberMailing $mailing, ?Assembly $assembly): Mailable
    {
        return match ($mailing->kind) {
            MemberMailing::KIND_GENERAL => new MemberMailingMail($mailing->subject, $mailing->body),
            MemberMailing::KIND_INVITATION => $assembly === null
                ? throw new LogicException('An invitation needs its assembly.')
                : new AssemblyInvitation($mailing->subject, $mailing->body, $assembly),
            default => throw new LogicException('Unknown kind of e-mail to all members.'),
        };
    }
}
