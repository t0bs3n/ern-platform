<?php

namespace App\Conference;

use App\Models\Submission;
use Illuminate\Support\Str;

/**
 * The private link of a submission (R5-02), a copy of App\Teaching\ProposalLink: the draft and the submission page open from it
 * without an account. Only the sha256 of the token is stored. The token exists in memory between issue() and the e-mail; it is
 * never logged, flashed, put in the session, shown on a page or passed to a queued job. Issuing a new token overwrites the hash,
 * so the old link stops working at once (R5-06, R5-11, R5-13). The headers and the session rule belong to the route (R5-04).
 */
final class SubmissionLink
{
    /** What a token looks like: 48 letters and digits. */
    public const TOKEN_PATTERN = '[A-Za-z0-9]{48}';

    /** Makes a new token for the submission, stores its hash (this is also the first insert), and returns the token. */
    public static function issue(Submission $submission): string
    {
        $token = Str::random(48);
        $submission->forceFill(['token_hash' => hash('sha256', $token)])->save();

        return $token;
    }

    /** The submission a token belongs to, or null for a wrong token or anything of the wrong shape (no query then). */
    public static function find(#[\SensitiveParameter] string $token): ?Submission
    {
        if (preg_match('/\A'.self::TOKEN_PATTERN.'\z/', $token) !== 1) {
            return null;
        }

        $hash = hash('sha256', $token);
        $submission = Submission::where('token_hash', $hash)->first();

        return $submission !== null && hash_equals((string) $submission->token_hash, $hash) ? $submission : null;
    }

    /** The address for the e-mail: on the configured host, never on the host of the request. */
    public static function url(#[\SensitiveParameter] string $token): string
    {
        return rtrim((string) config('app.url'), '/').'/submissions/'.$token;
    }
}
