<?php

namespace App\Members;

use App\Enums\Role;
use App\Models\MemberAdminLog;
use App\Models\MembershipDecision;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * An admin ends a membership (R1-31, SEC-09). The member has left (statutes § 6), by the platform request or by letter or e-mail; the board confirms.
 * Refused while the member holds the admin or final editor role. One transaction; one log line with ids only.
 */
final class EndMembership
{
    public function __construct(private readonly AnonymizeMember $anonymize, private readonly ErasureList $erasures) {}

    public function __invoke(User $admin, User $member): void
    {
        // One moment for the whole ending: the list day and the board term day must come from the same instant.
        $at = now();
        $lineMayExist = false;
        $applications = [];
        try {
            DB::transaction(function () use ($admin, $member, $at, &$lineMayExist, &$applications) {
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

                // A backup from before the approval still holds the application (R1-65).
                $applications = MembershipDecision::query()->where('member_id', $locked->id)->where('decision', MembershipDecision::APPROVED)
                    ->whereNotNull('agreed_at')->orderBy('id')->get(['id', 'application_id', 'agreed_at'])
                    ->map(fn (MembershipDecision $row) => $this->erasures->applicationHash((int) $row->application_id, $row->agreed_at))->filter()->values()->all();

                ($this->anonymize)($locked, $at);
                MemberAdminLog::write(MemberAdminLog::MEMBERSHIP_ENDED, $admin->id, $locked->id);

                // Last, while the changes are still uncommitted: if the line cannot be written, everything
                // rolls back, so a membership never ends without a line on the list (R1-32).
                // Set before the call, so that a failure part-way through the write counts too.
                $lineMayExist = true;
                $this->erasures->append($locked, $at, $applications);
            });
        } catch (\Throwable $e) {
            if ($lineMayExist && $this->notEnded($member->id)) {
                // The commit itself failed after the line was written: cancel the line, so that a restore
                // does not end a member whose ending never happened.
                try {
                    $this->erasures->withdraw($member, $at, $applications);
                } catch (\Throwable) {
                    Log::warning('A line of the list of ended memberships could not be withdrawn.');
                }
            }

            throw $e instanceof ErasureListException ? new DecisionException($e->getMessage(), previous: $e) : $e;
        }
    }

    /**
     * Read fresh, after the failure: did the ending reach the database after all (a commit that reported an
     * error but went through)? Then the line must stay. If it cannot be read, nothing is withdrawn.
     */
    private function notEnded(int $id): bool
    {
        foreach ([false, true] as $reconnect) {
            try {
                if ($reconnect) {
                    DB::reconnect();
                }

                return DB::table('users')->where('id', $id)->value('membership_ended_at') === null;
            } catch (\Throwable) {
                // Try once more on a new connection.
            }
        }
        Log::warning('The state of an ending could not be read. Its line on the list of ended memberships was kept.');

        return false;
    }
}
