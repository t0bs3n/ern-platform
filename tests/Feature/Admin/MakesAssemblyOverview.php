<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\Assembly;
use App\Models\AssemblyCandidate;
use App\Models\AssemblyVote;
use App\Models\MemberMailing;
use App\Models\MemberMailingFailure;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Tests\Feature\Assembly\MakesAssemblies;

/** Helpers for the tests of the assembly lines on the admin overview (R8-21). Every person, title and institution is invented. */
trait MakesAssemblyOverview
{
    use MakesAssemblies;

    /** The fixed clock of these tests: 10 February 2027, 10:00 UTC (11:00 in Berlin, 05:00 in New York). */
    protected function fixTime(string $now = '2027-02-10 10:00:00'): void
    {
        Carbon::setTestNow(Carbon::parse($now, 'UTC'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse($now, 'UTC'));
    }

    protected function resetTime(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
    }

    protected function admin(): User
    {
        // Approved long ago, so that the admin is not a member who joined after an invitation went out.
        return User::factory()->withRoles(Role::Admin)->create(['approved_at' => now()->subDays(100)]);
    }

    protected function overview(User $user)
    {
        return $this->actingAs($user)->get('/admin');
    }

    /** An assembly whose Berlin date is today plus `$days`, at 18:00. */
    protected function ahead(int $days, string $status = Assembly::DRAFT, string $title = 'Invented Assembly', array $attributes = []): Assembly
    {
        return $this->assembly($status, CarbonImmutable::now('Europe/Berlin')->addDays($days)->format('Y-m-d').' 18:00', 'Europe/Berlin', ['title' => $title] + $attributes);
    }

    /** An invitation mailing of an assembly, linked both ways, in the given status. */
    protected function invitation(Assembly $assembly, string $status = MemberMailing::SENT, array $attributes = []): MemberMailing
    {
        $mailing = (new MemberMailing)->fill(['subject' => 'Invitation (invented)', 'body' => 'Words'])->forceFill($attributes + [
            'kind' => MemberMailing::KIND_INVITATION, 'assembly_id' => $assembly->id, 'status' => $status,
            'started_at' => now()->subDays(2), 'finished_at' => $status === MemberMailing::SENT ? now()->subDay() : null,
        ]);
        $mailing->save();
        $assembly->forceFill(['invitation_mailing_id' => $mailing->id])->save();

        return $mailing;
    }

    /** An e-mail to all members in the given status; a paused one has been paused for `$pausedMinutes`. */
    protected function general(string $status = MemberMailing::SENDING, ?int $pausedMinutes = null): MemberMailing
    {
        $mailing = (new MemberMailing)->fill(['subject' => 'News (invented)', 'body' => 'Words'])->forceFill([
            'kind' => MemberMailing::KIND_GENERAL, 'status' => $status, 'started_at' => now()->subHour(),
            'paused_at' => $pausedMinutes === null ? null : now()->subMinutes($pausedMinutes),
        ]);
        $mailing->save();

        return $mailing;
    }

    /** A member the invitation could not reach by e-mail. */
    protected function failure(MemberMailing $mailing, string $reason = MemberMailingFailure::UNUSABLE): User
    {
        $member = User::factory()->ordinary()->create(['approved_at' => now()->subDays(100)]);
        MemberMailingFailure::query()->insert(['mailing_id' => $mailing->id, 'user_id' => $member->id, 'reason' => $reason]);

        return $member;
    }

    /** An election of an assembly with one candidate with the given outcome, in the given status. */
    protected function electionWith(Assembly $assembly, string $voteStatus, ?string $outcome = AssemblyCandidate::ELECTED, array $attributes = []): AssemblyVote
    {
        $vote = $this->vote($assembly, $voteStatus, ['kind' => AssemblyVote::ELECTION] + $attributes);
        $candidate = $this->candidate($vote, null, 'Ada Alpha (example)');
        $candidate->forceFill(['outcome' => $outcome])->save();

        return $vote;
    }

    /** An ended assembly `$daysAgo` days after its end, with a confirmed board election and an elected candidate. */
    protected function endedWithBoard(int $daysAgo, string $title = 'Ended Assembly'): Assembly
    {
        $assembly = $this->ahead(-$daysAgo - 1, Assembly::ENDED, $title, ['ended_at' => now()->subDays($daysAgo), 'opened_at' => now()->subDays($daysAgo)->subHours(3)]);
        $this->electionWith($assembly, AssemblyVote::CONFIRMED, AssemblyCandidate::ELECTED, ['board_part' => 'whole']);

        return $assembly;
    }
}
