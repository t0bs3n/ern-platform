<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A member's claim to be one of the authors of an abstract (R4-35, docs/DATA_MODEL.md "Release 4"). Personal data.
 * Nothing is fillable: every write goes through App\Conference\AuthorClaims, which sets the claimant from the signed-in
 * member and the author name from the abstract, never from the request. The status is worked out by the team's decision only.
 */
class ConferenceAbstractClaim extends Model
{
    public const OPEN = 'open';

    public const CONFIRMED = 'confirmed';

    public const REFUSED = 'refused';

    public const STATUSES = [self::OPEN, self::CONFIRMED, self::REFUSED];

    public const NOTE_MAX = 500;

    public const REASON_MAX = 500;

    /** A member may have this many open claims at once. */
    public const OPEN_MAX = 20;

    /** A refused claim is deleted this many days after the decision. */
    public const KEEP_REFUSED_DAYS = 90;

    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'author_position' => 'integer',
            'confirmed_position' => 'integer',
            'decided_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ConferenceAbstract, $this> */
    public function conferenceAbstract(): BelongsTo
    {
        return $this->belongsTo(ConferenceAbstract::class);
    }

    /** @return BelongsTo<User, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @param  Builder<ConferenceAbstractClaim>  $query */
    public function scopeOpen(Builder $query): void
    {
        $query->where('status', self::OPEN);
    }

    /** @param  Builder<ConferenceAbstractClaim>  $query */
    public function scopeConfirmed(Builder $query): void
    {
        $query->where('status', self::CONFIRMED);
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }

    public function isConfirmed(): bool
    {
        return $this->status === self::CONFIRMED;
    }

    public function isRefused(): bool
    {
        return $this->status === self::REFUSED;
    }

    /** The word the member and the team read ("Waiting", "Confirmed", "Not confirmed"). */
    public function statusLabel(): string
    {
        return match ($this->status) {
            self::CONFIRMED => 'Confirmed',
            self::REFUSED => 'Not confirmed',
            default => 'Waiting',
        };
    }
}
