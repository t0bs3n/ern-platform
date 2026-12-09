<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\Assembly;
use App\Models\AssemblyVote;
use App\Models\User;
use Tests\Feature\Assembly\MakesAssemblies;

/** Shared helpers of the R8-12 tests: an invented admin and the addresses of one assembly's votes. */
trait VoteTestHelpers
{
    use MakesAssemblies;

    private User $admin;

    protected function setUpAdmin(): void
    {
        $this->admin = User::factory()->withRoles(Role::Admin)->create();
    }

    protected function base(Assembly $assembly): string
    {
        return '/admin/assembly/'.$assembly->id.'/votes';
    }

    protected function path(Assembly $assembly, AssemblyVote $vote, string $tail = ''): string
    {
        return $this->base($assembly).'/'.$vote->id.$tail;
    }

    /** @param  array<string, mixed>  $values */
    protected function addQuestion(Assembly $assembly, array $values = []): AssemblyVote
    {
        $this->actingAs($this->admin)->post($this->base($assembly).'/new', $values + ['kind' => 'question', 'title' => 'Do you approve the invented budget?', 'topic' => 'general'])->assertSessionHasNoErrors();

        return AssemblyVote::query()->latest('id')->firstOrFail();
    }

    /** @param  array<string, mixed>  $values */
    protected function addElection(Assembly $assembly, array $values = []): AssemblyVote
    {
        $this->actingAs($this->admin)->post($this->base($assembly).'/new', $values + ['kind' => 'election', 'title' => 'Board (invented)', 'places' => 2])->assertSessionHasNoErrors();

        return AssemblyVote::query()->latest('id')->firstOrFail();
    }

    protected function named(string $first, string $last, string $kind = 'ordinary'): User
    {
        return User::factory()->{$kind}()->create(['first_name' => $first, 'last_name' => $last]);
    }
}
