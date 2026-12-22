<?php

namespace App\Assembly;

use App\Members\MembershipKind;
use App\Models\Assembly;
use App\Models\AssemblyCandidate;
use App\Models\AssemblyVote;
use App\Models\ContentLog;
use App\Models\MemberAdminLog;
use App\Models\TeamMember;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * "Update the board list" after a General Assembly (R8-20, two steps since R8-37). An admin picks three confirmed elections: the whole
 * board, the 1st Chair and the 2nd Chair (both elected from those elected to the board). The platform orders them, makes them the current board on About Us and ends the terms of the other current board entries.
 * The one writer of this change.
 *
 * Never changes admin rights (`user_roles`) and never matches a person by name: only account links decide who is re-elected. Volunteers
 * (group `governance`) are not read or written. No e-mail. `plan()` only reads. `apply()` locks in one fixed order (assembly, the chosen
 * votes, their candidates, the elected accounts, then every board entry: the account before the entry, as `LinkTeamMember` does),
 * builds the plan again inside the locks, compares its fingerprint with the preview and writes in one transaction. Each refusal is a
 * sentence and writes nothing. Log lines hold ids only.
 */
final class BoardUpdate
{
    public const NONE = 'none';

    public const WHOLE = 'whole';

    public const CHAIR1 = 'chair1';

    public const CHAIR2 = 'chair2';

    /** @var array<string, string> value => label of the answers in the form */
    public const CHOICES = [
        self::NONE => 'Not for the board',
        self::WHOLE => 'The whole board',
        self::CHAIR1 => '1st Chair',
        self::CHAIR2 => '2nd Chair',
    ];

    public const NOT_ENDED = 'The board list can be updated after the assembly has ended.';

    public const NO_ELECTION = 'This assembly has no confirmed election.';

    public const NOT_CONFIRMED = 'Choose confirmed elections of this assembly.';

    public const SHAPE = 'Choose one election for the whole board, one for 1st Chair and one for 2nd Chair.';

    public const CHAIR_PLACES = 'An election for 1st Chair or 2nd Chair fills one place.';

    public const NEEDS_TWO = 'The board needs a 1st and a 2nd Chair.';

    public const CHANGED = 'The board list or the result changed since the preview. Check the preview again.';

    public const SAME_APPLIED = 'The board list was updated from another election of this assembly already.';

    public const LATER_APPLIED = "A later assembly's result is on the board list already.";

    /** What the success page says. Admin rights are a separate step (decided by Tobi, 9 December 2026). */
    public const DONE = 'About Us shows the new board. Admin rights did not change: give or remove them under Members.';

    /**
     * Whether the board list can wait for the votes of an assembly: an election marked as the whole board, or at least the three
     * confirmed elections the page needs, when nobody marked them. An auditor elected alone changes no board (R8-40).
     *
     * @param  Collection<int, AssemblyVote>  $votes
     */
    public static function mayFollowFrom(Collection $votes): bool
    {
        $confirmed = $votes->filter(fn (AssemblyVote $vote) => $vote->electsPeople() && $vote->status === AssemblyVote::CONFIRMED);

        return $confirmed->count() >= 3 || $confirmed->contains(fn (AssemblyVote $vote) => $vote->board_part === self::WHOLE);
    }

    public function plan(Assembly $assembly, array $use): BoardPlan|string
    {
        return $this->build($assembly, $use, false);
    }

