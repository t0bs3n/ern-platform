<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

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
     * The talks and items placed in this room (R4-12).
     *
     * @return HasMany<ConferenceSlot, $this>
     */
    public function slots(): HasMany
    {
        return $this->hasMany(ConferenceSlot::class, 'conference_room_id');
    }

    /** The talks placed in this room. (The foreign key of a slot also refuses deleting a room that has slots.) */
    public function talkCount(): int
    {
        return $this->slots()->count();
    }
}
