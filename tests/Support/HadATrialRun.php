<?php

namespace Tests\Support;

use App\Members\TrialRun;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** For tests of what an import does. Whether it asks for its trial run is tested with real trial runs (R1-92). */
trait HadATrialRun
{
    /** Notes a green trial run for the file that lies there now. Written directly, so that what a test hooks into the run sees the import only. */
    private function hadATrialRun(string $path): void
    {
        $file = Storage::disk('local')->path($path);
        if (is_file($file) && ! is_link($file)) {
            DB::table('system_values')->updateOrInsert(['key' => 'trial_run.'.$path], ['value' => TrialRun::note((string) hash_file('sha256', $file))]);
        }
    }
}
