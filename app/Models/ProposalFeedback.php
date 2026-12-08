<?php

namespace App\Models;

use Database\Factories\ProposalFeedbackFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The lecture team's words about a proposal (R3-14, docs/DATA_MODEL.md). Personal data. R3-14 writes no row. */
class ProposalFeedback extends Model
{
    /** @use HasFactory<ProposalFeedbackFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $table = 'proposal_feedback';

    protected $guarded = ['*'];

    /** @return BelongsTo<LectureProposal, $this> */
    public function proposal(): BelongsTo
    {
        return $this->belongsTo(LectureProposal::class, 'lecture_proposal_id');
    }

    /** @return BelongsTo<User, $this> */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }
}
