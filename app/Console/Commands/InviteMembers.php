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
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Sleep;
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

        $sent = 0;
        foreach ($this->waiting()->orderBy('id')->limit($batch)->get() as $member) {
            try {
                Mail::to($member->email)->send(new MemberInvitation($member));
            } catch (Throwable $e) {
                // Most likely the mailbox limit. Stop here: the rest waits for the next run. No address in the log.
                Log::warning('An invitation could not be sent.', ['member' => $member->id, 'error' => $e::class]);
                $this->logRun($sent);
                $this->error('Sent '.$sent.' invitations. The mail server refused the next one, so nothing more was sent. Wait, then run again. Still waiting: '.($waiting - $sent).'.');

                return self::FAILURE;
            }

            $member->forceFill(['invited_at' => now()])->saveQuietly();
            $sent++;
            Sleep::for((int) config('ern.invitation_pause_ms', 2000))->milliseconds();
        }

        $this->logRun($sent);
        $left = $waiting - $sent;
        $this->info($left > 0 ? 'Sent '.$sent.' invitations. Still waiting: '.$left.'.' : ($sent > 0 ? 'Sent '.$sent.' invitations. ' : '').'Every imported member has an invitation now.');

        return self::SUCCESS;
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
