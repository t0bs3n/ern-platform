<?php

namespace App\Models;

use App\Assembly\VoteTopic;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One vote at a General Assembly, a question or an election (R8-11). Filled only through `forceFill`, from validated data.
 * Casting a ballot only reads this row (it is locked, never saved), so `updated_at` never moves with a ballot.
 */
class AssemblyVote extends Model
{
    public const DRAFT = 'draft';

    public const OPEN = 'open';

    public const CLOSED = 'closed';

    public const CONFIRMED = 'confirmed';

    public const CANCELED = 'canceled';

    /** Open, or closed and not yet confirmed: "End the assembly" is refused while one exists. */
    public const UNFINISHED = [self::OPEN, self::CLOSED];

    public const QUESTION = 'question';

    public const ELECTION = 'election';

    /** The refusal when the counts do not add up, at closing and at confirming (the wording is Tobi's, 9 December 2026). */
    public const MISMATCH = 'The counts do not match. The vote stays open. Cancel it and hold it again, and tell Tobi.';

    public const NOT_CLOSED = 'Only a closed vote can be confirmed.';

    public const STATUS_LABELS = [
        self::DRAFT => 'Draft',
        self::OPEN => 'Open',
        self::CLOSED => 'Closed',
        self::CONFIRMED => 'Confirmed',
        self::CANCELED => 'Canceled',
    ];

    protected $table = 'assembly_votes';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'opened_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'confirmed_at' => 'immutable_datetime',
            'applied_at' => 'immutable_datetime',
            'passed' => 'boolean',
        ];
    }

    /** @return BelongsTo<Assembly, $this> */
    public function assembly(): BelongsTo
    {
        return $this->belongsTo(Assembly::class);
    }

    /** @return HasMany<AssemblyCandidate, $this> Alphabetical: `position` is kept by `VoteSetup`. */
    public function candidates(): HasMany
    {
        return $this->hasMany(AssemblyCandidate::class, 'vote_id')->orderBy('position')->orderBy('id');
    }

    /** @return BelongsTo<User, $this> */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(User::class, 'subject_user_id');
    }

    public function isDraft(): bool
    {
        return $this->status === self::DRAFT;
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? (string) $this->status;
    }

    public function kindLabel(): string
    {
        return $this->electsPeople() ? 'Election' : 'Question';
    }

    public function topicLabel(): string
    {
        return VoteTopic::tryFrom((string) $this->topic)?->label() ?? (string) $this->topic;
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }

    public function isClosed(): bool
    {
        return $this->status === self::CLOSED;
    }

    /** Closed or confirmed: the counts exist and may be shown. Never true while the vote is open. */
    public function hasResult(): bool
    {
        return in_array($this->status, [self::CLOSED, self::CONFIRMED], true);
    }

    /** A ballot with names on it. An unopposed election is NOT one: it is a question (see `isUnopposed()`). Counting relies on this. */
    public function isElection(): bool
    {
        return $this->kind === self::ELECTION;
    }

    /**
     * An election with one candidate for one place (R8-31): a question (Yes, No, Abstain) with topic `election` and one candidate row.
     * Only `VoteControl::open()` makes this combination; the question form can never set topic `election`.
     */
    public function isUnopposed(): bool
    {
        return $this->kind === self::QUESTION && $this->topic === VoteTopic::Election->value;
    }

    /** Does this vote elect people: a ballot with names, or an unopposed election. */
    public function electsPeople(): bool
    {
        return $this->isElection() || $this->isUnopposed();
    }

    /**
     * @param  Builder<AssemblyVote>  $query
     * @return Builder<AssemblyVote>
     */
    public function scopeElectsPeople($query)
    {
        return $query->where(fn ($q) => $q->where('kind', self::ELECTION)
            ->orWhere(fn ($u) => $u->where('kind', self::QUESTION)->where('topic', VoteTopic::Election->value)));
    }
}
