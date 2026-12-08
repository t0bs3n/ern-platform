<?php

namespace App\Teaching;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who may be the ERN owner of a proposal (R3-17): approved people whose membership has not ended and who hold the
 * lecture team or the admin role. The select and the server check use the same query, so a posted id is
 * tested against the rule, whatever the form offered.
 */
final class ProposalOwners
{
    /** @return Builder<User> */
    public static function query(): Builder
    {
        return User::query()->whereNotNull('approved_at')->whereNull('membership_ended_at')
            ->whereHas('roles', fn ($q) => $q->whereIn('role', [Role::LectureTeam->value, Role::Admin->value]))
            ->orderBy('last_name')->orderBy('first_name')->orderBy('id');
    }

    public static function isAllowed(int $id): bool
    {
        return self::query()->whereKey($id)->exists();
    }
}
