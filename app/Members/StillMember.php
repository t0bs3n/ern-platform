<?php

namespace App\Members;

use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * A member's own save (R1-59): the row is locked and read again first. When the membership ended a moment ago, the answer is
 * 404 and nothing is written, so personal data never lands on an account that was just anonymized (as InviteByPost and
 * ProfilePhoto do).
 */
final class StillMember
{
    /** The lock alone, for a caller that has its own transaction (R1-86). */
    public static function lock(User $member): User
    {
        $locked = User::query()->whereKey($member->id)->lockForUpdate()->first();
        abort_unless($locked !== null && $locked->isApproved(), 404);

        return $locked;
    }

    /**
     * @template T
     *
     * @param  Closure(User): T  $save  gets the member as the database has them now
     * @return T
     */
    public static function save(User $member, Closure $save): mixed
    {
        return DB::transaction(fn () => $save(self::lock($member)));
    }
}
