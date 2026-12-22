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
    /**
     * @template T
     *
     * @param  Closure(User): T  $save  gets the member as the database has them now
     * @return T
     */
    public static function save(User $member, Closure $save): mixed
    {
        return DB::transaction(function () use ($member, $save) {
            $locked = User::query()->whereKey($member->id)->lockForUpdate()->first();
            abort_unless($locked !== null && $locked->isApproved(), 404);

            return $save($locked);
        });
    }
}
