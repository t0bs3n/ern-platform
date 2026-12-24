<?php

namespace App\Members;

use App\Atlas\People;
use App\Models\Researcher;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * "This is me" (R9-25): a member's link to their person in the atlas, seen by signed-in members only.
 *
 * - A link exists only while the member is in the directory. Otherwise "already linked" would tell the other members that somebody who
 *   hides is a member. Switching the directory off and asking to leave remove it.
 * - Nothing of it goes into the files of the atlas or the log, and no import writes it.
 * - The order of the locks: the person first, then the member, as in App\Atlas\Objection.
 */
final class AtlasLink
{
    public const LINKED = 'Your researcher page is linked. Signed-in members see it here.';

    public const SAME = 'You are already linked to this page.';

    public const OTHER = 'You are already linked to another page. Remove that link under My details first.';

    public const TAKEN = 'This page is already linked to another member. If this is you, write to board@esportsresearch.net.';

    public const NOT_LISTED = 'You are not in the member directory, so there is no researcher page to link to. Switch on "Show me in the member directory" under My details, then come back.';

    /** Links the member, or says why not. 404 when the person has no public page, also when somebody objected a moment ago. */
    public static function claim(User $member, string $slug): string
    {
        try {
            return DB::transaction(function () use ($member, $slug): string {
                // Nothing is read before this lock: on MariaDB the first plain read fixes what the rest of the step sees.
                $person = Researcher::query()->where('slug', $slug)->lockForUpdate()->first();
                abort_unless($person !== null && $person->slug === $slug && People::isPublic($person), 404);
                $member = User::query()->whereKey($member->id)->lockForUpdate()->first();
                abort_unless($member !== null && $member->isApproved(), 404);

                if ($member->researcher_id !== null) {
                    return $member->researcher_id === $person->id ? self::SAME : self::OTHER;
                }
                if (! $member->isInDirectory()) {
                    return self::NOT_LISTED;
                }
                $holder = User::query()->where('researcher_id', $person->id)->first();
                if ($holder !== null && $holder->isInDirectory()) {
                    return self::TAKEN;
                }
                if ($holder !== null) {
                    // A link left behind, for example by an earlier version of the site. "Already linked" would give the hidden member away.
                    DB::table('users')->where('id', $holder->id)->where('researcher_id', $person->id)->update(['researcher_id' => null]);
                }
                self::write($member->id, $person->id);

                return self::LINKED;
            }, 5);
        } catch (UniqueConstraintViolationException) {
            return self::TAKEN;
        }
    }

    /** Only ever the member's own link. Returns whether there was one. */
    public static function remove(int $memberId): bool
    {
        return DB::table('users')->where('id', $memberId)->whereNotNull('researcher_id')->update(['researcher_id' => null]) > 0;
    }

    /** The member whose researcher page may be linked from this person's page. */
    public static function memberOf(Researcher $person): ?User
    {
        return User::query()->inDirectory()->where('researcher_id', $person->id)->first(['id', 'slug']);
    }

    /** Whom the member is linked to, also when that page is not public at the moment. */
    public static function personOf(User $member): ?Researcher
    {
        return $member->researcher_id === null ? null : Researcher::query()->find($member->researcher_id);
    }

    /** toBase: the date of the member's last own change stays. */
    private static function write(int $memberId, int $personId): void
    {
        DB::table('users')->where('id', $memberId)->update(['researcher_id' => $personId]);
    }
}
