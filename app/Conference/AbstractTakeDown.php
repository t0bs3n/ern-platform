<?php

namespace App\Conference;

use App\Models\ConferenceAbstract;

/**
 * Hides an abstract (R4-04), in one place for the "Hide" button and for the restore that hides it again (R4-37).
 * A take-down always works: on a withheld title the recording fields (they can never be valid there) are emptied too.
 * The row is changed, not saved: the caller holds the lock and saves.
 */
final class AbstractTakeDown
{
    public static function hide(ConferenceAbstract $row): void
    {
        $row->forceFill(['status' => ConferenceAbstract::HIDDEN]);
        if ($row->isWithheld()) {
            foreach (ConferenceAbstract::RECORDING_FIELDS as $field) {
                $row->forceFill([$field => in_array($field, ['recording_agreed', 'recording_soon'], true) ? false : null]);
            }
        }
    }
}
