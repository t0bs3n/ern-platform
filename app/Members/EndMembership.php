<?php

namespace App\Members;

use App\Enums\Role;
use App\Models\MemberAdminLog;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Support\Facades\DB;

/**
 * An admin ends a membership (R1-31, SEC-09). The board decides outside the platform.
 * Refused while the member holds the admin or final editor role. One transaction; one log line with ids only.
 */
final class EndMembership
{
    public function __construct(private readonly AnonymizeMember $anonymize) {}

    public function __invoke(User $admin, User $member): void
    {
        DB::transaction(function () use ($admin, $member) {
            // Lock the rows that the safeguards count, as ChangeRoles does.
            UserRole::whereIn('role', [Role::Admin->value, Role::FinalEditor->value])->lockForUpdate()->get();

            $locked = User::whereKey($member->id)->lockForUpdate()->first();
            if ($locked === null || ! $locked->isApproved()) {
                throw new DecisionException('This membership has already ended.');
            }
            if ($locked->hasRole(Role::Admin, Role::FinalEditor)) {
                throw new DecisionException('Give the role to someone else first.');
            }

            ($this->anonymize)($locked, now());
            MemberAdminLog::write(MemberAdminLog::MEMBERSHIP_ENDED, $admin->id, $locked->id);
        });
    }
}
