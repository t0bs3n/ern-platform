<?php

namespace App\Console\Commands;

use App\Database\DigestStopLink;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Deletes the stop links of saved-search e-mails 180 days after they were sent (R6-09). Counts only, no log line (the e-mails are the member's own). */
#[Signature('ern:delete-old-stop-links')]
#[Description('Delete stop links of saved-search e-mails after 180 days')]
class DeleteOldStopLinks extends Command
{
    public function handle(): int
    {
        try {
            $deleted = DigestStopLink::deleteOld(CarbonImmutable::now('UTC'));
        } catch (Throwable $e) {
            // Not report($e): the message could hold bound values.
            Log::warning('Deleting old stop links failed.', ['error' => class_basename($e)]);
            $this->error('The old stop links could not be deleted. The technical log names the error.');

            return self::FAILURE;
        }

        $this->info("Deleted {$deleted} old stop link(s).");

        return self::SUCCESS;
    }
}
