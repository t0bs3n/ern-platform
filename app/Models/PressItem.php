<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One headline collected from a press feed (R6-03): title, link, first category, date. Nothing else from the feed is kept.
 * Nothing is fillable: the collector sets every value with forceFill. It waits for an editor's check (R6-04) before members see it.
 */
class PressItem extends Model
{
    public const WAITING = 'waiting';

    public const SHOWN = 'shown';

    public const LEFT_OUT = 'left_out';

    public $timestamps = false;

    protected $guarded = ['*'];

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'published_at' => 'datetime',
            'found_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(PressSource::class, 'press_source_id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
