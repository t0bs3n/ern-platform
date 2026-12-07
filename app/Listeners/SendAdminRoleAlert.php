<?php

namespace App\Listeners;

use App\Enums\Role;
use App\Events\AdminRoleChanged;
use App\Mail\AdminRoleAlert;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Tells every admin, and the person, when the admin role is given or removed (R1-38).
 * A failing e-mail never undoes the change: it is logged with ids only and the next one is tried.
 * Laravel finds this listener by itself (event discovery); do not register it a second time.
 */
class SendAdminRoleAlert
{
    public function handle(AdminRoleChanged $event): void
    {
        $member = User::find($event->memberId);
        if ($member === null) {
            return;
        }

        $recipients = User::whereNotNull('approved_at')->whereNull('membership_ended_at')
            ->whereHas('roles', fn ($q) => $q->where('role', Role::Admin->value))
            ->get()->push($member)->unique('id');

        foreach ($recipients as $recipient) {
            try {
                Mail::to($recipient->email)->send(new AdminRoleAlert($member, $event->given, $event->at));
            } catch (\Throwable $e) {
                Log::warning('An admin role alert could not be sent.', [
                    'member' => $member->id, 'recipient' => $recipient->id, 'error' => $e::class,
                ]);
            }
        }
    }
}
