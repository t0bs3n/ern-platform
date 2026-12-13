<?php

namespace App\Models;

use App\Conference\SubmissionConflicts;
use Database\Factories\SubmissionReviewFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One reviewer assigned to one submission, and the review itself (R5-08, docs/DATA_MODEL.md "submission_reviews"). Personal
 * data. Nothing is fillable: the code sets every field by name. The text of a review is never shown to the author or to the
 * other reviewer and never put into an e-mail or a log.
 */
class SubmissionReview extends Model
{
    /** @use HasFactory<SubmissionReviewFactory> */
    use HasFactory;

    public const OPEN = 'open';

    public const DONE = 'done';

    /** The reviewer handed the assignment back (R5-09). The text is emptied. */
    public const CONFLICT = 'conflict';

    public const STATUSES = [self::OPEN, self::DONE, self::CONFLICT];

    public const RECOMMENDATIONS = ['accept' => 'Acceptance', 'revise' => 'Acceptance subject to revisions', 'reject' => 'Rejection'];

    protected $table = 'submission_reviews';

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::saving(function (self $review): void {
            if (! in_array($review->status, self::STATUSES, true)) {
                throw new LogicException('A review has one of the known states.');
            }
            if ($review->recommendation !== null && ! array_key_exists($review->recommendation, self::RECOMMENDATIONS)) {
                throw new LogicException('A review has one of the known recommendations.');
            }
        });
    }

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['assigned_at' => 'immutable_datetime', 'completed_at' => 'immutable_datetime'];
    }

    /**
     * An open place whose reviewer left, lost the role or asked to end the membership: it counts as a free place. The reviewer
     * relation must be loaded with its roles (or is loaded here).
     */
    public function isStale(): bool
    {
        if ($this->status !== self::OPEN) {
            return false;
        }

        return $this->reviewer_id === null || $this->reviewer === null || ! SubmissionConflicts::canReview($this->reviewer);
    }

    /** @return BelongsTo<Submission, $this> */
    public function submission(): BelongsTo
    {
        return $this->belongsTo(Submission::class);
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }

    /** @return BelongsTo<User, $this> */
    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }
}
