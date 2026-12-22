<?php

namespace App\Assembly;

use App\Members\MailingRecipients;
use App\Models\Assembly;
use App\Models\AssemblyCandidate;
use App\Models\AssemblyVote;
use App\Models\MemberMailing;
use App\Models\MemberMailingFailure;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The assembly lines of "Needs attention" on the admin overview (R8-21). Read only: nothing is stored, so a line goes when
 * its cause goes (the same rule as `App\Teaching\TeachingAttention`). The caller checks the gates: `memberLines()` is for
 * `manage-members`, `assemblyLines()` for `run-assembly`.
 *
 * A line holds a count or an assembly title, never the name of a member or a candidate, an address, or a count per answer.
 * The queries never read the voter or ballot tables: the candidate table is read for the outcome word only.
 */
final class AssemblyAttention
{
    /** The kinds line and the writing line show while an assembly is a draft or invited; the invite-by line from this many days ahead. */
    public const INVITE_FROM_DAYS = 30;

    /** A paused mailing is reported after this many minutes without a break. */
    public const PAUSE_MINUTES = 30;

    /** The signed minutes are asked for this many days after the end. */
    public const MINUTES_AFTER_DAYS = 30;

    /** The board list line stays this many days after the end. */
    public const BOARD_LIST_DAYS = 30;

    private const OWNER = 'Admin';

    /**
     * @return list<array{text: string, owner: string, action: string, url: string}>
     */
    public function memberLines(CarbonInterface $now): array
    {
        return [
            ...$this->generalPaused($now),
            ...$this->kindsNotSet(),
            ...$this->invitedInWriting(),
        ];
    }

    /**
     * @return list<array{text: string, owner: string, action: string, url: string}>
     */
    public function assemblyLines(CarbonInterface $now): array
    {
        return [
            ...$this->invitationPaused($now),
            ...$this->lateInvitation(),
            ...$this->invitationStopped(),
            ...$this->notStarted($now),
            ...$this->resultWaits(),
            ...$this->inviteBy($now),
            ...$this->minutesMissing($now),
            ...$this->boardListWaits($now),
        ];
    }

    /** @return list<array{text: string, owner: string, action: string, url: string}> */
    private function generalPaused(CarbonInterface $now): array
    {
        $lines = [];
        foreach ($this->pausedMailings(MemberMailing::KIND_GENERAL, $now) as $mailing) {
            $lines[] = $this->line('An e-mail to all members has paused for more than '.self::PAUSE_MINUTES.' minutes', 'Open the e-mail', route('admin.members.mailings.edit', $mailing->id));
        }

        return $lines;
    }

    /** @return list<array{text: string, owner: string, action: string, url: string}> */
    private function kindsNotSet(): array
    {
        if (! Assembly::query()->whereIn('status', [Assembly::DRAFT, Assembly::INVITED])->exists()) {
            return [];
        }
        // The rule of the member list filter "Kind not set", so that the number matches the list the button opens.
        $n = User::query()->whereNotNull('approved_at')->whereNull('membership_kind')->count();
        if ($n === 0) {
            return [];
        }

        return [$this->line($n === 1 ? '1 member has no kind of membership set' : $n.' members have no kind of membership set', 'Open the member list', route('admin.members.index', ['kind' => 'not-set']))];
    }

    /** @return list<array{text: string, owner: string, action: string, url: string}> */
    private function invitedInWriting(): array
    {
        $lines = [];
        foreach ($this->assemblies(Assembly::INVITED, ['invitationMailing']) as $assembly) {
            $mailing = $assembly->invitationMailing;
            if ($mailing === null) {
                continue;
            }
            // The count of the page "Invite in writing": the rows of all reasons, and the members approved after the invitation finished.
            $n = MemberMailingFailure::query()->where('mailing_id', $mailing->id)->whereIn('reason', [MemberMailingFailure::BY_POST, MemberMailingFailure::UNUSABLE, MemberMailingFailure::MISSED])->count()
                + (new MailingRecipients)->joinedAfter($mailing)->count();
            if ($n === 0) {
                continue;
            }
            $lines[] = $this->line(($n === 1 ? '1 member is' : $n.' members are').' invited in writing to '.$assembly->title, 'Invite in writing', route('admin.members.by-post'));
        }

        return $lines;
    }

