<?php

namespace App\Members;

use App\Enums\Role;
use App\Models\MemberAdminLog;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * An admin ends a membership (R1-31, SEC-09). The board decides outside the platform.
 * Refused while the member holds the admin or final editor role. One transaction; one log line with ids only.
 */
final class EndMembership
{
    public function __construct(private readonly AnonymizeMember $anonymize, private readonly ErasureList $erasures) {}

    public function __invoke(User $admin, User $member): void
    {
        $lineMayExist = false;
        try {
            DB::transaction(function () use ($admin, $member, &$lineMayExist) {
                // First, before any lock or change: a missing or wrong key stops everything here.
                $this->erasures->assertUsable(forWriting: true);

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

                // Last, while the changes are still uncommitted: if the line cannot be written, everything
                // rolls back, so a membership never ends without a line on the list (R1-32).
                // Set before the call, so that a failure part-way through the write counts too.
                $lineMayExist = true;
                $this->erasures->append($locked, now());
            });
        } catch (\Throwable $e) {
            if ($lineMayExist) {
                // The commit itself failed after the line was written: cancel the line, so that a restore
                // does not end a member whose ending never happened.
                try {
                    $this->erasures->withdraw($member, now());
                } catch (\Throwable) {
                    Log::warning('A line of the list of ended memberships could not be withdrawn.');
                }
            }

            throw $e instanceof ErasureListException ? new DecisionException($e->getMessage(), previous: $e) : $e;
        }
    }
}
