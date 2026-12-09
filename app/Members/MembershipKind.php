<?php

namespace App\Members;

use App\Models\User;

/**
 * The kind of membership (R8-01, statutes § 4). Only ordinary members vote at the General Assembly and can be
 * elected to the board (§ 15, § 9). An empty kind means "Not set": it never counts as ordinary.
 * The honorary mark is a separate flag on the member and plays no part here (§ 4 (3), (4)).
 */
enum MembershipKind: string
{
    case Ordinary = 'ordinary';
    case Extraordinary = 'extraordinary';

    public function label(): string
    {
        return match ($this) {
            self::Ordinary => 'Ordinary member',
            self::Extraordinary => 'Extraordinary member',
        };
    }

    public function short(): string
    {
        return match ($this) {
            self::Ordinary => 'Ordinary',
            self::Extraordinary => 'Extraordinary',
        };
    }

    public static function labelOf(?self $kind): string
    {
        return $kind?->label() ?? 'Not set';
    }

    /**
     * Approved, membership not ended, no request to end it, and the kind is ordinary. "End my membership" is the written
     * exit declaration (DECISIONS section 6): a member who sent it does not vote, although the account works until an admin ends it.
     */
    public static function mayVote(User $member): bool
    {
        return $member->isApproved() && $member->membership_end_requested_at === null && $member->membership_kind === self::Ordinary;
    }
}
