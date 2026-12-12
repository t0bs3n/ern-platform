<?php

namespace App\Assembly;

use App\Members\MailingRecipients;
use App\Models\Assembly;
use App\Models\AssemblyAttendance;
use App\Models\MemberAdminLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The one place that starts and ends an assembly and writes its attendance list (R8-10). Every method runs in a transaction
 * with the assembly row locked and its status read inside the lock, and answers `null` when it worked or the words of the
 * refusal. Nothing here reads or writes anything about votes. A row is never deleted: leaving or removing sets `left_at`, and a removal by an admin also sets `removed_by` (R8-15).
 */
class Attendance
{
    public const NOT_IN_SESSION = 'Nothing changed: the assembly is not in session.';

    public const CANNOT_ADD = 'This member cannot be added.';

    public const LEFT_ERN = 'You left ERN. You are not on the attendance list.';

    public const OPEN_VOTES = 'Close and confirm every vote first.';

    public function __construct(private readonly UnfinishedVotes $votes) {}

    /** "Start the assembly": invited, and today in the assembly's zone is its date. */
    public function open(Assembly $assembly, User $admin): ?string
    {
        return DB::transaction(function () use ($assembly, $admin): ?string {
            $locked = Assembly::query()->lockForUpdate()->find($assembly->id);
            if ($locked === null || $locked->status !== Assembly::INVITED) {
                return 'Only an invited assembly can be started.';
            }
            if ($locked->daysAhead(CarbonImmutable::now('UTC')) !== 0) {
                return 'An assembly can be started on its day only: '.$locked->dateText().'.';
            }
            $locked->forceFill(['status' => Assembly::OPEN, 'opened_at' => CarbonImmutable::now('UTC')])->save();
            MemberAdminLog::write(MemberAdminLog::ASSEMBLY_OPENED, $admin->id, null, null, 'assembly:'.$locked->id);

            return null;
        });
    }

    /** "End the assembly": open, and no vote is open or waiting for its confirmation. */
    public function end(Assembly $assembly, User $admin): ?string
    {
        return DB::transaction(function () use ($assembly, $admin): ?string {
            $locked = Assembly::query()->lockForUpdate()->find($assembly->id);
            if ($locked === null || $locked->status !== Assembly::OPEN) {
                return self::NOT_IN_SESSION;
            }
            if ($this->votes->count($locked) > 0) {
                return self::OPEN_VOTES;
            }
            $locked->forceFill(['status' => Assembly::ENDED, 'ended_at' => CarbonImmutable::now('UTC')])->save();
            MemberAdminLog::write(MemberAdminLog::ASSEMBLY_ENDED, $admin->id, null, null, 'assembly:'.$locked->id);

            return null;
        });
    }

    /**
     * Puts a member on the list: the member's own check-in (`$admin` null) or an admin's "Add". A row that exists (the member left
     * or was removed) is used again: `left_at` is cleared, name and kind are copied again, `checked_in_at` keeps the first time.
     */
    public function checkIn(Assembly $assembly, User $member, ?User $admin): ?string
    {
        return DB::transaction(function () use ($assembly, $member, $admin): ?string {
            $locked = Assembly::query()->lockForUpdate()->find($assembly->id);
            if ($locked === null || $locked->status !== Assembly::OPEN) {
                return self::NOT_IN_SESSION;
            }
            // Read again inside the lock: only current members (approved, not ended, no "End my membership").
            $current = (new MailingRecipients)->query()->whereKey($member->id)->first();
            if ($current === null) {
                return $admin === null ? self::LEFT_ERN : self::CANNOT_ADD;
            }
            $now = CarbonImmutable::now('UTC');
            $row = AssemblyAttendance::query()->where('assembly_id', $locked->id)->where('user_id', $current->id)->first();
            $values = [
                'name' => mb_substr($current->full_name, 0, 250),
                'kind' => $current->membership_kind?->value,
                'left_at' => null,
                'added_by' => $admin?->id,
                // Checking in again, by the member or by an admin, ends an earlier "Remove" (R8-15).
                'removed_by' => null,
            ];
            if ($row === null) {
                $row = (new AssemblyAttendance)->forceFill($values + ['assembly_id' => $locked->id, 'user_id' => $current->id, 'checked_in_at' => $now]);
            } else {
                $row->forceFill($values + ['checked_in_at' => $row->checked_in_at ?? $now]);
            }
            $row->save();
            if ($admin !== null) {
                MemberAdminLog::write(MemberAdminLog::ATTENDANCE_ADDED, $admin->id, $current->id, null, 'assembly:'.$locked->id);
            }

            return null;
        });
    }

    /** "I am leaving the assembly" (`$admin` null) or an admin's "Remove": sets `left_at`, keeps the row. */
    public function leave(Assembly $assembly, AssemblyAttendance|User $who, ?User $admin): ?string
    {
        return DB::transaction(function () use ($assembly, $who, $admin): ?string {
            $locked = Assembly::query()->lockForUpdate()->find($assembly->id);
            if ($locked === null || $locked->status !== Assembly::OPEN) {
                return self::NOT_IN_SESSION;
            }
            $query = AssemblyAttendance::query()->where('assembly_id', $locked->id)->whereNull('left_at');
            $row = $who instanceof AssemblyAttendance ? $query->whereKey($who->id)->first() : $query->where('user_id', $who->id)->first();
            if ($row === null) {
                return null;
            }
            // An admin's "Remove" is marked: the result sheet does not count such a row (R8-15). The member's own leaving is not.
            $row->forceFill(['left_at' => CarbonImmutable::now('UTC'), 'removed_by' => $admin?->id])->save();
            if ($admin !== null) {
                MemberAdminLog::write(MemberAdminLog::ATTENDANCE_REMOVED, $admin->id, $row->user_id, null, 'assembly:'.$locked->id);
            }

            return null;
        });
    }

    /**
     * The numbers of the count line, by the kind copied at check-in. Members on the list now (`AssemblyAttendance::present()`, the same rows R8-11 uses; `present`, split into `ordinary`,
     * `extraordinary` and `unset`) and members who left (`left`).
     *
     * @return array{present: int, ordinary: int, extraordinary: int, unset: int, left: int}
     */
    public function counts(Assembly $assembly): array
    {
        $present = AssemblyAttendance::query()->present()->where('assembly_id', $assembly->id);
        $byKind = (clone $present)->selectRaw('kind, count(*) as total')->groupBy('kind')->pluck('total', 'kind');
        $ordinary = (int) ($byKind['ordinary'] ?? 0);
        $extraordinary = (int) ($byKind['extraordinary'] ?? 0);
        $total = (int) (clone $present)->count();

        return [
            'present' => $total,
            'ordinary' => $ordinary,
            'extraordinary' => $extraordinary,
            'unset' => $total - $ordinary - $extraordinary,
            'left' => AssemblyAttendance::query()->where('assembly_id', $assembly->id)->whereNotNull('left_at')->count(),
        ];
    }
}
