<?php

namespace App\Console\Commands;

use App\Members\MailingSender;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Sends one batch of the e-mail to all members that is waiting or going out (R8-06). Started every minute by the
 * scheduler. All the work is in App\Members\MailingSender. The output holds counts and ids only.
 */
#[Signature('ern:send-member-mailings')]
#[Description('Send the next batch of the e-mail to all members that is going out')]
class SendMemberMailings extends Command
{
    public function handle(MailingSender $sender): int
    {
        if (! MailingSender::enabled()) {
            $this->line('Sending is switched off: the mail settings are not complete.');

            return self::SUCCESS;
        }

        $run = $sender->run();
        if ($run['mailing'] === null) {
            $this->line('No e-mail to all members is going out.');

            return self::SUCCESS;
        }

        $this->line('Mailing '.$run['mailing'].': sent '.$run['sent'].', not addressable '.$run['failed'].'.');

        return self::SUCCESS;
    }
}
