<?php

namespace App\Console\Concerns;

/**
 * For console commands that read real member data from a file (R1-25, security decision
 * SEC-04 of 7 December 2026): they run on the live site only. Staging and developers'
 * copies never get real member data, so the command stops there, also as a dry run.
 *
 * Use at the very start of handle():
 *     if ($this->refusesOutsideLive()) {
 *         return self::FAILURE;
 *     }
 */
trait RunsOnLiveOnly
{
    public const LIVE_ONLY_MESSAGE = 'This command runs on the live site only. Real member data never goes to staging.';

    protected function refusesOutsideLive(): bool
    {
        // Both must say production: the environment of this run (which `--env` can change)
        // and APP_ENV from the server's settings file (which it cannot).
        if ($this->laravel->environment('production') && config('app.env') === 'production') {
            return false;
        }

        $this->error(self::LIVE_ONLY_MESSAGE);

        return true;
    }
}
