<?php

namespace App\Listeners;

use App\Auth\Permissions;
use App\Models\TeamSignIn;
use App\Models\User;
use App\Support\LimitKey;
use Illuminate\Auth\Events\Login;

/**
 * Records a sign-in of an account with any role beyond member (R1-38): member id, time and a keyed hash
 * of the network. Plain members are not recorded. Failed sign-ins are not recorded (the limits count them).
 * Laravel finds this listener by itself (event discovery); do not register it a second time.
 */
class RecordTeamSignIn
{
    public function handle(Login $event): void
    {
        $user = $event->user;
        if (! $user instanceof User || ! $user->hasRole(...Permissions::GATES['open-admin-area'])) {
            return;
        }

        TeamSignIn::write($user->id, LimitKey::hash('team-sign-in', LimitKey::network(request())));
    }
}
