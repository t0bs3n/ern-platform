<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A session of a conference program (R4-11, docs/DATA_MODEL.md "Release 4"). Times are stored in UTC; the program editor
 * reads and writes them in the conference's time zone. `stream_url` is set by the admin controller from StreamLink only.
 */
#[Fillable(['title', 'kind', 'note'])]
class ConferenceSession extends Model
{
    public const KINDS = [
        'parallel' => 'Parallel session',
        'plenary' => 'Plenary',
        'keynote' => 'Keynote',
        'panel' => 'Panel',
        'poster' => 'Poster session',
        'workshop' => 'Workshop',
        'break' => 'Break',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Conference, $this>
     */
    public function conference(): BelongsTo
    {
        return $this->belongsTo(Conference::class);
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? $this->kind;
    }

    public function startsIn(string $zone): Carbon
    {
        return $this->starts_at->copy()->setTimezone($zone);
    }

    public function endsIn(string $zone): Carbon
    {
        return $this->ends_at->copy()->setTimezone($zone);
    }

    /** True when the session's first day is not one of the conference's days (a pre-conference workshop). */
    public function isOutsideDays(Conference $conference): bool
    {
        $day = $this->startsIn($conference->timezone)->toDateString();

        return $day < $conference->start_date->toDateString() || $day > $conference->end_date->toDateString();
    }

    /**
     * The talks and items of this session by start (R4-12).
     *
     * @return HasMany<ConferenceSlot, $this>
     */
    public function slots(): HasMany
    {
        return $this->hasMany(ConferenceSlot::class, 'conference_session_id')->orderBy('starts_at')->orderBy('id');
    }

    /** The talks and items in this session. */
    public function talkCount(): int
    {
        return $this->slots()->count();
    }
}
