<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * What the limits of the two open forms share (R1-82): the Submit tab and the proposal form. The class that uses this names its
 * purpose (NAME, a fixed word in the keys) and its numbers (PER_NETWORK_PER_HOUR, PER_ADDRESS_PER_DAY, PER_MEMBER_PER_DAY). All
 * counters live in the cache only; their keys never hold an internet address or an e-mail address in plain form (R1-37).
 */
trait FormLimits
{
    /** @return array<string, array{int, int}> key => [limit, seconds] */
    private static function personal(Request $request, string $email, ?User $member): array
    {
        $keys = [
            LimitKey::for(self::NAME.'-net', LimitKey::network($request)) => [self::PER_NETWORK_PER_HOUR, 3600],
            LimitKey::for(self::NAME.'-mail', LimitKey::email($email)) => [self::PER_ADDRESS_PER_DAY, 86400],
        ];
        if ($member !== null) {
            $keys[LimitKey::for(self::NAME.'-member', (string) $member->id)] = [self::PER_MEMBER_PER_DAY, 86400];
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

    /** Counts one valid send against the personal limits. */
    public static function hitPersonal(Request $request, string $email, ?User $member): void
    {
        foreach (self::personal($request, $email, $member) as $key => [, $seconds]) {
            RateLimiter::hit($key, $seconds);
        }
    }

    /**
     * True when the whole site took enough for today. Members are not stopped by a site cap: they have their own limit (R1-72).
     *
     * @param  array<string, string>  $context
     */
    private static function capReached(string $key, int $limit, string $warning, array $context, ?User $member): bool
    {
        if ($member !== null || ! RateLimiter::tooManyAttempts($key, $limit)) {
            return false;
        }
        Log::warning($warning, $context);

        return true;
    }
}
