<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

/** A room (hall) of a conference (R4-11, docs/DATA_MODEL.md "Release 4"). */
#[Fillable(['name', 'position'])]
class ConferenceRoom extends Model
{
    /**
     * @return BelongsTo<Conference, $this>
     */
    public function conference(): BelongsTo
    {
        return $this->belongsTo(Conference::class);
    }

    /**
     * The talks placed in this room. The table of slots comes with R4-12, so until it exists the answer is 0.
     * (The foreign key of a slot already refuses deleting a room that has slots.)
     */
    public function talkCount(): int
    {
        // R4-12: remove this check, the table exists then.
        if (! Schema::hasTable('conference_slots')) {
            return 0;
        }

        return (int) $this->getConnection()->table('conference_slots')->where('conference_room_id', $this->id)->count();
    }
}
