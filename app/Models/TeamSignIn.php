<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One sign-in of an account with a role beyond member (R1-38): member id, time and a keyed hash of the network. */
class TeamSignIn extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'team_sign_ins';

    protected $guarded = ['*'];

    public static function write(int $member, string $networkHash): void
    {
        (new static)->forceFill(['member_id' => $member, 'network_hash' => $networkHash])->save();
    }
}
