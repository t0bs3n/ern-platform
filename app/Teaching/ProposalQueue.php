<?php

namespace App\Teaching;

use App\Models\LectureProposal;

/** The counts of the Teaching tab (R3-17). Counted once per request: the tab bar and the sub-navigation both show them. */
final class ProposalQueue
{
    /** Proposals at "Proposed" or "Under review" without an outcome: the number on the tab bar. */
    public static function toAnswerCount(): int
    {
        return self::cached('proposals_to_answer', fn () => LectureProposal::query()->whereIn('step', [0, 1])->whereNull('outcome')->count());
    }

    public static function totalCount(): int
    {
        return self::cached('proposals_total', fn () => LectureProposal::query()->count());
    }

    private static function cached(string $key, callable $count): int
    {
        $attributes = request()->attributes;
        if (! $attributes->has($key)) {
            $attributes->set($key, $count());
        }

        return (int) $attributes->get($key);
    }
}
