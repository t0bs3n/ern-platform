<?php

namespace App\Atlas;

use App\Models\Researcher;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The setters of App\Atlas\Work for many works at once (R9-09). Only for works that have no rows of the kind yet, which
 * the caller has checked while it holds the lock on the works. The checks are the same.
 */
final class WorkRows
{
    /** The kinds: table and column. */
    public const KINDS = [
        'topics' => ['work_topics', 'topic'],
        'themes' => ['work_themes', 'theme'],
        'countries' => ['work_countries', 'country'],
    ];

    private const CHUNK = 1000;

    /**
     * Compared in PHP, letter for letter: the database of the server does not tell capitals and accents apart.
     *
     * @param  array<mixed>  $values
     * @return list<string> without repeats
     */
    public static function checked(string $column, array $values): array
    {
        [$allowed, $max] = match ($column) {
            'topic' => [Topics::keys(), Topics::MAX_PER_WORK],
            'theme' => [Topics::themeKeys(), Topics::MAX_THEMES_PER_WORK],
            'country' => [Countries::codes(), Countries::MAX_PER_WORK],
        };
        foreach ($values as $value) {
            if (! is_string($value) || ! in_array($value, $allowed, true)) {
                throw new InvalidArgumentException('A '.$column.' is not in the list.');
            }
        }
        $values = array_values(array_unique($values));
        if (count($values) > $max) {
            throw new InvalidArgumentException('At most '.$max.' per work ('.$column.').');
        }

        return $values;
    }

    /**
     * @param  key-of<self::KINDS>  $kind
     * @param  array<int, list<string>>  $byWork  the keys by the id of the work
     */
    public static function insert(string $type, string $kind, array $byWork): void
    {
        [$table, $column] = self::KINDS[$kind];
        $rows = [];
        foreach ($byWork as $id => $values) {
            foreach (self::checked($column, $values) as $value) {
                $rows[] = ['work_type' => $type, 'work_id' => $id, $column => $value];
            }
        }
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            DB::table($table)->insert($chunk);
        }
    }

    /**
     * Puts the id of the record in place of the key that the file has for a person.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, string>  $skip  rows with a problem already
     * @return array<int, string> the rows that name somebody who is not there
     */
    public static function nameToId(array &$rows, array $skip = []): array
    {
        // The key with a letter in front: PHP would make "12" and "012" numbers.
        $people = Researcher::query()->whereNotNull('literature_key')->get(['id', 'literature_key'])->mapWithKeys(fn (Researcher $p) => ['k'.$p->literature_key => $p->id])->all();
        $problems = [];
        foreach (array_diff_key($rows, $skip) as $number => $row) {
            $ids = array_map(fn (string $key) => $people['k'.$key] ?? null, $row['people']);
            if (in_array(null, $ids, true)) {
                $problems[$number] = 'person not in the database (import the people first)';

                continue;
            }
            $rows[$number]['people'] = $ids;
        }

        return $problems;
    }

    /**
     * Everybody who objected, for the counts of a trial run. people() decides itself, under a lock.
     *
     * @return array<int, true>
     */
    public static function objected(): array
    {
        return Researcher::query()->where(fn ($query) => $query->where('state', Researcher::OBJECTED)->orWhereNotNull('objected_at'))->pluck('id')->mapWithKeys(fn ($id) => [(int) $id => true])->all();
    }

    /**
     * Connects people. Somebody who objected is left out, always: the state is read here under a lock, in the order
     * in which an objection takes it.
     *
     * @param  array<int, list<int>>  $byWork  researcher ids in their order, by the id of the work
     * @return array{connected: int, left_out: int}
     */
    public static function people(string $type, array $byWork): array
    {
        return DB::transaction(function () use ($type, $byWork): array {
            $ids = $byWork === [] ? [] : array_values(array_unique(array_merge(...array_values($byWork))));
            sort($ids);
            $free = [];
            foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                foreach (Researcher::query()->whereKey($chunk)->orderBy('id')->lockForUpdate()->get(['id', 'state', 'objected_at']) as $person) {
                    $free[$person->id] = $person->state !== Researcher::OBJECTED && $person->objected_at === null;
                }
            }

            $rows = [];
            $leftOut = 0;
            foreach ($byWork as $work => $people) {
                $position = 0;
                foreach (array_values(array_unique($people)) as $id) {
                    if (! ($free[$id] ?? throw new InvalidArgumentException('A person does not exist.'))) {
                        $leftOut++;

                        continue;
                    }
                    $rows[] = ['work_type' => $type, 'work_id' => $work, 'researcher_id' => $id, 'position' => ++$position];
                }
            }
            foreach (array_chunk($rows, self::CHUNK) as $chunk) {
                DB::table('work_researchers')->insert($chunk);
            }

            return ['connected' => count($rows), 'left_out' => $leftOut];
        });
    }
}
