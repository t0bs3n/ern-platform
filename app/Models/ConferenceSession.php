<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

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

    /** The talks in this session. The table of slots comes with R4-12, so until it exists the answer is 0. */
    public function talkCount(): int
    {
        // R4-12: remove this check, the table exists then.
        if (! Schema::hasTable('conference_slots')) {
            return 0;
        }

        return (int) $this->getConnection()->table('conference_slots')->where('conference_session_id', $this->id)->count();
    }
}
