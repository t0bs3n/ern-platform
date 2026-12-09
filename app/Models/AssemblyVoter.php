<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Who has voted in one vote (R8-11), personal data and nothing else. The key is both columns: no id and no time, so the rows
 * hold no order of voting. Written only by `App\Assembly\CastBallot` (a plain insert) and deleted with the confirmation.
 * No events, no observers, no relation to a ballot.
 */
class AssemblyVoter extends Model
{
    protected $table = 'assembly_voters';

    protected $primaryKey = null;

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = ['*'];
}
