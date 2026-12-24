<?php

namespace App\Atlas;

use App\Models\PublicationReport;
use App\Models\Researcher;
use App\Teaching\WithdrawalRecord;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * What happens when somebody does not want to be named in the atlas (R9-09): the one place for it. The row stays, with
 * the name and the ids only, because nothing else can stop the person from coming back at the next import.
 */
final class Objection
{
    /**
     * Once stored, the time of the objection never changes. Each one is written to the record outside the database (R9-14), so that
     * a restore applies it again.
     *
     * @param  CarbonInterface|null  $restoredAt  Only for that restore: the time in the record, which is not written a second time.
     */
    public static function store(Researcher $person, ?CarbonInterface $restoredAt = null): Researcher
    {
        return DB::transaction(function () use ($person, $restoredAt): Researcher {
            // The person first, then the rows: the order of App\Atlas\Work::setPeople().
            $person = Researcher::query()->lockForUpdate()->findOrFail($person->getKey());
            $isNew = $person->objected_at === null;
            $person->forceFill([
                'state' => Researcher::OBJECTED, 'objected_at' => $person->objected_at ?? $restoredAt ?? now(),
                'institution' => null, 'map_x' => null, 'map_y' => null,
            ])->save();
            DB::table('work_researchers')->where('researcher_id', $person->id)->delete();
            // The link of a member (R9-25). Not read first: in an import a plain read here can be too old. The member after the person, as in
            // App\Members\AtlasLink.
            DB::table('users')->where('researcher_id', $person->id)->update(['researcher_id' => null]);
            // The wish is done. One with a text stays open until somebody has read it ("I also stand there as ..."), and so do other notes.
            PublicationReport::open()->where('about', PublicationReport::OBJECTION)->where('researcher_id', $person->id)->whereNull('note')
                ->update(['status' => PublicationReport::DONE, 'closed_at' => now()]);
            if ($isNew && $restoredAt === null) {
                DB::afterCommit(fn () => WithdrawalRecord::appendResearcherSafely([[$person->id, self::createdAt($person), 'objected']]));
            }
            // Last, so that nobody waits for it longer than needed: no file with the name can be read from the commit on.
            BuildStatus::close();

            return $person;
        }, 3);
    }

    /** With the id it tells a person apart in the record: ids can be used again after a restore. */
    public static function createdAt(Researcher $person): int
    {
        return (int) $person->created_at?->getTimestamp();
    }
}
