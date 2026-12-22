<?php

namespace App\Models;

use Database\Factories\LectureProposalFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A lecture proposal (R3-14, docs/DATA_MODEL.md). Personal data. Nothing is fillable: the controller sets every
 * field with forceFill(). The token_hash and the internal notes never leave the model through toArray() or JSON.
 */
class LectureProposal extends Model
{
    /** @use HasFactory<LectureProposalFactory> */
    use HasFactory;

    public const SOURCE_FORM = 'form';

    public const SOURCE_MANUAL = 'manual';

    public const LEVELS = TeachingUnit::LEVELS;

    public const FORMATS = ['Lecture, 45 minutes', 'Lecture, 30 minutes plus discussion', 'Conversation or panel', 'Other'];

    public const STEPS = [
        'Proposed', 'Under review', 'Selected', 'Scheduled', 'Materials in preparation',
        'Ready for live delivery', 'Recording ready', 'Teaching unit published',
    ];

    public const OUTCOMES = ['needs_changes', 'declined', 'deferred', 'withdrawn', 'canceled'];

    protected $table = 'lecture_proposals';

    protected $guarded = ['*'];

    protected $hidden = ['token_hash', 'internal_notes'];

    /**
     * `step_changed_at` (R3-26) is the time of the last change of step or outcome, the clock of the deletion rules. One
     * hook sets it for every writer: the form, a proposal added by hand, next, back, outcome, reopen, revise and
     * withdraw. A changed or cleared draft date restarts it too (ProgramDates). A renewed link, a changed address,
     * notes, an owner, feedback, permissions and materials do not touch step or outcome, so they leave it alone. One
     * exception: deleting a unit whose materials were accepted moves it to the time of that acceptance (R3-35). The
     * rule for Scheduled or later without a date also looks at the activity times and at linked teaching units. A value set on purpose (tests) is kept.
     */
    protected static function booted(): void
    {
        static::saving(function (self $proposal): void {
            if (! $proposal->exists) {
                $proposal->step_changed_at ??= now();
            } elseif (($proposal->isDirty('step') || $proposal->isDirty('outcome')) && ! $proposal->isDirty('step_changed_at')) {
                $proposal->step_changed_at = now();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'step' => 'integer',
            'owner_id' => 'integer',
            'perm_recording' => 'boolean',
            'perm_slides_share' => 'boolean',
            'perm_slides_adapt' => 'boolean',
            'outcome_at' => 'immutable_datetime',
            'step_changed_at' => 'immutable_datetime',
            'publish_agreed_at' => 'immutable_datetime',
            'permissions_at' => 'immutable_datetime',
            'permission_withdrawn_at' => 'immutable_datetime',
            'slides_uploaded_at' => 'immutable_datetime',
            'mat_reading_at' => 'immutable_datetime',
            'mat_questions_at' => 'immutable_datetime',
            'mat_activity_at' => 'immutable_datetime',
            'materials_changed_at' => 'immutable_datetime',
            'materials_sent_at' => 'immutable_datetime',
            'materials_accepted_at' => 'immutable_datetime',
        ];
    }

    /** A proposal added by hand whose speaker's agreement to publish name, title and description is not recorded (R3-34). */
    public function publishAgreementMissing(): bool
    {
        return $this->source === self::SOURCE_MANUAL && $this->publish_agreed_at === null;
    }

    /** @return BelongsTo<LectureSeries, $this> */
    public function series(): BelongsTo
    {
        return $this->belongsTo(LectureSeries::class, 'lecture_series_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** @return HasMany<ProposalFeedback, $this> */
    public function feedback(): HasMany
    {
        return $this->hasMany(ProposalFeedback::class, 'lecture_proposal_id')->orderBy('created_at')->orderBy('id');
    }

    /** @return HasOne<TeachingUnit, $this> */
    public function teachingUnit(): HasOne
    {
        return $this->hasOne(TeachingUnit::class, 'lecture_proposal_id');
    }

    /** The lecture date linked to this proposal by the lecture team (R3-15 reads it for "Your date"). @return HasOne<SeriesLecture, $this> */
    public function seriesLecture(): HasOne
    {
        return $this->hasOne(SeriesLecture::class, 'proposal_id');
    }
}
