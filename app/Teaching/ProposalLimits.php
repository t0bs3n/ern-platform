<?php

namespace App\Teaching;

use App\Models\User;
use App\Support\FormLimits;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The limits of the proposal form (R3-14, P2), counted by the controller after validation, so that typing
 * mistakes do not use them up. All counters live in the cache only; their keys never hold an internet address or
 * an e-mail address in plain form (R1-37). The three personal limits count every valid send, also robot and
 * duplicate sends. The site cap counts stored proposals only, and it does not stop a signed-in member.
 */
final class ProposalLimits
{
    use FormLimits;

    private const NAME = 'proposal';

    public const PER_NETWORK_PER_HOUR = 3;

    public const PER_ADDRESS_PER_DAY = 3;

    public const PER_MEMBER_PER_DAY = 3;

    public const PER_SITE_PER_DAY = 30;

    private const SITE_KEY = 'proposal-site';

    /** Members are not stopped by the site cap: they have their own limit (R1-72). */
    public static function siteReached(?User $member): bool
    {
        return self::capReached(self::SITE_KEY, self::PER_SITE_PER_DAY, 'The daily limit of the site for lecture proposals was reached.', [], $member);
    }

    /** Counts one stored proposal against the site cap. */
    public static function hitSite(): void
    {
        RateLimiter::hit(self::SITE_KEY, 86400);
    }
}