    /** Answers `null` after the change, or the words of the refusal. Nothing is written on a refusal. */
    public function apply(Assembly $assembly, array $use, string $fingerprint, User $admin): ?string
    {
        return DB::transaction(function () use ($assembly, $use, $fingerprint, $admin): ?string {
            $plan = $this->build($assembly, $use, true);
            if (is_string($plan)) {
                return $plan;
            }
            if (! hash_equals($plan->fingerprint(), $fingerprint)) {
                return self::CHANGED;
            }

            $entries = TeamMember::query()->where('group', 'board')->get()->keyBy('id');
            $now = CarbonImmutable::now('UTC');

            foreach ($plan->board as $item) {
                $values = ['name' => $item['name'], 'role_title' => $item['role'], 'position' => $item['position']];
                if ($item['entry'] !== null) {
                    $entry = $entries[$item['entry']];
                    $entry->forceFill($values + ['term_until' => null])->save();
                    ContentLog::write(ContentLog::KIND_PERSON, ContentLog::EDITED, $admin->id, $entry->id);

                    continue;
                }
                $entry = (new TeamMember)->forceFill($values + [
                    'group' => 'board', 'affiliation' => null, 'user_id' => $item['user'],
                    'term_from' => $plan->startDate, 'term_until' => null,
                ]);
                $entry->save();
                ContentLog::write(ContentLog::KIND_PERSON, ContentLog::CREATED, $admin->id, $entry->id);
                ContentLog::write(ContentLog::KIND_PERSON, ContentLog::LINKED, $admin->id, $entry->id);
            }
            foreach ($plan->former as $item) {
                $entry = $entries[$item['entry']];
                $entry->forceFill(['term_until' => $plan->endDate])->save();
                ContentLog::write(ContentLog::KIND_PERSON, ContentLog::EDITED, $admin->id, $entry->id);
            }
            AssemblyVote::query()->whereIn('id', $plan->voteIds)
                ->update(['applied_at' => $now, 'applied_by' => $admin->id]);
            MemberAdminLog::write(MemberAdminLog::BOARD_UPDATED, $admin->id, null, null, 'assembly:'.$assembly->id);

            return null;
        }, 3);
    }

    /**
     * The order of the new board, with no database. The three lists hold items with `rank`, `id` and `user`. Position 1 is the 1st Chair
     * (the row of the 1st Chair election), position 2 the 2nd Chair, then the others elected to the whole board by rank (then id) as
     * Deputy 1 and on, without gaps: the two chairs are skipped, not counted. Equal ranks among the deputies are refused before this is called.
     *
     * @param  list<array<string, mixed>>  $whole
     * @param  list<array<string, mixed>>  $chair1
     * @param  list<array<string, mixed>>  $chair2
     * @return list<array{position: int, role: string, item: array<string, mixed>}>
     */
    public static function order(array $whole, array $chair1, array $chair2): array
    {
        $roles = [];
        foreach (array_slice($chair1, 0, 1) as $item) {
            $roles[] = ['1st Chair', $item];
        }
        foreach (array_slice($chair2, 0, 1) as $item) {
            $roles[] = ['2nd Chair', $item];
        }
        foreach (self::deputies($whole, $chair1, $chair2) as $i => $item) {
            $roles[] = ['Deputy '.($i + 1), $item];
        }

        $result = [];
        foreach ($roles as $i => [$role, $item]) {
            $result[] = ['position' => $i + 1, 'role' => $role, 'item' => $item];
        }

        return $result;
    }

    /**
     * Those elected to the whole board who are not a chair (matched by account), by rank and then id.
     *
     * @param  list<array<string, mixed>>  $whole
     * @param  list<array<string, mixed>>  $chair1
     * @param  list<array<string, mixed>>  $chair2
     * @return list<array<string, mixed>>
     */
    public static function deputies(array $whole, array $chair1, array $chair2): array
    {
        $chairs = array_filter(array_map(fn (array $item) => $item['user'] ?? null, [...$chair1, ...$chair2]));
        $rest = array_values(array_filter($whole, fn (array $item) => ! in_array($item['user'] ?? null, $chairs, true)));
        usort($rest, fn (array $a, array $b) => [$a['rank'], $a['id']] <=> [$b['rank'], $b['id']]);

        return $rest;
    }

    /** "A", "A and B", "A, B and C". */
    public static function names(array $names): string
    {
        $last = array_pop($names);

        return $names === [] ? (string) $last : implode(', ', $names).' and '.$last;
    }

