<?php

namespace App\Console\Concerns;

use App\Members\TrialRun;
use Throwable;

/** The end of a green trial run (R1-92, App\Members\TrialRun). */
trait NotesTrialRuns
{
    /**
     * False when the note could not be saved: then the trial run is red, because no import would follow it.
     *
     * @param  array<int|string, mixed>  $plan
     */
    private function noteTrialRun(string $path, array $plan = []): bool
    {
        try {
            TrialRun::passed($path, $plan);

            return true;
        } catch (Throwable $e) {
            $this->error('The result of the trial run could not be kept ('.class_basename($e).'). Start it again.');

            return false;
        }
    }
}
