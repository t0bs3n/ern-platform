<?php

namespace App\Models;

use App\Assembly\VoteTopic;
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
        return $this->kind === self::ELECTION ? 'Election' : 'Question';
    }

    public function topicLabel(): string
    {
        return VoteTopic::tryFrom((string) $this->topic)?->label() ?? (string) $this->topic;
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }

    public function isElection(): bool
    {
        return $this->kind === self::ELECTION;
    }
}
