<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One talk or item at a time and place (R4-12, docs/DATA_MODEL.md "Release 4"). A talk has an abstract; an item
 * (a keynote, a break) has a title and a speaker line. Times are UTC. Written by the program editor and by the abstract import (R4-17); the
 * session, room, abstract and times are set with forceFill().
 */
#[Fillable(['title', 'speaker_line'])]
class ConferenceSlot extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime'];
    }

    /** @return BelongsTo<ConferenceSession, $this> */
    public function session(): BelongsTo
    {
        return $this->belongsTo(ConferenceSession::class, 'conference_session_id');
    }

    /** @return BelongsTo<ConferenceRoom, $this> */
    public function room(): BelongsTo
    {
        return $this->belongsTo(ConferenceRoom::class, 'conference_room_id');
    }

    /** @return BelongsTo<ConferenceAbstract, $this> */
    public function conferenceAbstract(): BelongsTo
    {
        return $this->belongsTo(ConferenceAbstract::class, 'conference_abstract_id');
    }

    public function isTalk(): bool
    {
        return $this->conference_abstract_id !== null;
    }

    /** The title in the program: the abstract's title for a talk, the typed title for an item. */
    public function label(): string
    {
        return (string) ($this->isTalk() ? $this->conferenceAbstract?->title : $this->title);
    }

    public function startsIn(string $zone): Carbon
    {
        return $this->starts_at->copy()->setTimezone($zone);
    }

    public function endsIn(string $zone): Carbon
    {
        return $this->ends_at->copy()->setTimezone($zone);
    }
}
