<?php

namespace App\Atlas;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * How many public works each topic has with each method, country or second topic, and where the gaps are (R9-22). The same
 * rule as in public/js/atlas.js: an even mix would give at least 8 works, and there is less than half of that.
 */
final class GapTable
{
    public const BY = ['method' => 'Topics by method', 'country' => 'Topics by country', 'topic' => 'Topics by second topic'];

    private const COUNTRIES = 12;

    /**
     * @param  array<string, string>  $columns  key => name
     * @param  array<string, array<string, int>>  $cells  topic => column => works, the topics with most works first
     */
    private function __construct(public readonly string $by, public readonly array $columns, public readonly array $cells) {}

    public static function by(string $by): self
    {
        [$columns, $rows] = match ($by) {
            'method' => [
                collect(Methods::keys())->mapWithKeys(fn (string $key) => [$key => Methods::short($key)])->all(),
                DB::query()->fromSub(PublicWorks::rows('work_topics'), 'first')
                    ->joinSub(WorkPart::works(), 'works', fn ($join) => $join->on('works.work_type', '=', 'first.work_type')->on('works.work_id', '=', 'first.work_id'))
                    ->whereNotNull('works.method')->groupBy('first.topic', 'works.method')->selectRaw('first.topic as topic, works.method as other, count(*) as n'),
            ],
            'country' => [$countries = self::countries(), self::pairs('work_countries', 'country')->whereIn('second.country', array_keys($countries))],
            'topic' => [
                collect(Topics::keys())->mapWithKeys(fn (string $key) => [$key => Topics::short($key)])->all(),
                self::pairs('work_topics', 'topic')->whereColumn('second.topic', '<>', 'first.topic'),
            ],
        };
        $cells = array_fill_keys(Topics::keys(), array_fill_keys(array_keys($columns), 0));
        foreach ($rows->get() as $row) {
            if (isset($cells[$row->topic][$row->other])) {
                $cells[$row->topic][$row->other] = (int) $row->n;
            }
        }
        uasort($cells, fn (array $a, array $b) => array_sum($b) <=> array_sum($a));

        return new self($by, $columns, $cells);
    }

    /** What an even mix would give: every topic spread over the columns like all works together. */
    public function even(string $topic, string $column): float
    {
        $all = array_sum(array_map(array_sum(...), $this->cells));

        return $all === 0 ? 0.0 : array_sum($this->cells[$topic]) * array_sum(array_column($this->cells, $column)) / $all;
    }

    /** @return list<array{topic: string, column: string, works: int, even: int}> The widest first. A pair of topics stands here once. */
    public function gaps(): array
    {
        $gaps = [];
        $order = array_flip(Topics::keys());
        foreach ($this->cells as $topic => $row) {
            foreach ($row as $column => $works) {
                $even = $this->even($topic, $column);
                $twice = $this->by === 'topic' && $order[$topic] >= $order[$column];
                if (! $twice && $even >= 8 && $works < $even / 2) {
                    $gaps[] = ['topic' => $topic, 'column' => $column, 'works' => $works, 'even' => (int) round($even), 'missing' => $even - $works];
                }
            }
        }
        usort($gaps, fn (array $a, array $b) => $b['missing'] <=> $a['missing']);

        return array_map(fn (array $gap) => array_diff_key($gap, ['missing' => 0]), $gaps);
    }

    /** Inside a sentence: "studied with surveys". */
    public function how(string $column): string
    {
        return match ($this->by) {
            'method' => (string) Methods::phrase($column),
            'country' => 'in '.$this->columns[$column],
            default => 'together with “'.$this->columns[$column].'”',
        };
    }

    private static function pairs(string $table, string $column): Builder
    {
        return DB::query()->fromSub(PublicWorks::rows('work_topics'), 'first')
            ->join($table.' as second', fn ($join) => $join->on('second.work_type', '=', 'first.work_type')->on('second.work_id', '=', 'first.work_id'))
            ->groupBy('first.topic', 'second.'.$column)->selectRaw('first.topic as topic, second.'.$column.' as other, count(*) as n');
    }

    /** @return array<string, string> The twelve countries with most works, in the order of the files. */
    private static function countries(): array
    {
        $counts = PublicWorks::rows('work_countries')->groupBy('country')->orderBy('country')->selectRaw('country, count(*) as n')->pluck('n', 'country')
            ->filter(fn ($works, string $code) => Countries::exists($code))->map(fn ($works) => (int) $works)->sortDesc()->take(self::COUNTRIES);

        return $counts->map(fn (int $works, string $code) => (string) Countries::label($code))->all();
    }
}
