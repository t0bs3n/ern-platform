<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One sign-in of an account with a role beyond member (R1-38): member id, time and a keyed hash of the network. */
class TeamSignIn extends Model
{
    // Rows older than this are deleted every day (R1-39, ern:delete-old-logs).
    public const KEEP_DAYS = 90;

    public const UPDATED_AT = null;

    protected $table = 'team_sign_ins';

    protected $guarded = ['*'];

    public function member(): BelongsTo
    {
        return $this->belongsTo(User::class, 'member_id');
    }

    public static function write(int $member, string $networkHash): void
    {
        (new static)->forceFill(['member_id' => $member, 'network_hash' => $networkHash])->save();
    }
}
