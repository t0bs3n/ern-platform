<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\LectureProposal;
use App\Models\User;
use App\Teaching\ProposalLink;

/** Helpers for the tests of "My lectures" (R3-15). All people are invented. */
trait MakesMyLectures
{
    /** @return array{LectureProposal, string} The proposal and its private token. */
    private function proposalWithToken(array $attrs = []): array
    {
        $proposal = LectureProposal::factory()->create($attrs);

        return [$proposal, ProposalLink::issue($proposal)];
    }

    /** A signed-in user who holds the given roles but not the member role. */
    private function withoutMemberRole(Role ...$roles): User
    {
        $factory = User::factory();
        // Admins in tests sign in with two-factor, as on the live site.
        $user = (in_array(Role::Admin, $roles, true) ? $factory->withTwoFactor() : $factory)->create();
        $user->roles()->delete();
        $user->unsetRelation('roles');
        foreach ($roles as $role) {
            $user->giveRole($role);
        }

        return $user;
    }

    /** @return array<string, string> A valid revision. */
    private function revision(array $override = []): array
    {
        return $override + [
            'title' => 'A revised invented lecture', 'description' => 'A revised invented description.', 'level' => 'Bachelor',
            'format' => 'Other', 'outcomes' => 'Revised outcomes.', 'materials_offer' => 'Revised materials.', 'support_wish' => 'Revised support.',
        ];
    }

    private function snapshotOf(LectureProposal $proposal): array
    {
        return $proposal->fresh()->getAttributes();
    }
}
