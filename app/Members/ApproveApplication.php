<?php

namespace App\Members;

use App\Enums\Role;
use App\Models\MemberAdminLog;
use App\Models\MembershipApplication;
use App\Models\MembershipDecision;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Approves an application (R1-10): creates the approved member with the member role,
 * logs the decision and deletes the application, whose details now live on the member.
 * The admin chooses the kind of membership (R8-01), and the choice is logged. The city is kept too, but only the member and the admins see it, never the directory.
 */
final class ApproveApplication
{
    public function __invoke(MembershipApplication $application, User $decider, MembershipKind $kind): User
    {
        return DB::transaction(function () use ($application, $decider, $kind) {
            $application = MembershipApplication::whereKey($application->id)->lockForUpdate()->first();

            if ($application === null || $application->status !== MembershipApplication::OPEN) {
                throw new DecisionException('This application was already decided.');
            }
            if (User::where('email', $application->email)->exists()) {
                throw new DecisionException('This e-mail address already belongs to a member. The application stays open.');
            }

            $member = new User([
                'first_name' => $application->first_name,
                'last_name' => $application->last_name,
                'email' => $application->email,
                'institution' => $application->institution,
                'country' => $application->country,
                'city' => $application->city,
                'career_stage' => $application->career_stage,
                'interests' => $application->interests,
                'discord_name' => $application->discord_name,
                'listed_in_directory' => false,
            ]);
            $member->slug = User::uniqueSlug($application->first_name, $application->last_name);
            try {
                $member->forceFill(['password' => null, 'approved_at' => now(), 'membership_kind' => $kind])->save();
            } catch (UniqueConstraintViolationException $e) {
                // Two approvals at the same moment: of one address, or of two people with one name.
                // Only the database's own message names the index; the full message lists every column.
                $reason = (string) ($e->errorInfo[2] ?? '');
                throw new DecisionException(str_contains($reason, 'users_email_unique') || str_contains($reason, 'users.email')
                    ? 'This e-mail address already belongs to a member. The application stays open.'
                    : 'Someone approved another application at the same moment. Please try again.');
            }
            $member->giveRole(Role::Member);

            $decision = new MembershipDecision;
            $decision->forceFill([
                'application_id' => $application->id,
                'decision' => MembershipDecision::APPROVED,
                'decided_by' => $decider->id,
                'member_id' => $member->id,
                'applied_at' => $application->created_at->toDateString(),
                'agreed_at' => $application->agreed_at,
            ])->save();

            MemberAdminLog::write(MemberAdminLog::KIND_SET, $decider->id, $member->id, null, $kind->value);

            $application->delete();

            return $member;
        });
    }
}
