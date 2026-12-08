<?php

namespace App\Teaching;

use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The one way to change a draft, shared by the editor, the readings and the slides: the row is locked,
 * a form loaded before someone else saved is refused, and the stored time always moves forward.
 * Moved unchanged out of TeachingUnitAdminController by R3-05, so that every part of the editor
 * saves the draft the same way.
 */
final class DraftSaver
{
    public const STALE = 'Someone else saved this draft in the meantime. Reload the page.';

    /**
     * The closure gets the locked unit and returns the new draft, or a message that refuses the change.
     * Returns null when saved, else the message. Throws WithheldTalkException for a withheld title.
     */
    public static function save(Request $request, TeachingUnit $unit, mixed $submitted, Closure $change): ?string
    {
        return DB::transaction(function () use ($request, $unit, $submitted, $change): ?string {
            $locked = TeachingUnit::query()->whereKey($unit->getKey())->lockForUpdate()->firstOrFail();
            if (UnitDraft::isWithheld($locked)) {
                throw new WithheldTalkException;
            }
            // A form loaded before someone else saved is refused, so nobody's work is overwritten.
            if (UnitDraft::stamp($locked) !== ($submitted === null ? null : (int) $submitted)) {
                return self::STALE;
            }

            $draft = $change($locked);
            if (is_string($draft)) {
                return $draft;
            }

            // Strictly later than the stored time, so a form loaded in the same second still counts as old.
            $now = now();
            if ($locked->draft_saved_at !== null && $now->getTimestamp() <= $locked->draft_saved_at->getTimestamp()) {
                $now = $locked->draft_saved_at->copy()->addSecond();
            }

            $locked->forceFill([
                'draft' => $draft,
                'draft_saved_at' => $now,
                'draft_saved_by' => $request->user()->id,
            ])->save();
            TeachingLog::write(TeachingLog::DRAFT_SAVED, $request->user()->id, $locked->id);

            return null;
        });
    }
}
