<?php

namespace App\Members;

use App\Enums\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The members who hold any role beyond "Member" (R1-32, every role since R1-83). A restore compares them before and after, so a role
 * that came back or went missing is noticed. Ids and role words only.
 */
final class PrivilegedRoles
{
    /** @return list<string> */
    public static function watched(): array
    {
        return array_values(array_map(fn (Role $role) => $role->value, array_filter(Role::cases(), fn (Role $role) => $role !== Role::Member)));
    }

    /**
     * Member id => the watched roles, sorted and joined by commas.
     *
     * @return array<int, string>
     */
    public static function snapshot(): array
    {
        // After a failed restore the database can be empty: restoring the safety copy must still work.
        if (! Schema::hasTable('user_roles')) {
            return [];
        }
        $found = [];
        foreach (DB::table('user_roles')->whereIn('role', self::watched())->get(['user_id', 'role']) as $row) {
            $found[(int) $row->user_id][] = $row->role;
        }
        $snapshot = [];
        foreach ($found as $id => $roles) {
            sort($roles);
            $snapshot[$id] = implode(',', array_unique($roles));
        }
        ksort($snapshot);

        return $snapshot;
    }

    /**
     * @param  array<int, string>  $before
     * @param  array<int, string>  $after
     * @return array<int, array{before: string, after: string}>
     */
    public static function compare(array $before, array $after): array
    {
        $differences = [];
        $ids = array_unique([...array_keys($before), ...array_keys($after)]);
        sort($ids);
        foreach ($ids as $id) {
            $was = $before[$id] ?? '';
            $now = $after[$id] ?? '';
            if ($was !== $now) {
                $differences[$id] = ['before' => $was, 'after' => $now];
            }
        }

        return $differences;
    }
}
