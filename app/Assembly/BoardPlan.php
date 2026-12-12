<?php

namespace App\Assembly;

/**
 * What "Update the board list" would do (R8-20): the new board in order, the entries that become former, the start date and a
 * fingerprint of everything the plan was built from. No database. The preview shows it; the application compares the fingerprint
 * again inside its locks, so nothing is written from a preview that is out of date.
 */
final readonly class BoardPlan
{
    /**
     * @param  list<array{position: int, role: string, name: string, candidate: int, user: int, entry: int|null, vote: int}>  $board
     * @param  list<array{entry: int, name: string, linked: bool, until: string, hint: bool}>  $former
     * @param  list<int>  $voteIds
     * @param  array<string, mixed>  $snapshot
     */
    public function __construct(
        public array $board,
        public array $former,
        public string $startDate,
        public string $endDate,
        public array $voteIds,
        public array $snapshot,
    ) {}

    /** The same plan from the same data gives the same fingerprint. */
    public function fingerprint(): string
    {
        return hash('sha256', (string) json_encode($this->snapshot));
    }
}
