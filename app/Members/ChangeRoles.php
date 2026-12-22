<?php

namespace App\Members;

use App\Enums\Role;
use App\Events\AdminRoleChanged;
use App\Models\MemberAdminLog;
use App\Models\User;
use App\Models\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Changes a member's roles (R1-15), with every rule in one place:
 * the member role always stays; nobody removes their own admin role; the last admin stays;
 * one person holds the final editor role, so giving it moves it. Every change is logged.
 * A page that shows older rights than the member has now is refused (R1-59).
 */
final class ChangeRoles
{
    public const CHANGED = 'The rights changed meanwhile. This page shows them as they are now. Please check them and save again.';

    /**
     * @param  list<Role>  $wanted  the roles to hold besides member
     * @param  list<Role>|null  $shown  the roles the page showed when it was opened, or null when that is not known
     * @return array{given: list<Role>, removed: list<Role>, movedFrom: ?User}
     */
    public function __invoke(User $actor, User $member, array $wanted, ?array $shown = null): array
    {
        return DB::transaction(function () use ($actor, $member, $wanted, $shown) {
            // Lock the rows that the safeguards count, so two admins cannot undo each other at once.
            UserRole::whereIn('role', [Role::Admin->value, Role::FinalEditor->value])->lockForUpdate()->get();
            // Then the member, in the order of EndMembership: a membership that ended a moment ago gets no role.
            $locked = User::query()->whereKey($member->id)->lockForUpdate()->first();
            abort_unless($locked !== null && $locked->isApproved(), 404);
            // The admin may have lost the role after this request began (R1-44).
            abort_unless(User::query()->whereKey($actor->id)->whereNotNull('approved_at')->whereHas('roles', fn ($q) => $q->where('role', Role::Admin->value))->exists(), 403);

            $wanted = array_values(array_unique(array_filter($wanted, fn (Role $role) => $role !== Role::Member), SORT_REGULAR));
            $held = $member->roles()->get()->map(fn (UserRole $r) => $r->role)->reject(fn (Role $role) => $role === Role::Member)->values()->all();
            if ($shown !== null && self::names($shown) !== self::names($held)) {
                throw new DecisionException(self::CHANGED);
            }

            $give = array_values(array_filter($wanted, fn (Role $role) => ! in_array($role, $held, true)));
            $remove = array_values(array_filter($held, fn (Role $role) => ! in_array($role, $wanted, true)));

            if (in_array(Role::Admin, $remove, true)) {
                if ($actor->is($member)) {
                    throw new DecisionException('You cannot remove your own admin role. Ask another admin to do it.');
                }
                $otherAdmins = User::whereNotNull('approved_at')->whereKeyNot($member->id)
                    ->whereHas('roles', fn ($q) => $q->where('role', Role::Admin->value))->count();
                if ($otherAdmins === 0) {
                    throw new DecisionException('The platform needs at least one admin. Give the role to someone else first.');
                }
            }

            $movedFrom = null;
            if (in_array(Role::FinalEditor, $give, true)) {
                $movedFrom = User::whereKeyNot($member->id)->whereHas('roles', fn ($q) => $q->where('role', Role::FinalEditor->value))->first();
                if ($movedFrom !== null) {
                    $movedFrom->roles()->where('role', Role::FinalEditor->value)->delete();
                    MemberAdminLog::write(MemberAdminLog::ROLE_REMOVED, $actor->id, $movedFrom->id, Role::FinalEditor->value);
                }
            }

            foreach ($give as $role) {
                $member->roles()->create(['role' => $role]);
                MemberAdminLog::write(MemberAdminLog::ROLE_GIVEN, $actor->id, $member->id, $role->value);
            }
            foreach ($remove as $role) {
                $member->roles()->where('role', $role->value)->delete();
                MemberAdminLog::write(MemberAdminLog::ROLE_REMOVED, $actor->id, $member->id, $role->value);
            }

            // The alert goes out after the commit (R1-38). A refused change threw above, so nothing is sent.
            foreach ([[Role::Admin, $give, true], [Role::Admin, $remove, false]] as [$admin, $list, $given]) {
                if (in_array($admin, $list, true)) {
                    AdminRoleChanged::dispatch($member->id, $actor->id, $given, CarbonImmutable::now('UTC'));
                }
            }

            // Every member keeps the member role.
            $member->giveRole(Role::Member);
            $member->unsetRelation('roles');

            return ['given' => $give, 'removed' => $remove, 'movedFrom' => $movedFrom];
        });
    }

    /** @param  array<Role>  $roles @return list<string> the role names besides member, in a fixed order */
    private static function names(array $roles): array
    {
        $names = array_unique(array_map(fn (Role $role) => $role->value, array_filter($roles, fn (Role $role) => $role !== Role::Member)));
        sort($names);

        return $names;
    }
}
