<?php

namespace App\Assembly;

use App\Models\Assembly;
use App\Models\AssemblyAttendance;
use App\Models\AssemblyVote;

/**
 * The number the members' assembly page asks for every 15 seconds (R8-09). When it differs from the number the page
 * was built with, the page tells the member to reload. Computed from a fixed list of parts, never stored.
 *
 * R8-09 parts: `status`, `opened_at`, `ended_at`. R8-10 parts: `present` and `left`, the numbers of members on the attendance list
 * and of members who left it (numbers only, never a name).
 * Later tasks add their part here and nowhere else: R8-12 and R8-14
 * each vote's `id:status`, R8-15 `minutes_uploaded_at`.
 *
 * It must NEVER read the voter and ballot tables, a count per answer or candidate, or a name: the address is
 * open to every member, so the number may not be a side channel for votes. Casting a ballot writes nothing but the voter
 * and ballot rows (DATA_MODEL "Secret ballots"), so it cannot move this number.
 */
final class PageState
{
    public static function of(Assembly $assembly): int
    {
        $parts = [
            'status' => $assembly->status,
            'opened_at' => $assembly->opened_at?->getTimestamp(),
            'ended_at' => $assembly->ended_at?->getTimestamp(),
            'present' => AssemblyAttendance::query()->present()->where('assembly_id', $assembly->id)->count(),
            // Each vote's id and status, never a count, a name or the voter and ballot tables: it moves on open, close and cancel, never on a cast.
            'votes' => AssemblyVote::query()->where('assembly_id', $assembly->id)->orderBy('id')->get(['id', 'status'])
                ->map(fn (AssemblyVote $vote) => $vote->id.':'.$vote->status)->implode(','),
            'left' => AssemblyAttendance::query()->where('assembly_id', $assembly->id)->whereNotNull('left_at')->count(),
        ];

        return crc32(implode('|', array_map(fn ($key, $value) => $key.'='.($value ?? ''), array_keys($parts), $parts)));
    }
}
