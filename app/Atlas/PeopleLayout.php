<?php

namespace App\Atlas;

use App\Models\Researcher;
use App\Models\SystemValue;
use Illuminate\Support\Facades\DB;

/**
 * Where each person stands in the drawing of the co-authors (R9-16): people who write together stand close together.
 *
 * A small spring model: a line pulls two people together, everybody pushes the ones nearby away, and all are drawn a
 * little to the middle. It starts from the stored places, and somebody who had a place moves only KEEP steps in one
 * night, so that a reader finds people again. A night without a new person or a new work together moves nobody. Nothing is left to chance: the same input gives the same drawing.
 */
class PeopleLayout
{
    /** As far as somebody who has a place moves in one night. With 1,300 people the whole drawing is about 700 wide. */
    public const KEEP = 8;

    /** When more than this part of the people is new, for example after the first import, all may move freely. */
    private const NEW_PART = 0.25;

    /** How strongly everything pulls and pushes at the start of a night with few new people. A first drawing has 1. */
    private const TOUCH = 0.05;

    private const DISTANCE = 30;

    private const PUSH = 30;

    /** Nobody pushes farther than this. It keeps the work small with many people. */
    private const REACH = 120;

    private const MIDDLE = 0.04;

    /** A checksum of the people and their works together, as they were drawn last. */
    public const DRAWN = 'atlas.people_drawn';

    /** So many seconds it waits for a row that somebody else holds. A missed night does no harm, a long wait delays the files. */
    private const WAIT = 5;

    public function __construct(private readonly int $seconds = 60, private readonly int $steps = 300) {}

    /** Is there a drawing at all? Not after the first import, nor after a restore of a backup from before it. */
    public static function exists(): bool
    {
        return People::public()->whereNotNull('map_x')->exists();
    }

    /** Draws the public people and stores their places. Returns how many places changed. */
    public function run(): int
    {
        $people = People::public()->orderBy('researchers.id')->get(['researchers.id', 'map_x', 'map_y']);
        $stored = $people->mapWithKeys(fn ($person) => [
            $person->id => $person->map_x === null || $person->map_y === null ? null : [$person->map_x, $person->map_y],
        ])->all();

        $links = self::links($stored);
        // Without this the drawing would drift a little every night, and be another one after some weeks.
        $sum = hash('sha256', json_encode([array_keys($stored), $links], JSON_THROW_ON_ERROR));
        if (! in_array(null, $stored, true) && SystemValue::query()->whereKey(self::DRAWN)->value('value') === $sum) {
            return 0;
        }

        $changed = array_filter(
            $this->places($stored, $links),
            fn (array $place, int $id) => $stored[$id] === null || abs($stored[$id][0] - $place[0]) > 0.04 || abs($stored[$id][1] - $place[1]) > 0.04,
            ARRAY_FILTER_USE_BOTH,
        );

        $moved = self::withoutLongWait(fn (): int => $this->store($changed));
        SystemValue::put(self::DRAWN, $sum);

        return $moved;
    }

