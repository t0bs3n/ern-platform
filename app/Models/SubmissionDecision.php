<?php

namespace App\Models;

use Database\Factories\SubmissionDecisionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * The final editor's decision on one submission in one round (R5-10, docs/DATA_MODEL.md "submission_decisions"). Personal data:
 * the feedback about a named person's work. Nothing is fillable: the code sets every field by name. A row whose `sent_at` is set
 * never changes and is never deleted by the application (the delete of a whole submission cascades in the database).
 */
class SubmissionDecision extends Model
{
    /** @use HasFactory<SubmissionDecisionFactory> */
    use HasFactory;

    public const ACCEPT = 'accept';

    public const REVISE = 'revise';

    public const REJECT = 'reject';

    /** The words of the final editor's select (the mockup's own). */
    public const RESULTS = [self::ACCEPT => 'Acceptance', self::REVISE => 'Acceptance subject to revisions', self::REJECT => 'Rejection'];

    /** The words the author reads: the same as App\Conference\AuthorStatus::LABELS. */
    public const AUTHOR_WORDS = [self::ACCEPT => 'Accepted', self::REVISE => 'Revisions requested', self::REJECT => 'Not accepted'];

    protected $table = 'submission_decisions';

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::saving(function (self $decision): void {
            if (! array_key_exists((string) $decision->result, self::RESULTS)) {
                throw new LogicException('A decision has one of the known results.');
            }
            if (! in_array((int) $decision->round, [1, 2], true)) {
                throw new LogicException('A decision belongs to round 1 or 2.');
            }
            if ((int) $decision->round === 2 && $decision->result === self::REVISE) {
                throw new LogicException('Revisions are asked for in round 1 only.');
            }
            if ($decision->saved_at === null) {
                throw new LogicException('A decision has the time it was saved.');
            }
            if ($decision->revisions_due_on !== null && $decision->result !== self::REVISE) {
                throw new LogicException('Only "Acceptance subject to revisions" has a due date for the revision.');
            }
            if ($decision->getOriginal('sent_at') !== null) {
                throw new LogicException('A sent decision never changes.');
            }
        });
        static::deleting(function (self $decision): void {
            if ($decision->getOriginal('sent_at') !== null) {
                throw new LogicException('A sent decision is never deleted.');
            }
        });
    }

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['saved_at' => 'immutable_datetime', 'send_requested_at' => 'immutable_datetime', 'sent_at' => 'immutable_datetime', 'revisions_due_on' => 'immutable_date'];
    }

    /** @return BelongsTo<Submission, $this> */
    public function submission(): BelongsTo
    {
        return $this->belongsTo(Submission::class);
    }

    /** @return BelongsTo<User, $this> */
    public function sendRequestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'send_requested_by');
    }

    /** @return BelongsTo<User, $this> */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** `send_failures` from here on: the e-mail is on its way, or nobody knows whether it arrived. Each such sending has its own number (R1-90). */
    public const MAY_HAVE_ARRIVED = 10;

    public function mayHaveArrived(): bool
    {
        return $this->sent_at === null && (int) $this->send_failures >= self::MAY_HAVE_ARRIVED;
    }
}
