<?php

namespace App\Teaching;

use App\Models\LectureProposal;
use Illuminate\Support\Str;

/**
 * The private link of a proposal (R3-14): "My lectures" opens from it without an account. Only the sha256 of the
 * token is stored. The token exists in memory between issue() and the e-mail; it is never logged, flashed, put in
 * the session, shown on a page or passed to a queued job. Issuing a new token overwrites the hash, so the old link
 * stops working at once (used by the later tasks that renew a link).
 */
final class ProposalLink
{
    /** What a token looks like: 48 letters and digits. */
    public const TOKEN_PATTERN = '[A-Za-z0-9]{48}';

    /** Makes a new token for the proposal, stores its hash, and returns the token. */
    public static function issue(LectureProposal $proposal): string
    {
        $token = Str::random(48);
        $proposal->forceFill(['token_hash' => hash('sha256', $token)])->save();

        return $token;
    }

    /** The proposal a token belongs to, or null for a wrong token or anything of the wrong shape. */
    public static function find(#[\SensitiveParameter] string $token): ?LectureProposal
    {
        if (preg_match('/\A'.self::TOKEN_PATTERN.'\z/', $token) !== 1) {
            return null;
        }

        $hash = hash('sha256', $token);
        $proposal = LectureProposal::where('token_hash', $hash)->first();

        return $proposal !== null && hash_equals((string) $proposal->token_hash, $hash) ? $proposal : null;
    }

    /** The address for the e-mail: on the configured host, never on the host of the request. */
    public static function url(#[\SensitiveParameter] string $token): string
    {
        return rtrim((string) config('app.url'), '/').'/teaching/my-lectures/'.$token;
    }
}