    /** @param  array<int, array{float, float}>  $places */
    private function store(array $places): int
    {
        // A restore may have begun meanwhile: then these ids belong to the database of before.
        if (app()->isDownForMaintenance()) {
            throw new BuildFailed('closed');
        }
        $stored = 0;
        foreach (array_chunk($places, 200, true) as $portion) {
            $stored += DB::transaction(function () use ($portion): int {
                $count = 0;
                foreach ($portion as $id => [$x, $y]) {
                    // Without the model: `updated_at` must stay, the 90 days of a person without works count from it. Somebody
                    // who objected a moment ago gets no place.
                    $count += DB::table('researchers')->where('id', $id)->where('state', Researcher::SHOWN)->whereNull('objected_at')
                        ->update(['map_x' => $x, 'map_y' => $y]);
                }

                return $count;
            });
        }

        return $stored;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $run
     * @return T
     */
    private static function withoutLongWait(callable $run): mixed
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return $run();
        }
        $before = (int) DB::scalar('SELECT @@SESSION.innodb_lock_wait_timeout');
        DB::statement('SET SESSION innodb_lock_wait_timeout = '.self::WAIT);
        try {
            return $run();
        } finally {
            DB::statement('SET SESSION innodb_lock_wait_timeout = '.$before);
        }
    }

    /**
     * Who wrote with whom, and how often. Public works and public people only.
     *
     * @param  array<int, mixed>  $people  by id
     * @return list<array{int, int, int}>
     */
    private static function links(array $people): array
    {
        $links = [];
        $work = null;
        $names = [];
        $count = function () use (&$names, &$links): void {
            sort($names);
            foreach ($names as $at => $a) {
                foreach (array_slice($names, $at + 1) as $b) {
                    $links[$a][$b] = ($links[$a][$b] ?? 0) + 1;
                }
            }
            $names = [];
        };
        foreach (PublicWorks::rows('work_researchers')->orderBy('work_type')->orderBy('work_id')->get(['work_type', 'work_id', 'researcher_id']) as $row) {
            if ($work !== $row->work_type.$row->work_id) {
                $count();
                $work = $row->work_type.$row->work_id;
            }
            if (array_key_exists($row->researcher_id, $people)) {
                $names[] = (int) $row->researcher_id;
            }
        }
        $count();

        $list = [];
        ksort($links);
        foreach ($links as $a => $others) {
            ksort($others);
            foreach ($others as $b => $works) {
                $list[] = [$a, $b, $works];
            }
        }

        return $list;
    }

    /**
     * @param  array<int, array{float, float}|null>  $stored  id => place, or null for somebody new
     * @param  list<array{int, int, int}>  $links  two ids and the number of works together
     * @return array<int, array{float, float}> A place of its own for everybody, with one decimal.
     */
    public function places(array $stored, array $links): array
    {
        if ($stored === []) {
            return [];
        }
        $until = microtime(true) + $this->seconds;
        ksort($stored);
        $ids = array_keys($stored);
        $at = array_flip($ids);
        $links = array_map(fn (array $link) => [$at[$link[0]], $at[$link[1]], $link[2]], $links);
        [$x, $y] = self::start(array_values($stored), $ids, $links);

        $degree = array_fill(0, count($ids), 0);
        foreach ($links as [$a, $b]) {
            $degree[$a]++;
            $degree[$b]++;
        }
        $isNew = array_map(fn (?array $place) => $place === null, array_values($stored));
        $free = count(array_filter($isNew)) > self::NEW_PART * count($ids);
        $homeX = $x;
        $homeY = $y;
        $speedX = $speedY = array_fill(0, count($ids), 0.0);
        // A drawing that is there already is only touched up.
        $heat = $free ? 1.0 : self::TOUCH;
        $cool = 1 - (0.001 / $heat) ** (1 / max(1, $this->steps));

        for ($step = 0; $step < $this->steps && microtime(true) < $until; $step++) {
            $heat -= $heat * $cool;
            foreach ($links as [$a, $b, $works]) {
                $dx = $x[$b] + $speedX[$b] - $x[$a] - $speedX[$a];
                $dy = $y[$b] + $speedY[$b] - $y[$a] - $speedY[$a];
                $far = max(0.01, sqrt($dx * $dx + $dy * $dy));
                // Many works together pull a little more. Somebody with many partners is not torn apart by them.
                $pull = ($far - self::DISTANCE) / $far * $heat * min(1, 0.7 + 0.1 * $works) / min($degree[$a], $degree[$b]);
                $share = $degree[$a] / ($degree[$a] + $degree[$b]);
                $speedX[$b] -= $dx * $pull * $share;
                $speedY[$b] -= $dy * $pull * $share;
                $speedX[$a] += $dx * $pull * (1 - $share);
                $speedY[$a] += $dy * $pull * (1 - $share);
            }
            self::push($x, $y, $speedX, $speedY, $heat);
            foreach ($ids as $i => $id) {
                $speedX[$i] = ($speedX[$i] - $x[$i] * self::MIDDLE * $heat) * 0.6;
                $speedY[$i] = ($speedY[$i] - $y[$i] * self::MIDDLE * $heat) * 0.6;
                $x[$i] += $speedX[$i];
                $y[$i] += $speedY[$i];
                if (! $free && ! $isNew[$i]) {
                    $far = hypot($x[$i] - $homeX[$i], $y[$i] - $homeY[$i]);
                    if ($far > self::KEEP) {
                        $x[$i] = $homeX[$i] + ($x[$i] - $homeX[$i]) * self::KEEP / $far;
                        $y[$i] = $homeY[$i] + ($y[$i] - $homeY[$i]) * self::KEEP / $far;
                    }
                }
            }
        }

        return self::apart($ids, $x, $y);
    }

    /**
     * Everybody pushes the ones nearby away. The drawing is cut into squares, so that only neighbors are compared.
     *
     * @param  list<float>  $x
     * @param  list<float>  $y
     * @param  list<float>  $speedX
     * @param  list<float>  $speedY
     */
    private static function push(array $x, array $y, array &$speedX, array &$speedY, float $heat): void
    {
        $squares = [];
        foreach ($x as $i => $value) {
            $squares[(int) floor($value / self::REACH)][(int) floor($y[$i] / self::REACH)][] = $i;
        }
        $reach = self::REACH ** 2;
        foreach ($squares as $column => $rows) {
            foreach ($rows as $row => $here) {
                // Half of the neighbors: the other half finds this square itself.
                foreach ([[0, 0], [0, 1], [1, -1], [1, 0], [1, 1]] as [$right, $down]) {
                    foreach ($here as $place => $a) {
                        $others = $right === 0 && $down === 0 ? array_slice($here, $place + 1) : ($squares[$column + $right][$row + $down] ?? []);
                        foreach ($others as $b) {
                            $dx = $x[$b] - $x[$a];
                            $dy = $y[$b] - $y[$a];
                            $square = $dx * $dx + $dy * $dy;
                            if ($square >= $reach) {
                                continue;
                            }
                            if ($square < 1) {
                                // Almost on one spot: a direction that depends on the two only.
                                $angle = $a * 2.399963 + $b;
                                [$dx, $dy, $square] = [cos($angle), sin($angle), 1];
                            }
                            $force = self::PUSH * $heat / $square;
                            $speedX[$a] -= $dx * $force;
                            $speedY[$a] -= $dy * $force;
                            $speedX[$b] += $dx * $force;
                            $speedY[$b] += $dy * $force;
                        }
                    }
                }
            }
        }
    }

    /**
     * Where everybody stands before the first step: at the stored place, beside the co-authors who have one, or in a
     * spiral around the others.
     *
     * @param  list<array{float, float}|null>  $places
     * @param  list<int>  $ids
     * @param  list<array{int, int, int}>  $links
     * @return array{list<float>, list<float>}
     */
    private static function start(array $places, array $ids, array $links): array
    {
        $partners = [];
        foreach ($links as [$a, $b]) {
            $partners[$a][] = $b;
            $partners[$b][] = $a;
        }
        $known = array_filter($places);
        $edge = $known === [] ? 0 : max(array_map(fn (array $place) => hypot(...$place), $known));
        // Round by round, so that a new person beside a new person beside a known one also starts there.
        do {
            $found = [];
            foreach ($places as $i => $place) {
                $near = $place === null ? array_filter(array_map(fn (int $other) => $places[$other], $partners[$i] ?? [])) : [];
                if ($near !== []) {
                    $angle = $ids[$i] * 2.399963;
                    $found[$i] = [array_sum(array_column($near, 0)) / count($near) + 10 * cos($angle), array_sum(array_column($near, 1)) / count($near) + 10 * sin($angle)];
                }
            }
            $places = array_replace($places, $found);
        } while ($found !== []);

        $number = 0;
        foreach ($places as $i => $place) {
            if ($place === null) {
                $far = sqrt($edge * $edge + 100 * (0.5 + $number));
                $places[$i] = [$far * cos($number * 2.399963), $far * sin($number * 2.399963)];
                $number++;
            }
        }

        return [array_column($places, 0), array_column($places, 1)];
    }

    /**
     * One decimal, and nobody on the place of somebody else.
     *
     * @param  list<int>  $ids
     * @param  list<float>  $x
     * @param  list<float>  $y
     * @return array<int, array{float, float}>
     */
    private static function apart(array $ids, array $x, array $y): array
    {
        $taken = $places = [];
        foreach ($ids as $i => $id) {
            // Whole tenths, so that two equal places are always seen as equal.
            [$left, $top] = [(int) round($x[$i] * 10), (int) round($y[$i] * 10)];
            for ($try = 1; isset($taken[$left.' '.$top]); $try++) {
                $left = (int) round($x[$i] * 10 + 5 * sqrt($try) * cos($try * 2.399963));
                $top = (int) round($y[$i] * 10 + 5 * sqrt($try) * sin($try * 2.399963));
            }
            $taken[$left.' '.$top] = true;
            $places[$id] = [(float) ($left / 10), (float) ($top / 10)];
        }

        return $places;
    }
}
