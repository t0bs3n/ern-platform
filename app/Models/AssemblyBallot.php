<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One secret ballot (R8-11). It carries no user, no session, no network value and no time. The id is 16 random bytes as hex,
 * made by `App\Assembly\CastBallot`: never an auto-increment number, never `HasUuids` (a time-ordered id would show the order
 * of voting). Nothing is fillable. No events, no observers, no relation to a member.
 */
class AssemblyBallot extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'assembly_ballots';

    protected $keyType = 'string';

    protected $guarded = ['*'];

    /** @return BelongsTo<AssemblyVote, $this> */
    public function vote(): BelongsTo
    {
        return $this->belongsTo(AssemblyVote::class, 'vote_id');
    }
}
