<?php

namespace App\Console\Commands;

use App\Database\SearchDigestSender;
use App\Members\MailingSender;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Sends the saved-search e-mails that are due (R6-08). Started every minute by the scheduler. All the work is in
 * App\Database\SearchDigestSender. The output holds counts only: never an address, a member, a search or a link.
 */
#[Signature('ern:send-search-digests')]
#[Description('Send the next batch of saved-search e-mails that are due')]
class SendSearchDigests extends Command
{
    public function handle(SearchDigestSender $sender): int
    {
        if (! MailingSender::enabled()) {
            $this->line('Sending is switched off: the mail settings are not complete.');

            return self::SUCCESS;
        }

        $run = $sender->run();
        if ($run['state'] === 'busy') {
            $this->line('Another e-mail is going out: saved-search e-mails wait.');

            return self::SUCCESS;
        }

        if ($run['state'] === 'waiting') {
            $this->line('The mail server refused the last saved-search e-mails or did not confirm them: the next try is a few minutes away.');

            return self::SUCCESS;
        }

        $this->line('Saved-search e-mails: sent '.$run['sent'].', nothing new '.$run['quiet'].', not addressable '.$run['unusable'].'.'.($run['errors'] > 0 ? ' Could not be handled: '.$run['errors'].'.' : '').($run['stopped'] ? ' The mail server refused an e-mail or did not confirm it: the run stopped.' : ''));

        return self::SUCCESS;
    }
}
