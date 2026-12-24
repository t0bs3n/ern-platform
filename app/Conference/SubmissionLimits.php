<?php

namespace App\Conference;

use App\Models\User;
use App\Support\FormLimits;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The limits of the Submit tab (R5-03), counted by the controller after validation, so that typing mistakes do not use
 * them up. All counters live in the cache only; their keys never hold an
 * internet address or an e-mail address in plain form (R1-37). The three personal limits count every valid "Submit now",
 * also the robot's and the duplicate. The site caps count stored rows only, one for
 * submissions and one for drafts (R5-04): drafts need only an e-mail address, so they never close "Submit now". Members are
 * not stopped by the site caps, they have their own limit (R1-72).
 *
 * The network limit is 10 an hour, not the 5 of the task: a research group on one university network can send several
 * abstracts in the last hour before the deadline (decided by Tobi on 13 December 2026).
 */
final class SubmissionLimits
{
    use FormLimits;

    private const NAME = 'submission';

    public const PER_NETWORK_PER_HOUR = 10;

    public const PER_ADDRESS_PER_DAY = 5;

    public const PER_MEMBER_PER_DAY = 5;

    public const PER_SITE_PER_DAY = 150;

    public const DRAFTS_PER_SITE_PER_DAY = 150;

    private const CAP_WARNING = 'The daily limit of the site for abstracts was reached.';

    private const SITE_KEY = 'submission-site';

    private const DRAFT_KEY = 'submission-draft-site';

    /** True when the site took enough "Submit now" for today. */
    public static function siteReached(?User $member): bool
    {
        return self::capReached(self::SITE_KEY, self::PER_SITE_PER_DAY, self::CAP_WARNING, ['kind' => 'submissions'], $member);
    }

    /** True when the site took enough new drafts for today. */
    public static function draftsReached(?User $member): bool
    {
        return self::capReached(self::DRAFT_KEY, self::DRAFTS_PER_SITE_PER_DAY, self::CAP_WARNING, ['kind' => 'drafts'], $member);
    }

    /** Counts one stored submission against the site cap. */
    public static function hitSite(): void
    {
        RateLimiter::hit(self::SITE_KEY, 86400);
    }

    /** Counts one stored draft against the cap for drafts. */
    public static function hitDrafts(): void
    {
        RateLimiter::hit(self::DRAFT_KEY, 86400);
    }
}
