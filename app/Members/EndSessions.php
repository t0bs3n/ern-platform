<?php

namespace App\Members;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Ends the sessions of one member (R1-30; R1-31 uses it for an ended membership).
 * Deletes the member's rows in the session table, except the given one, and gives a new remember token.
 * A row written again by a request that was already running is still caught by AuthenticateSession,
 * because the callers also change the password hash. Two-factor setup (R1-56) does not: there a request that is already
 * running ends, and its session row is only updated, never written anew, so the session is gone after it.
 */
final class EndSessions
{
    /** Returns the number of session rows deleted. */
    public function forUser(User $user, ?string $except = null): int
    {
        $user->forceFill(['remember_token' => Str::random(60)])->save();

        if (config('session.driver') !== 'database') {
            return 0;
        }

        return DB::connection(config('session.connection'))
            ->table(config('session.table', 'sessions'))
            ->where('user_id', $user->getKey())
            ->when($except !== null, fn ($query) => $query->where('id', '!=', $except))
            ->delete();
    }
}
