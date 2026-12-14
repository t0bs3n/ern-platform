<?php

namespace App\Conference;

use App\Models\User;
use App\Support\LimitKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The limits of the Submit tab (R5-03), counted by the controller after validation, so that typing mistakes do not use
 * them up. The same shape as App\Teaching\ProposalLimits. All counters live in the cache only; their keys never hold an
 * internet address or an e-mail address in plain form (R1-37). The three personal limits count every valid "Submit now",
 * also the robot's and the duplicate. The site cap counts stored rows only (R5-04's drafts count too), so robots cannot
 * close the form for everyone.
 *
 * The network limit is 10 an hour, not the 5 of the task: a research group on one university network can send several
 * abstracts in the last hour before the deadline (decided by Tobi on 13 December 2026).
 */
final class SubmissionLimits
{
    public const PER_NETWORK_PER_HOUR = 10;

    public const PER_ADDRESS_PER_DAY = 5;

    public const PER_MEMBER_PER_DAY = 5;

    public const PER_SITE_PER_DAY = 150;

    private const SITE_KEY = 'submission-site';

    /** @return array<string, array{int, int}> key => [limit, seconds] */
    private static function personal(Request $request, string $email, ?User $member): array
    {
        $keys = [
            LimitKey::for('submission-net', LimitKey::network($request)) => [self::PER_NETWORK_PER_HOUR, 3600],
            LimitKey::for('submission-mail', LimitKey::email($email)) => [self::PER_ADDRESS_PER_DAY, 86400],
        ];
        if ($member !== null) {
            $keys[LimitKey::for('submission-member', (string) $member->id)] = [self::PER_MEMBER_PER_DAY, 86400];
        }

        return $keys;
    }

    /** True when one of the personal limits is used up. */
    public static function personalReached(Request $request, string $email, ?User $member): bool
    {
        foreach (self::personal($request, $email, $member) as $key => [$limit]) {
            if (RateLimiter::tooManyAttempts($key, $limit)) {
                return true;
            }
        }

        return false;
    }

    public static function siteReached(): bool
    {
        return RateLimiter::tooManyAttempts(self::SITE_KEY, self::PER_SITE_PER_DAY);
    }

    /** Counts one valid send against the personal limits. */
    public static function hitPersonal(Request $request, string $email, ?User $member): void
    {
        foreach (self::personal($request, $email, $member) as $key => [, $seconds]) {
            RateLimiter::hit($key, $seconds);
        }
    }

    /** Counts one stored submission (or draft) against the site cap. */
    public static function hitSite(): void
    {
        RateLimiter::hit(self::SITE_KEY, 86400);
    }
}
