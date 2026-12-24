<?php

namespace App\Atlas;

use App\Models\Researcher;
use Illuminate\Support\Facades\DB;

/**
 * What happens when somebody does not want to be named in the atlas (R9-09): the one place for it. The row stays, with
 * the name and the ids only, because nothing else can stop the person from coming back at the next import.
 */
final class Objection
{
    /** Once stored, the time of the objection never changes. */
    public static function store(Researcher $person): Researcher
    {
        return DB::transaction(function () use ($person): Researcher {
            // The person first, then the rows: the order of App\Atlas\Work::setPeople().
            $person = Researcher::query()->lockForUpdate()->findOrFail($person->getKey());
            $person->forceFill([
                'state' => Researcher::OBJECTED, 'objected_at' => $person->objected_at ?? now(),
                'institution' => null, 'map_x' => null, 'map_y' => null,
            ])->save();
            DB::table('work_researchers')->where('researcher_id', $person->id)->delete();
            // Last, so that nobody waits for it longer than needed: no file with the name can be read from the commit on.
            BuildStatus::close();

            return $person;
        }, 3);
    }
}
