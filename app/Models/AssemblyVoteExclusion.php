<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A member left out of one vote besides its subject (R8-11). The key is both columns: no id, no time. Delete with a query only. */
class AssemblyVoteExclusion extends Model
{
    protected $table = 'assembly_vote_exclusions';

    protected $primaryKey = null;

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = ['*'];
}
