<?php

namespace App\Console\Commands;

use App\Console\Concerns\RunsOnLiveOnly;
use App\Mail\MemberInvitation;
use App\Models\MemberAdminLog;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Sleep;
use Symfony\Component\Mime\Exception\ExceptionInterface as MimeException;
use Throwable;

/**
 * Sends the invitation e-mails to the imported members, a batch at a time (R1-19). The hosting's mailbox has a
 * limit per hour, so a run sends a few, waits a moment after each and stops at the first refusal. Running it
 * again continues with the members who have no invitation yet. The output holds counts only.
 */
#[Signature('ern:invite-members {--batch=50 : How many invitations this run sends} {--dry-run : Count only, send nothing}')]
#[Description('Send the invitation e-mail to a batch of imported members who have not had one')]
class InviteMembers extends Command
{
    use RunsOnLiveOnly;

    public function handle(): int
    {
        if ($this->refusesOutsideLive()) {
            return self::FAILURE;
        }
        try {
            return $this->invite();
        } catch (Throwable $e) {
            // The output is a public log on GitHub, and a database error names the server, the user and the database (R1-83).
            rescue(fn () => Log::error('The invitations stopped.', ['error' => $e::class]), report: false);
            $this->error('The invitations stopped, probably because the database did not answer. Look in the member list who has an invitation, then run again.');

            return self::FAILURE;
        }
    }

    private function invite(): int
    {
        // The pause and the batch sizes are made for the hosting's mail server. Any other mailer would
        // swallow the invitations (log) or send them somewhere else.
        if (config('mail.default') !== 'smtp') {
            $this->error('MAIL_MAILER in shared/.env is not smtp. Nothing was sent.');

            return self::FAILURE;
        }

        $max = (int) config('ern.invitation_batch_max', 100);
        $batch = (string) $this->option('batch');
        if (! ctype_digit($batch) || (int) $batch < 1 || (int) $batch > $max) {
            $this->error('The batch size must be a whole number from 1 to '.$max.'. Nothing was sent.');

            return self::FAILURE;
        }
        $batch = (int) $batch;

        $waiting = $this->waiting()->count();

        if ($this->option('dry-run')) {
            $this->line('Trial run: would send '.min($batch, $waiting).' invitations now. Waiting in all: '.$waiting.'.');

            return self::SUCCESS;
        }

        // One run at a time (R1-79). After a lost connection the old run may still be working on the server. The longest run (100
        // invitations) is shorter than the lock, which ends by itself if a run was killed.
        $lock = Cache::lock('invite-members', 900);
        if (! $lock->get()) {
            $this->error('Another run is still sending invitations. Nothing was sent. Wait 15 minutes, then run again.');

            return self::FAILURE;
        }
        try {
            return $this->sendBatch($batch, $waiting);
        } finally {
            $lock->release();
        }
    }

    private function sendBatch(int $batch, int $waiting): int
    {
        $sent = 0;
        $unaddressed = 0;
        foreach ($this->waiting()->orderBy('id')->pluck('id') as $id) {
            if ($sent >= $batch) {
                break;
            }
            // Asked again before each e-mail: the member may have set a password, or another run may have sent it.
            $member = $this->waiting()->whereKey($id)->first();
            if ($member === null) {
                continue;
            }
            try {
                Mail::to($member->email)->send(new MemberInvitation($member));
            } catch (MimeException $e) {
                // This one address cannot be used. It must not block the others: skip it, id and class only.
                Log::warning('An invitation could not be addressed.', ['member' => $member->id, 'error' => $e::class]);
                $unaddressed++;

                continue;
            } catch (Throwable $e) {
                // Most likely the mailbox limit. Stop here: the rest waits for the next run. No address in the log.
                Log::warning('An invitation could not be sent.', ['member' => $member->id, 'error' => $e::class]);
                $this->logRun($sent);
                $this->error('Sent '.$sent.' invitations. The mail server refused the next one, so nothing more was sent. Wait, then run again. Still waiting: '.max(0, $this->waiting()->count() - $unaddressed).'.'.$this->unaddressed($unaddressed));

                return self::FAILURE;
            }

            $member->forceFill(['invited_at' => now()])->saveQuietly();
            $sent++;
            Sleep::for((int) config('ern.invitation_pause_ms', 2000))->milliseconds();
        }

        $this->logRun($sent);
        // Counted again: somebody may have set a password during the run.
        $left = max(0, $this->waiting()->count() - $unaddressed);
        $text = $left > 0 ? 'Sent '.$sent.' invitations. Still waiting: '.$left.'.'
            : ($unaddressed > 0 ? 'Sent '.$sent.' invitations. No more can be sent.' : ($sent > 0 ? 'Sent '.$sent.' invitations. ' : '').'Every imported member has an invitation now.');
        $this->info($text.$this->unaddressed($unaddressed));

        return self::SUCCESS;
    }

    private function unaddressed(int $count): string
    {
        return $count > 0 ? ' '.$count.' could not be addressed (see the log, member ids only) and stay without an invitation.' : '';
    }

    /**
     * Imported, not invited, no password yet (someone who used "Forgot your password?" needs no invitation),
     * approved and not ended.
     *
     * @return Builder<User>
     */
    private function waiting(): Builder
    {
        return User::whereNotNull('imported_at')->whereNull('invited_at')->whereNull('password')
            ->whereNotNull('approved_at')->whereNull('membership_ended_at');
    }

    private function logRun(int $sent): void
    {
        if ($sent > 0) {
            MemberAdminLog::write(MemberAdminLog::INVITATIONS_SENT, null, null, null, 'rows:'.$sent);
        }
    }
}
