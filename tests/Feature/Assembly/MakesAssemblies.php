<?php

namespace Tests\Feature\Assembly;

use App\Models\Assembly;
use App\Models\AssemblyAttendance;
use App\Models\AssemblyCandidate;
use App\Models\AssemblyVote;
use App\Models\User;
use Carbon\CarbonImmutable;

/** Invented assemblies for the tests of release 8: a local date and time in a zone, any status. Filled with forceFill, as the app does. */
trait MakesAssemblies
{
    /** @param  array<string, mixed>  $attributes */
    protected function assembly(string $status = Assembly::INVITED, string $local = '2027-03-12 18:00', string $zone = 'Europe/Berlin', array $attributes = []): Assembly
    {
        $assembly = (new Assembly)->forceFill($attributes + [
            'title' => 'Invented General Assembly', 'format' => Assembly::IN_PERSON, 'timezone' => $zone,
            'starts_at' => CarbonImmutable::parse($local, $zone)->utc(), 'place' => 'Invented hall, Example Street 1',
            'agenda' => "Welcome\nReports\nElections", 'status' => $status,
        ]);
        $assembly->save();

        return $assembly;
    }

    /** An invented vote: a question by default, an election with `kind` => election and `places`. Filled with forceFill. */
    protected function vote(Assembly $assembly, string $status = AssemblyVote::OPEN, array $attributes = []): AssemblyVote
    {
        $election = ($attributes['kind'] ?? AssemblyVote::QUESTION) === AssemblyVote::ELECTION;
        $vote = (new AssemblyVote)->forceFill($attributes + [
            'assembly_id' => $assembly->id, 'position' => 1, 'kind' => AssemblyVote::QUESTION, 'topic' => 'general',
            'title' => $election ? 'Board (invented)' : 'Do you approve the invented budget?', 'places' => $election ? 2 : null,
            'majority' => 'simple', 'status' => $status,
        ]);
        $vote->save();

        return $vote;
    }

    /** An unopposed election (R8-31): a question with topic election, one place and one candidate row. The title is the office. */
    protected function unopposed(Assembly $assembly, string $status = AssemblyVote::OPEN, ?User $member = null, string $name = 'Ada Alpha (example)', array $attributes = []): AssemblyVote
    {
        $vote = $this->vote($assembly, $status, $attributes + ['topic' => 'election', 'title' => 'Auditor (example)', 'places' => 1]);
        $this->candidate($vote, $member, $name, 1);

        return $vote;
    }

    /** A candidate of an election, linked to an account when one is given. */
    protected function candidate(AssemblyVote $vote, ?User $member = null, string $name = 'Invented Candidate', int $position = 1): AssemblyCandidate
    {
        $candidate = (new AssemblyCandidate)->forceFill(['vote_id' => $vote->id, 'user_id' => $member?->id, 'name' => $name, 'position' => $position]);
        $candidate->save();

        return $candidate;
    }

    /** Puts a member on the attendance list of an assembly, as a check-in does. */
    protected function attend(Assembly $assembly, User $member): AssemblyAttendance
    {
        $row = (new AssemblyAttendance)->forceFill([
            'assembly_id' => $assembly->id, 'user_id' => $member->id, 'name' => $member->full_name,
            'kind' => $member->membership_kind?->value, 'checked_in_at' => now(),
        ]);
        $row->save();

        return $row;
    }

    /** An invented ordinary member who is present at the assembly. */
    protected function voter(Assembly $assembly, array $attributes = []): User
    {
        $member = User::factory()->ordinary()->create($attributes);
        $this->attend($assembly, $member);

        return $member;
    }
}
