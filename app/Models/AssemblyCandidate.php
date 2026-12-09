<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A candidate of an election (R8-11). The name is a copy, so it stays when the membership ends (statutes § 15 (6)). */
class AssemblyCandidate extends Model
{
    public $timestamps = false;

    protected $table = 'assembly_candidates';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['accepted_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<AssemblyVote, $this> */
    public function vote(): BelongsTo
    {
        return $this->belongsTo(AssemblyVote::class, 'vote_id');
    }

    /** @return BelongsTo<User, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
