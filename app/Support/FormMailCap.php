<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * One daily cap for the e-mails that anybody can set off without signing in (R1-45): the confirmation of an application, the
 * password link and the new activation link. It keeps a robot from using up the mailbox's sending limit. What an admin sends
 * (approval, invitations, e-mails to all members) and the notice after a changed password never count and are never held.
 *
 * Two counters in the cache per calendar day in UTC, sent and held. They hold numbers only, no address and no member.
 */
final class FormMailCap
{
    public const DEFAULT = 200;

    /** Long enough to show yesterday's number all day. */
    private const KEEP_SECONDS = 2 * 86400;

    /**
     * Whether one more e-mail may go out now. Call it right before sending, and only when an e-mail would really be sent.
     * It counts first and compares then, so that two requests at the same moment cannot both take the last place.
     */
    public static function allow(): bool
    {
        $day = CarbonImmutable::now('UTC');
        if (RateLimiter::hit(self::key('sent', $day), self::KEEP_SECONDS) <= self::cap()) {
            return true;
        }

        RateLimiter::decrement(self::key('sent', $day), self::KEEP_SECONDS);
        if (RateLimiter::hit(self::key('held', $day), self::KEEP_SECONDS) === 1) {
            Log::warning('The daily limit for e-mails from the join, password and activation forms was reached.', ['limit' => self::cap()]);
        }

        return false;
    }

    /** The setting ERN_FORM_MAILS_PER_DAY. An empty line, a word or a number below 1 means the default, never "no e-mail at all". */
    public static function cap(): int
    {
        $set = filter_var(config('ern.form_mails_per_day'), FILTER_VALIDATE_INT);

        return $set !== false && $set >= 1 ? $set : self::DEFAULT;
    }

    public static function sentToday(): int
    {
        return (int) RateLimiter::attempts(self::key('sent', CarbonImmutable::now('UTC')));
    }

    /** The line on the overview while an e-mail was held today or yesterday. Null when none was. */
    public static function heldSentence(): ?string
    {
        $today = CarbonImmutable::now('UTC');
        [$now, $before] = array_map(fn (CarbonImmutable $day): int => (int) RateLimiter::attempts(self::key('held', $day)), [$today, $today->subDay()]);

        return $now + $before === 0 ? null : 'The daily limit for e-mails from the join, password and activation forms was reached. Not sent today: '
            .$now.'. Not sent yesterday: '.$before.'. Each day starts at 00:00 UTC.';
    }

    private static function key(string $what, CarbonImmutable $day): string
    {
        return LimitKey::for('form-mail-'.$what, $day->format('Y-m-d'));
    }
}