    /**
     * @param  array<int|string, string>  $use  vote id => one of CHOICES
     */
    private function build(Assembly $assembly, array $use, bool $lock): BoardPlan|string
    {
        $lockIf = fn ($query) => $lock ? $query->lockForUpdate() : $query;

        $assembly = $lockIf(Assembly::query())->find($assembly->id);
        if ($assembly === null || $assembly->status !== Assembly::ENDED) {
            return self::NOT_ENDED;
        }

        $choice = [];
        foreach ($use as $id => $value) {
            if (is_string($value) && $value !== self::NONE && isset(self::CHOICES[$value]) && ctype_digit((string) $id)) {
                $choice[(int) $id] = $value;
            }
        }
        ksort($choice);
        if ($choice === []) {
            return self::SHAPE;
        }

        // Locks: the chosen votes by id, then their candidates.
        $votes = $lockIf(AssemblyVote::query()->where('assembly_id', $assembly->id)->whereIn('id', array_keys($choice))->orderBy('id'))->get()->keyBy('id');
        if ($votes->count() !== count($choice) || $votes->contains(fn (AssemblyVote $v) => ! $v->electsPeople() || $v->status !== AssemblyVote::CONFIRMED)) {
            return self::NOT_CONFIRMED;
        }

        $counts = array_count_values($choice);
        if (count($choice) !== 3 || ($counts[self::WHOLE] ?? 0) !== 1 || ($counts[self::CHAIR1] ?? 0) !== 1 || ($counts[self::CHAIR2] ?? 0) !== 1) {
            return self::SHAPE;
        }

        $byChoice = [];
        foreach ($choice as $id => $value) {
            $byChoice[$value] = $votes[$id];
        }
        // The order in which the elections are read: it is also the order of the refusals.
        $reading = array_map(fn (string $c) => [$c, $byChoice[$c]], [self::WHOLE, self::CHAIR1, self::CHAIR2]);

        foreach ($reading as [$c, $vote]) {
            if ($c !== self::WHOLE && (int) $vote->places !== 1) {
                return self::CHAIR_PLACES;
            }
        }
        foreach ($reading as [, $vote]) {
            if ($vote->applied_at !== null) {
                return 'The board list was updated from this election on '.$vote->applied_at->setTimezone($assembly->timezone ?: Assembly::DEFAULT_TIMEZONE)->format('j F Y').' already.';
            }
        }
        // A second, different set from one assembly: the assembly row is locked above, so two applications of it never run side by side.
        $sameApplied = AssemblyVote::query()->where('assembly_id', $assembly->id)->electsPeople()->whereNotNull('applied_at');
        if ($lock) {
            $sameApplied->sharedLock();
        }
        if ($sameApplied->exists()) {
            return self::SAME_APPLIED;
        }
        // The lock of the assembly row does not stop a concurrent apply of a LATER assembly (another row). The fingerprint covers it: that
        // apply rewrites board entries, and the entries are part of the snapshot, so this apply then answers CHANGED.
        $later = AssemblyVote::query()->electsPeople()->whereNotNull('applied_at')
            ->whereHas('assembly', fn ($q) => $q->where('starts_at', '>', $assembly->starts_at)->where('status', '!=', Assembly::CANCELED));
        if ($lock) {
            $later->sharedLock();
        }
        $later = $later->exists();
        if ($later) {
            return self::LATER_APPLIED;
        }

        $candidates = $lockIf(AssemblyCandidate::query()->whereIn('vote_id', $votes->keys()->all())->orderBy('vote_id')->orderBy('id'))->get()->groupBy('vote_id');

        /** @var array<string, list<AssemblyCandidate>> $elected */
        $elected = [];
        foreach ($reading as [$c, $vote]) {
            $rows = $candidates->get($vote->id, collect());
            if ($rows->contains(fn (AssemblyCandidate $row) => $row->outcome === AssemblyCandidate::TIE)) {
                return $vote->title.' has a tie for the last place. Hold a new election between the tied candidates first.';
            }
            $list = $rows->filter(fn (AssemblyCandidate $row) => $row->isElected())->values();
            if ($list->isEmpty()) {
                return 'Nobody was elected in '.$vote->title.'.';
            }
            if ($c === self::WHOLE && $list->count() < 2) {
                return self::NEEDS_TWO;
            }
            if ($c !== self::WHOLE && $list->count() > 1) {
                return self::CHAIR_PLACES;
            }
            $elected[$c] = $list->all();
        }

        $all = collect($elected)->flatten();
        foreach ($all as $row) {
            if ($row->user_id === null) {
                return 'The account of '.$row->name.' no longer exists. Update the board by hand under Content.';
            }
        }

        // Both chairs are elected from those elected to the board; matched by account only, never by name.
        $wholeUsers = array_map(fn (AssemblyCandidate $row) => (int) $row->user_id, $elected[self::WHOLE]);
        foreach ([self::CHAIR1, self::CHAIR2] as $c) {
            $row = $elected[$c][0];
            if (! in_array((int) $row->user_id, $wholeUsers, true)) {
                return $row->name.' was not elected in '.$byChoice[self::WHOLE]->title.'. The 1st and the 2nd Chair are elected from those elected to the board.';
            }
        }
        if ((int) $elected[self::CHAIR1][0]->user_id === (int) $elected[self::CHAIR2][0]->user_id) {
            return $elected[self::CHAIR1][0]->name.' cannot be 1st Chair and 2nd Chair at once.';
        }

        $items = fn (array $list) => array_map(fn (AssemblyCandidate $row) => ['rank' => (int) $row->rank, 'id' => $row->id, 'user' => (int) $row->user_id, 'row' => $row], $list);
        $groups = ['whole' => $items($elected[self::WHOLE]), 'chair1' => $items($elected[self::CHAIR1]), 'chair2' => $items($elected[self::CHAIR2])];

        // Equal votes decide no order between deputies. A shared rank that involves a chair, or between the two chairs, does not matter.
        $deputies = self::deputies($groups['whole'], $groups['chair1'], $groups['chair2']);
        $byRank = [];
        foreach ($deputies as $item) {
            $byRank[$item['rank']][] = $item['row']->name;
        }
        foreach ($byRank as $names) {
            if (count($names) > 1) {
                return 'Equal votes decide no order between '.self::names($names).'. The assembly votes again first.';
            }
        }

        foreach ($all as $row) {
            if ($row->accepted_at === null) {
                return $row->name.' has not accepted the election yet. Tick "Accepted the election" on the vote first.';
            }
        }

        $users = $lockIf(User::query()->whereIn('id', $all->pluck('user_id')->unique()->all())->orderBy('id'))->get()->keyBy('id');
        foreach ($all as $row) {
            $user = $users->get($row->user_id);
            if ($user === null) {
                return 'The account of '.$row->name.' no longer exists. Update the board by hand under Content.';
            }
            if (! MembershipKind::mayVote($user)) {
                return $row->name.' is no longer an ordinary member and cannot be on the board (statutes § 9 (2)).';
            }
        }

        // The terms are judged against the day of the assembly, not against today.
        $start = $assembly->localStart()->toDateString();
        $end = $assembly->localStart()->subDay()->toDateString();
        $entries = $lockIf(TeamMember::query()->where('group', 'board')->orderBy('id'))->get();
        $current = $entries->filter(fn (TeamMember $e) => $e->term_until === null || $e->term_until->toDateString() >= $start)->values();

        $ordered = self::order($groups['whole'], $groups['chair1'], $groups['chair2']);

        $board = [];
        $kept = [];
        foreach ($ordered as $line) {
            $row = $line['item']['row'];
            $user = $users[$row->user_id];
            $own = $current->where('user_id', $user->id)->values();
            if ($own->count() > 1) {
                return $row->name.' has more than one board entry. Remove the extra one under Content first.';
            }
            $entry = $own->first();
            if ($entry !== null) {
                $kept[$entry->id] = true;
            }
            $board[] = [
                'position' => $line['position'], 'role' => $line['role'], 'name' => Str::limit($user->full_name, 120, ''),
                'candidate' => $row->id, 'user' => $user->id, 'entry' => $entry?->id, 'vote' => $row->vote_id,
            ];
        }

        $newNames = array_map(fn (array $b) => mb_strtolower(trim($b['name'])), array_filter($board, fn (array $b) => $b['entry'] === null));
        $former = [];
        foreach ($current as $entry) {
            if (isset($kept[$entry->id])) {
                continue;
            }
            if ($entry->term_from !== null && $entry->term_from->toDateString() > $end) {
                return $entry->name.' has a term that starts on or after the assembly date. Check the entry under Content first.';
            }
            $linked = $entry->user_id !== null;
            $former[] = [
                'entry' => $entry->id, 'name' => $entry->name, 'linked' => $linked, 'until' => $end,
                'hint' => ! $linked && in_array(mb_strtolower(trim($entry->name)), $newNames, true),
            ];
        }

        $snapshot = [
            'assembly' => [$assembly->id, $start],
            'votes' => array_map(fn (AssemblyVote $v) => [$v->id, $choice[$v->id], (int) $v->places], $votes->values()->all()),
            'board' => array_map(fn (array $b) => [$b['position'], $b['role'], $b['candidate'], $b['user'], $b['entry'], $b['name']], $board),
            'accepted' => $all->map(fn (AssemblyCandidate $r) => [$r->id, $r->accepted_at?->getTimestamp(), $r->rank, $r->outcome])->all(),
            'entries' => $entries->map(fn (TeamMember $e) => [
                $e->id, $e->user_id, $e->name, $e->role_title, $e->position, $e->term_from?->toDateString(), $e->term_until?->toDateString(),
            ])->all(),
        ];

        return new BoardPlan($board, $former, $start, $end, $votes->keys()->all(), $snapshot);
    }
}
