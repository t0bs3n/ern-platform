<?php

namespace App\Atlas;

use App\Models\Researcher;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Rows beside a work that does not exist any more (R9-15). They have no foreign key, because `work_id` points to two
 * tables. It looks first and deletes by key, so that it never holds up an import.
 */
final class OrphanRows
{
    private const TABLES = ['work_topics', 'work_themes', 'work_countries', 'work_researchers'];

    private const WORKS = ['publication' => 'publications', 'abstract' => 'conference_abstracts'];

    /** @return int how many rows went */
    public static function delete(): int
    {
        $gone = 0;
        foreach (self::TABLES as $table) {
            foreach (self::WORKS as $type => $works) {
                $ids = DB::table($table)->where('work_type', $type)
                    ->whereNotExists(fn (Builder $query) => $query->from($works)->select(DB::raw('1'))->whereColumn($works.'.id', $table.'.work_id'))
                    ->distinct()->orderBy('work_id')->pluck('work_id')->all();
                foreach (array_chunk($ids, 500) as $chunk) {
                    $rows = fn (): Builder => DB::table($table)->where('work_type', $type)->whereIn('work_id', $chunk);
                    $gone += $table === 'work_researchers' ? self::people($rows) : $rows()->delete();
                }
            }
        }

        return $gone + self::links();
    }

    /** @param  callable(): Builder  $rows */
    private static function people(callable $rows): int
    {
        return DB::transaction(function () use ($rows): int {
            // The people first, then the rows: the order of App\Atlas\Work::setPeople(). The 90 days of a person
            // without works begin now.
            $people = Researcher::query()->whereKey($rows()->distinct()->pluck('researcher_id'))->orderBy('id')->lockForUpdate()->pluck('id');
            Researcher::query()->whereKey($people)->update(['updated_at' => now()]);

            return $rows()->delete();
        }, 3);
    }

    private static function links(): int
    {
        $gone = 0;
        foreach (['from_id', 'to_id'] as $end) {
            $query = DB::table('work_links')->select($end)->distinct();
            foreach (self::WORKS as $works) {
                $query->whereNotExists(fn (Builder $part) => $part->from($works)->select(DB::raw('1'))->whereColumn($works.'.literature_id', 'work_links.'.$end));
            }
            foreach (array_chunk($query->pluck($end)->all(), 500) as $chunk) {
                $gone += DB::table('work_links')->whereIn($end, $chunk)->delete();
            }
        }

        return $gone;
    }
}
