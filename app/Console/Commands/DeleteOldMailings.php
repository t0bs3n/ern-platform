<?php

namespace App\Console\Commands;

use App\Models\MemberMailing;
use App\Models\MemberMailingFailure;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Keeping periods of the e-mails to all members (R8-06, docs/DATA_MODEL.md): an ordinary e-mail goes 2 years after it
 * finished (after it was written, if it never started), the list of members it could not reach 90 days after it
 * finished. A mailing that is going out is never touched. Invitations (kind `invitation`) are left to R8-08.
 * The output holds counts only.
 */
#[Signature('ern:delete-old-mailings')]
#[Description('Delete old e-mails to all members and their lists of members who could not be reached')]
class DeleteOldMailings extends Command
{
    public function handle(): int
    {
        $failures = MemberMailingFailure::query()
            ->whereIn('mailing_id', MemberMailing::query()->where('kind', MemberMailing::KIND_GENERAL)
                ->whereNotIn('status', MemberMailing::ACTIVE)->where('finished_at', '<', now()->subDays(90))->select('id'))
            ->delete();

        $mailings = MemberMailing::query()->where('kind', MemberMailing::KIND_GENERAL)
            ->whereNotIn('status', MemberMailing::ACTIVE)
            ->whereRaw('coalesce(finished_at, created_at) < ?', [now()->subYears(2)->toDateTimeString()])
            ->delete();

        $this->info('Deleted '.$mailings.' old e-mails to all members and '.$failures.' list entries.');

        return self::SUCCESS;
    }
}
