<?php

namespace Tests\Support;

use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceAbstractClaim;
use App\Models\User;

/** Invented members, abstracts and author claims for the R4-35 tests. Names are invented, institutions end in "(example)". */
trait MakesClaims
{
    protected Conference $conference;

    protected function makeConference(string $slug = 'claimconf', string $status = Conference::PAST): Conference
    {
        return Conference::factory()->create(['slug' => $slug, 'name' => strtoupper($slug), 'status' => $status, 'start_date' => '2026-11-03', 'end_date' => '2026-11-05']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<string>|null  $authors
     */
    protected function makeAbstract(Conference $conference, string $title = 'An invented claim title', ?array $authors = ['Anna Berg', 'Carl Dahl'], string $status = ConferenceAbstract::PUBLISHED, array $attributes = []): ConferenceAbstract
    {
        $abstract = ConferenceAbstract::factory()->make(['title' => $title, 'authors' => $authors ?? []] + $attributes);
        $abstract->conference_id = $conference->id;
        $abstract->status = $status;
        $abstract->save();

        return $abstract;
    }

    /** @param array<string, mixed> $attributes */
    protected function makeMember(array $attributes = []): User
    {
        return User::factory()->create($attributes);
    }

    protected function makeListedMember(string $first = 'Wren', string $last = 'Alderidge'): User
    {
        return User::factory()->create(['first_name' => $first, 'last_name' => $last, 'listed_in_directory' => true]);
    }

    /** A claim written the way the rules write it, whatever its state. */
    protected function makeClaim(User $member, ConferenceAbstract $abstract, int $position = 0, string $status = ConferenceAbstractClaim::OPEN, ?string $note = null): ConferenceAbstractClaim
    {
        $confirmed = $status === ConferenceAbstractClaim::CONFIRMED;
        $claim = new ConferenceAbstractClaim;
        $claim->forceFill([
            'conference_abstract_id' => $abstract->id,
            'user_id' => $member->id,
            'author_position' => $position,
            'author_name' => (string) $abstract->authors[$position],
            'note' => $note,
            'status' => $status,
            'confirmed_position' => $confirmed ? $position : null,
            'refusal_reason' => $status === ConferenceAbstractClaim::REFUSED ? 'Not enough to go on.' : null,
            'decided_at' => $status === ConferenceAbstractClaim::OPEN ? null : now(),
        ])->save();

        return $claim;
    }
}
