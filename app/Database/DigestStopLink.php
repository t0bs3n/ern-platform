<?php

namespace App\Database;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The key of the one-click stop link in a saved-search e-mail (R6-07). One row per e-mail sent: the member and the time, and the
 * sha256 of a 48-character token. The token exists only inside that e-mail: never log, flash, queue, cache or print it.
 *
 * A query-builder class and no Eloquent model on purpose: nothing else reads the table, and a model would only be a second way in.
 */
final class DigestStopLink
{
    /** The shape of a token; also the route pattern, so a wrong shape is the site's normal 404. */
    public const TOKEN_PATTERN = '[A-Za-z0-9]{48}';

    /** A link works for 180 days after its e-mail was sent. R6-09 deletes the rows after the same time. */
    public const KEEP_DAYS = 180;

    /**
     * Makes the link of one e-mail and returns its token. R6-08 calls this inside the transaction that sends the e-mail (the member
     * row locked), so a failed e-mail rolls the row back.
     */
    public static function issue(User $user): string
    {
        $token = Str::random(48);
        DB::table('digest_stop_links')->insert([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $token),
            'created_at' => now(),
        ]);

        return $token;
    }

    /**
     * The member a token belongs to. Null for a wrong shape (no query at all), an unknown or old token (older than KEEP_DAYS) and a
     * member whose membership ended: all the same answer.
     */
    public static function find(#[\SensitiveParameter] string $token): ?User
    {
        if (preg_match('/\A'.self::TOKEN_PATTERN.'\z/', $token) !== 1) {
            return null;
        }
        $hash = hash('sha256', $token);
        $row = DB::table('digest_stop_links')
            ->where('token_hash', $hash)
            ->where('created_at', '>', now()->subDays(self::KEEP_DAYS))
            ->first();
        if ($row === null || ! hash_equals($row->token_hash, $hash)) {
            return null;
        }
        $user = User::find($row->user_id);

        return $user === null || $user->membership_ended_at !== null ? null : $user;
    }

    /**
     * Deletes the rows whose link no longer works: the exact complement of find() (created_at on or before now minus KEEP_DAYS), so
     * no row goes while its link still works and none stays that does not. Returns the number (R6-09).
     */
    public static function deleteOld(CarbonImmutable $now): int
    {
        return DB::table('digest_stop_links')->where('created_at', '<=', $now->subDays(self::KEEP_DAYS))->delete();
    }

    /** The address in the e-mail: built from the configured site address, never from the request. */
    public static function url(#[\SensitiveParameter] string $token): string
    {
        return rtrim((string) config('app.url'), '/').'/saved/stop-emails/'.$token;
    }
}