    /** @return list<array{text: string, owner: string, action: string, url: string}> */
    private function invitationPaused(CarbonInterface $now): array
    {
        $lines = [];
        foreach ($this->pausedMailings(MemberMailing::KIND_INVITATION, $now) as $mailing) {
            $assembly = $mailing->assembly;
            if ($assembly === null) {
                continue;
            }
            // The page of an invitation mailing under the e-mails answers 404, so the line opens the assembly.
            $lines[] = $this->line('The invitation to '.$assembly->title.' has paused for more than '.self::PAUSE_MINUTES.' minutes', 'Open the assembly', $this->assemblyUrl($assembly));
        }

        return $lines;
    }

    /** @return list<array{text: string, owner: string, action: string, url: string}> */
    private function lateInvitation(): array
    {
        $lines = [];
        foreach ($this->assemblies(Assembly::INVITED, ['invitationMailing']) as $assembly) {
            if ($assembly->invitationLate()) {
                $lines[] = $this->line('Some invitations to '.$assembly->title.' went out fewer than '.Assembly::INVITATION_DAYS.' days ahead, so it is not properly called', 'Open the assembly', $this->assemblyUrl($assembly));
            }
        }

        return $lines;
    }

    /** @return list<array{text: string, owner: string, action: string, url: string}> */
    private function invitationStopped(): array
    {
        $lines = [];
        foreach ($this->assemblies(Assembly::INVITED, ['invitationMailing']) as $assembly) {
            if ($assembly->invitationStopped()) {
                $lines[] = $this->line('Sending the invitation to '.$assembly->title.' was stopped half way', 'Open the assembly', $this->assemblyUrl($assembly));
            }
        }

        return $lines;
    }

    /** @return list<array{text: string, owner: string, action: string, url: string}> */
    private function notStarted(CarbonInterface $now): array
    {
        $lines = [];
        foreach ($this->assemblies(Assembly::INVITED) as $assembly) {
            if ($assembly->daysAhead($now) < 0) {
                $lines[] = $this->line($assembly->title.' was planned for '.$assembly->dateText().' and was not started', 'Open the assembly', $this->assemblyUrl($assembly));
            }
        }

        return $lines;
    }

    /** @return list<array{text: string, owner: string, action: string, url: string}> */
    private function resultWaits(): array
    {
        $lines = [];
        $assemblies = Assembly::query()->where('status', '!=', Assembly::CANCELED)
            ->withCount(['votes as closed_votes_count' => fn (Builder $q) => $q->where('status', AssemblyVote::CLOSED)])
            ->orderBy('starts_at')->orderBy('id')->get(['id', 'title', 'starts_at', 'timezone']);
        foreach ($assemblies as $assembly) {
            $n = (int) $assembly->closed_votes_count;
            if ($n === 0) {
                continue;
            }
            $lines[] = $this->line($n === 1 ? 'A vote result of '.$assembly->title.' waits for confirmation' : $n.' vote results of '.$assembly->title.' wait for confirmation', 'Open the assembly', $this->assemblyUrl($assembly));
        }

        return $lines;
    }

    /** @return list<array{text: string, owner: string, action: string, url: string}> */
    private function inviteBy(CarbonInterface $now): array
    {
        $lines = [];
        foreach ($this->assemblies(Assembly::DRAFT) as $assembly) {
            $ahead = $assembly->daysAhead($now);
            // 15 days ahead is the last day the invitation may still go out; a draft nearer than that shows nothing.
            if ($ahead >= Assembly::INVITATION_DAYS + 1 && $ahead <= self::INVITE_FROM_DAYS) {
                $last = $assembly->lastInvitationDay()->format('j F Y');
                $lines[] = $this->line('Invite to '.$assembly->title.' by '.$last.' at the latest', 'Open the assembly', $this->assemblyUrl($assembly));
            }
        }

        return $lines;
    }

