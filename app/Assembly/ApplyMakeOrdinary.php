<?php

namespace App\Assembly;

use App\Members\MembershipKind;
use App\Models\Assembly;
use App\Models\AssemblyVote;
use App\Models\MemberAdminLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * An admin changes the kind of membership of an extraordinary member from a passed, confirmed vote "Making an extraordinary member
 * ordinary" (R8-16, statutes § 5 (6)). The one writer. The member is read only from `subject_user_id` of the locked vote, never from the
 * form. One transaction: assembly row, then vote row, then member row, all locked; every check is made inside the locks and each refusal
 * changes nothing. Answers `null` or the words of the refusal. The log line is `kind_set` with detail `ordinary vote:<id>`: ids only.
 */
final class ApplyMakeOrdinary
{
    public const ONLY_THIS_TOPIC = 'Only the result of a vote on making an extraordinary member ordinary can be applied.';

    public const NOT_CONFIRMED = 'Confirm the result first.';

    public const NOT_PASSED = 'The vote did not pass. Nothing changed.';

    public const NO_ACCOUNT = "The member's account no longer exists. Nothing changed.";

    public function apply(Assembly $assembly, AssemblyVote $vote, User $admin): ?string
    {
        return DB::transaction(function () use ($assembly, $vote, $admin): ?string {
            $locked = Assembly::query()->lockForUpdate()->find($assembly->id);
            if ($locked === null || $locked->status === Assembly::CANCELED) {
                return VoteSetup::GONE;
            }
            $row = AssemblyVote::query()->lockForUpdate()->where('assembly_id', $locked->id)->find($vote->id);
            if ($row === null) {
                return VoteSetup::GONE;
            }
            $member = $row->subject_user_id === null ? null : User::query()->lockForUpdate()->find($row->subject_user_id);

            $refusal = self::refusal($row, $member, $locked);
            if ($refusal !== null) {
                return $refusal;
            }

            $member->forceFill(['membership_kind' => MembershipKind::Ordinary])->save();
            $row->forceFill(['applied_at' => CarbonImmutable::now('UTC'), 'applied_by' => $admin->id])->save();
            MemberAdminLog::write(MemberAdminLog::KIND_SET, $admin->id, $member->id, null, 'ordinary vote:'.$row->id);

            return null;
        }, 3);
    }

    /** The sentence that stops an application now, or null when it can be applied. The page and `apply()` use this one rule. */
    public static function refusal(AssemblyVote $vote, ?User $member, ?Assembly $assembly = null): ?string
    {
        $assembly ??= $vote->assembly;
        if ($vote->topic !== VoteTopic::MakeOrdinary->value) {
            return self::ONLY_THIS_TOPIC;
        }
        if ($vote->status !== AssemblyVote::CONFIRMED) {
            return self::NOT_CONFIRMED;
        }
        if ($vote->passed !== true) {
            return self::NOT_PASSED;
        }
        if ($vote->applied_at !== null) {
            return 'This result was applied on '.$vote->applied_at->setTimezone($assembly->timezone ?: Assembly::DEFAULT_TIMEZONE)->format('j F Y').' already.';
        }
        if ($vote->subject_user_id === null || $member === null) {
            return self::NO_ACCOUNT;
        }
        if (! $member->isApproved() || $member->membership_end_requested_at !== null) {
            return $member->full_name.' is no longer a member. Nothing changed.';
        }
        if ($member->membership_kind === MembershipKind::Ordinary) {
            return $member->full_name.' is an ordinary member already. Nothing changed.';
        }
        if ($member->membership_kind === null) {
            return 'The kind of membership of '.$member->full_name.' is not set. Set it on the member page first.';
        }

        return null;
    }

    /**
     * For the member page: when and by which assembly the member became ordinary, or null. Only while the kind is ordinary now and no
     * admin has set the kind by hand since (a later `kind_set` line whose detail is not this vote).
     *
     * @return array{applied: string, assembly: string}|null
     */
    public static function since(User $member): ?array
    {
        if ($member->membership_kind !== MembershipKind::Ordinary) {
            return null;
        }
        $vote = AssemblyVote::query()->with('assembly')
            ->where('subject_user_id', $member->id)->where('topic', VoteTopic::MakeOrdinary->value)->whereNotNull('applied_at')
            ->orderByDesc('applied_at')->orderByDesc('id')->first();
        if ($vote === null) {
            return null;
        }
        $changedSince = MemberAdminLog::query()
            ->where('member_id', $member->id)->where('action', MemberAdminLog::KIND_SET)
            ->where('created_at', '>=', $vote->applied_at)
            ->where(fn ($q) => $q->whereNull('detail')->orWhere('detail', '!=', 'ordinary vote:'.$vote->id))->exists();
        if ($changedSince) {
            return null;
        }
        $zone = $vote->assembly->timezone ?: Assembly::DEFAULT_TIMEZONE;

        return [
            'applied' => $vote->applied_at->setTimezone($zone)->format('j F Y'),
            'assembly' => $vote->assembly->starts_at->setTimezone($zone)->format('j F Y'),
        ];
    }
}
