<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One talk or item a member plans to attend (R4-14, docs/DATA_MODEL.md "conference_agenda_items"). Personal data.
 * The key is the pair (user, slot), so a row is never saved or deleted as an instance: every write goes through
 * App\Conference\MemberAgenda, which is also the only place that reads a member's rows.
 */
class ConferenceAgendaItem extends Model
{
    public const UPDATED_AT = null;

    public $incrementing = false;

    protected $table = 'conference_agenda_items';

    /** @var list<string> */
    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<ConferenceSlot, $this> */
    public function slot(): BelongsTo
    {
        return $this->belongsTo(ConferenceSlot::class, 'conference_slot_id');
    }
}
