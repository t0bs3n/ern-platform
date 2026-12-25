<?php

namespace App\Console\Commands;

use App\Conference\DecisionSender;
use App\Members\MailingSender;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Sends the next batch of the decisions that "Send all saved decisions" marked (R5-11). Started every minute by the scheduler. All
 * the work is in App\Conference\DecisionSender. The output holds counts only: never an address, a reference or a link.
 */
#[Signature('ern:send-decisions')]
#[Description('Send the next batch of the decisions that are waiting to be sent to the authors')]
class SendDecisions extends Command
{
    public function handle(DecisionSender $sender): int
    {
        if (! MailingSender::enabled()) {
            $this->line('Sending is switched off: the mail settings are not complete.');

            return self::SUCCESS;
        }

        $run = $sender->run();
        if ($run['waiting']) {
            $this->line('The mail server did not confirm the last decisions: the next try is at most an hour away.');

            return self::SUCCESS;
        }
        $this->line('Decisions: sent '.$run['sent'].', could not be sent '.$run['listed'].', skipped '.$run['skipped'].'.'.($run['failed'] ? ' The mail server refused an e-mail: the run stopped.' : ''));

        return self::SUCCESS;
    }
}
