<?php

namespace App\Console\Concerns;

use App\Members\TrialRun;
use Throwable;

/** The end of a green trial run (R1-92, App\Members\TrialRun). */
trait NotesTrialRuns
{
    /** False when the note could not be saved: then the trial run is red, because no import would follow it. */
    private function noteTrialRun(string $path): bool
    {
        try {
            TrialRun::passed($path);

            return true;
        } catch (Throwable $e) {
            $this->error('The result of the trial run could not be kept ('.class_basename($e).'). Start it again.');

            return false;
        }
    }
}
