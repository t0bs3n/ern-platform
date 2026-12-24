<?php

namespace App\Teaching;

use App\Models\User;
use App\Support\LimitKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The limits of the proposal form (R3-14, P2), counted by the controller after validation, so that typing
 * mistakes do not use them up. All counters live in the cache only; their keys never hold an internet address or
 * an e-mail address in plain form (R1-37). The three personal limits count every valid send, also robot and
 * duplicate sends. The site cap counts stored proposals only, and it does not stop a signed-in member.
 */
final class ProposalLimits
{
    public const PER_NETWORK_PER_HOUR = 3;

    public const PER_ADDRESS_PER_DAY = 3;

    public const PER_MEMBER_PER_DAY = 3;

    public const PER_SITE_PER_DAY = 30;

    private const SITE_KEY = 'proposal-site';

    /** @return array<string, array{int, int}> key => [limit, seconds] */
    private static function personal(Request $request, string $email, ?User $member): array
    {
        $keys = [
            LimitKey::for('proposal-net', LimitKey::network($request)) => [self::PER_NETWORK_PER_HOUR, 3600],
            LimitKey::for('proposal-mail', LimitKey::email($email)) => [self::PER_ADDRESS_PER_DAY, 86400],
        ];
        if ($member !== null) {
            $keys[LimitKey::for('proposal-member', (string) $member->id)] = [self::PER_MEMBER_PER_DAY, 86400];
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

    /** Members are not stopped by the site cap: they have their own limit (R1-72). */
    public static function siteReached(?User $member): bool
    {
        if ($member !== null || ! RateLimiter::tooManyAttempts(self::SITE_KEY, self::PER_SITE_PER_DAY)) {
            return false;
        }
        Log::warning('The daily limit of the site for lecture proposals was reached.');

        return true;
    }

    /** Counts one valid send against the personal limits. */
    public static function hitPersonal(Request $request, string $email, ?User $member): void
    {
        foreach (self::personal($request, $email, $member) as $key => [, $seconds]) {
            RateLimiter::hit($key, $seconds);
        }
    }

    /** Counts one stored proposal against the site cap. */
    public static function hitSite(): void
    {
        RateLimiter::hit(self::SITE_KEY, 86400);
    }
}