    /** @return list<array{text: string, owner: string, action: string, url: string}> */
    private function minutesMissing(CarbonInterface $now): array
    {
        $limit = $now->copy()->utc()->subDays(self::MINUTES_AFTER_DAYS)->format('Y-m-d H:i:s');
        $lines = [];
        $assemblies = Assembly::query()->where('status', Assembly::ENDED)->whereNotNull('ended_at')->where('ended_at', '<=', $limit)
            ->where(fn (Builder $q) => $q->whereNull('minutes_path')->orWhere('minutes_path', ''))
            ->orderBy('starts_at')->orderBy('id')->get(['id', 'title', 'starts_at', 'timezone']);
        foreach ($assemblies as $assembly) {
            $lines[] = $this->line('The signed minutes of '.$assembly->title.' are not uploaded yet', 'Open the assembly', $this->assemblyUrl($assembly));
        }

        return $lines;
    }

    /** @return list<array{text: string, owner: string, action: string, url: string}> */
    private function boardListWaits(CarbonInterface $now): array
    {
        $since = $now->copy()->utc()->subDays(self::BOARD_LIST_DAYS)->format('Y-m-d H:i:s');
        $lines = [];
        $assemblies = Assembly::query()->where('status', Assembly::ENDED)->whereNotNull('ended_at')->where('ended_at', '>', $since)
            // A confirmed election with an elected candidate (an unopposed one included), of which none is applied yet.
            ->whereHas('votes', fn (Builder $q) => $q->electsPeople()->where('status', AssemblyVote::CONFIRMED)
                ->whereHas('candidates', fn (Builder $c) => $c->where('outcome', AssemblyCandidate::ELECTED)))
            ->whereDoesntHave('votes', fn (Builder $q) => $q->electsPeople()->whereNotNull('applied_at'))
            ->orderBy('starts_at')->orderBy('id')->get(['id', 'title', 'starts_at', 'timezone']);
        foreach ($assemblies as $assembly) {
            // The board page refuses while a later assembly's result is applied, so the line would promise a step that is closed.
            $later = AssemblyVote::query()->electsPeople()->whereNotNull('applied_at')
                ->whereHas('assembly', fn (Builder $q) => $q->where('starts_at', '>', $assembly->starts_at)->where('status', '!=', Assembly::CANCELED))
                ->exists();
            if ($later) {
                continue;
            }
            // An auditor alone changes no board list (R8-40).
            if (! BoardUpdate::mayFollowFrom($assembly->votes()->get())) {
                continue;
            }
            $lines[] = $this->line('The board list waits for the election result of '.$assembly->title, 'Open the assembly', $this->assemblyUrl($assembly));
        }

        return $lines;
    }

    /**
     * Mailings of one kind that have been paused for more than the limit without a break: `paused_at` is set at the first
     * refusal and cleared by the next success.
     *
     * @return Collection<int, MemberMailing>
     */
    private function pausedMailings(string $kind, CarbonInterface $now)
    {
        $limit = $now->copy()->utc()->subMinutes(self::PAUSE_MINUTES)->format('Y-m-d H:i:s');

        return MemberMailing::query()->where('kind', $kind)->where('status', MemberMailing::PAUSED)
            ->whereNotNull('paused_at')->where('paused_at', '<', $limit)
            ->with('assembly:id,title,starts_at,timezone')
            ->orderBy('paused_at')->orderBy('id')->get(['id', 'kind', 'status', 'paused_at', 'assembly_id']);
    }

    /**
     * @param  list<string>  $with
     * @return Collection<int, Assembly>
     */
    private function assemblies(string $status, array $with = [])
    {
        return Assembly::query()->where('status', $status)->with($with)->orderBy('starts_at')->orderBy('id')->get();
    }

    private function assemblyUrl(Assembly $assembly): string
    {
        return route('admin.assembly.edit', $assembly->id);
    }

    /** @return array{text: string, owner: string, action: string, url: string} */
    private function line(string $text, string $action, string $url): array
    {
        return ['text' => $text, 'owner' => self::OWNER, 'action' => $action, 'url' => $url];
    }
}
