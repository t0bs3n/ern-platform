<?php

namespace App\Assembly;

use App\Models\Assembly;
use App\Models\AssemblyAttendance;
use App\Models\AssemblyVote;
use Illuminate\Support\Collection;

/**
 * What the record of an ended or running General Assembly holds (R8-15): the facts, the attendance, and the confirmed votes.
 * The one place that builds it, for the admin's result sheet and for the member page. It reads `assembly_attendance`,
 * `assembly_votes` and `assembly_candidates` only, never who voted and never a ballot.
 *
 * The attendance is counted by the rows of the assembly, not by `AssemblyAttendance::present()`: a member who left ERN
 * afterwards has no account any more but stays in the minutes. Only a row an admin removed (`removed_by`) is not counted.
 */
final class AssemblyRecord
{
    /**
     * @return array{
     *     counted: Collection<int, AssemblyAttendance>,
     *     removed: Collection<int, AssemblyAttendance>,
     *     counts: array{total: int, ordinary: int, extraordinary: int, unset: int},
     *     votes: Collection<int, AssemblyVote>,
     *     unconfirmed: int,
     *     madeOrdinary: ?string
     * }
     */
    public static function of(Assembly $assembly): array
    {
        $rows = AssemblyAttendance::query()->where('assembly_id', $assembly->id)->orderBy('name')->orderBy('id')->get();
        $counted = $rows->filter(fn (AssemblyAttendance $row) => $row->removed_by === null)->values();
        $removed = $rows->filter(fn (AssemblyAttendance $row) => $row->removed_by !== null)->values();
        $ordinary = $counted->where('kind', 'ordinary')->count();
        $extraordinary = $counted->where('kind', 'extraordinary')->count();

        return [
            'counted' => $counted,
            'removed' => $removed,
            'counts' => [
                'total' => $counted->count(),
                'ordinary' => $ordinary,
                'extraordinary' => $extraordinary,
                'unset' => $counted->count() - $ordinary - $extraordinary,
            ],
            // Only what was confirmed. A canceled and a draft vote are left out, a closed one is not final yet.
            'votes' => AssemblyVote::query()->where('assembly_id', $assembly->id)->where('status', AssemblyVote::CONFIRMED)
                ->orderBy('position')->orderBy('id')->with('candidates')->get(),
            'unconfirmed' => AssemblyVote::query()->where('assembly_id', $assembly->id)->whereIn('status', AssemblyVote::UNFINISHED)->count(),
            'madeOrdinary' => self::madeOrdinary($assembly),
        ];
    }

    /**
     * The list keeps the kind a member had on arrival. Who became an ordinary member by a vote of this assembly counts as extraordinary
     * there and as ordinary in the later votes, so the record says it (R1-97). Null when nobody did.
     */
    public static function madeOrdinary(Assembly $assembly): ?string
    {
        $applied = AssemblyVote::query()->where('assembly_id', $assembly->id)->where('topic', VoteTopic::MakeOrdinary->value)->whereNotNull('applied_at')->select('subject_user_id');
        $names = AssemblyAttendance::query()->where('assembly_id', $assembly->id)->whereNull('removed_by')->where('kind', 'extraordinary')
            ->whereIn('user_id', $applied)->orderBy('name')->orderBy('id')->pluck('name')->unique()->all();

        return $names === [] ? null : 'Became an ordinary member by a vote of this assembly, and is counted here as extraordinary: '.implode(', ', $names).'.';
    }

    /** "Members present: 12 (9 ordinary, 3 extraordinary), 1 kind not set" */
    public static function countLine(array $counts): string
    {
        return 'Members present: '.$counts['total'].' ('.$counts['ordinary'].' ordinary, '.$counts['extraordinary'].' extraordinary'
            .($counts['unset'] > 0 ? ', '.$counts['unset'].' kind not set' : '').')';
    }

    /** The place line: the place, "Online", or "<place>, and online". Never the video link. */
    public static function placeText(Assembly $assembly): string
    {
        $place = trim((string) $assembly->place);
        if ($assembly->format === Assembly::ONLINE) {
            return 'Online';
        }
        if ($assembly->format === Assembly::HYBRID) {
            return $place === '' ? 'Online' : $place.', and online';
        }

        return $place;
    }
}
