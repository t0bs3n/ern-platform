<?php

namespace App\Atlas;

use App\Database\PublicationImportFile;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\Publication;
use Illuminate\Support\Facades\DB;

/**
 * Gives the ERN conference abstracts their topics, themes, countries, method and people (R9-10). plan() only reads,
 * write() only writes, so the trial run and the import decide the same.
 *
 * Nothing is created, and nothing that is printed changes: only what is empty is filled, each kind as a whole. In every
 * doubt a row is listed and skipped, because a wrong person under a talk would go unnoticed.
 */
final class ImportErnAbstracts
{
    private const CHUNK = 100;

    private const KIND = 'abstract';

    /** What an abstract can be given, with the words of the report. */
    public const FILLS = ['topics' => 'topics', 'themes' => 'themes', 'countries' => 'countries', 'people' => 'people', 'method' => 'method', 'literature_id' => 'connection'];

    /** The rows of the file that are being written, for the message when the database refuses them. */
    public string $at = '';

    /** @var array<int, true> */
    private array $objected = [];

    /** @var array<int, string> the short name of each conference by its id */
    private array $slugs = [];

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    public function plan(array $rows): array
    {
        $publications = Publication::query()->whereNotNull('literature_id')->pluck('literature_id')->mapWithKeys(fn ($id) => ['k'.$id => true])->all();
        $problems = [];
        foreach ($rows as $number => $row) {
            if (isset($publications['k'.$row['literature_id']])) {
                $problems[$number] = 'literature id belongs to a publication';
            }
        }
        $problems += WorkRows::nameToId($rows, $problems);

        $plan = ['rows' => $rows, 'problems' => $problems] + $this->match($rows);
        $plan['counts'] = $this->numbers($plan);

        return $plan;
    }

    /**
     * Which row leads to which talk, for the note of the trial run (R1-93). Not what is filled and not who objected: both are read
     * again at the import, and normal work on the site must not stop it.
     *
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    public function decided(array $plan): array
    {
        $decided = array_intersect_key($plan, array_flip(['known', 'none', 'several', 'other_id']));
        // By row: an entry that is found another way now is still the same entry.
        array_walk($decided, fn (array &$list) => ksort($list));

        return $decided + ['people' => array_column($plan['rows'], 'people')];
    }

    /**
     * Inside a transaction.
     *
     * @param  array<string, mixed>  $plan
     * @return array{completed: int, connected: int, left_out: int}
     */
    public function write(array $plan): array
    {
        $counts = ['completed' => 0, 'connected' => 0, 'left_out' => 0];
        $this->objected = WorkRows::objected();

        // By id, as everybody who locks several abstracts.
        $rowOf = array_flip($plan['known']);
        ksort($rowOf);
        foreach (array_chunk($rowOf, self::CHUNK, true) as $chunk) {
            $this->at = min($chunk).' to '.max($chunk);
            $byKind = [];
            foreach ($this->fills($chunk, $plan, lock: true) as $id => [$abstract, $fill]) {
                if (isset($fill['literature_id'])) {
                    $abstract->forceFill(['literature_id' => $fill['literature_id']]);
                }
                if (isset($fill['method'])) {
                    $abstract->setMethod($fill['method']);
                }
                if ($abstract->isDirty()) {
                    // No date changes: nobody has edited it. Through the model, so that its check of the withheld talks runs.
                    $abstract->timestamps = false;
                    $abstract->save();
                }
                foreach (array_diff_key($fill, ['literature_id' => true, 'method' => true]) as $kind => $values) {
                    $byKind[$kind][$id] = $values;
                }
                $counts['completed'] += $fill === [] ? 0 : 1;
            }
            foreach (array_intersect_key($byKind, WorkRows::KINDS) as $kind => $byWork) {
                WorkRows::insert(self::KIND, $kind, $byWork);
            }
            foreach (WorkRows::people(self::KIND, $byKind['people'] ?? []) as $what => $number) {
                $counts[$what] += $number;
            }
        }

        return $counts;
    }

    /**
     * By id first, for the whole file. Then by conference and title, decided on numbers and never on the order of the rows.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{known: array<int, int>, how: array<int, string>, none: list<int>, several: list<int>, other_id: list<int>, retitled: list<int>}
     */
    private function match(array $rows): array
    {
        $this->slugs = Conference::query()->pluck('slug', 'id')->all();
        $byId = $byTitle = $hasId = $titleOf = $conferenceOf = [];
        foreach (ConferenceAbstract::query()->orderBy('id')->get(['id', 'conference_id', 'title', 'literature_id']) as $abstract) {
            if ($abstract->literature_id !== null) {
                $byId['k'.$abstract->literature_id] = $abstract->id;
                $hasId[$abstract->id] = true;
            }
            $titleOf[$abstract->id] = $this->keyOf($abstract);
            $conferenceOf[$abstract->id] = $this->slugs[$abstract->conference_id] ?? '';
            $byTitle[$titleOf[$abstract->id]][] = $abstract->id;
        }

        $known = $how = $none = $several = $other = $wanted = $retitled = $disputed = [];
        foreach ($rows as $number => $row) {
            $key = self::titleKey($row['conference'], $row['title']);
            $found = $byTitle[$key] ?? [];
            $id = $byId['k'.$row['literature_id']] ?? null;
            if ($id !== null && $conferenceOf[$id] === $row['conference'] && ($found === [] || in_array($id, $found, true))) {
                $known[$number] = $id;
                $how[$number] = 'id';
                if ($titleOf[$id] !== $key) {
                    $retitled[] = $number;
                }

                continue;
            }
            // The id says one abstract, the conference or the title another: the ids of the file are mixed up.
            if ($id !== null) {
                $other[] = $number;
                $disputed += array_flip($found);

                continue;
            }
            if ($found === []) {
                $none[] = $number;
            } elseif (count($found) > 1) {
                $several[] = $number;
            } elseif (isset($hasId[$found[0]])) {
                $other[] = $number;
            } else {
                $wanted[$found[0]][] = $number;
            }
        }
        foreach ($wanted as $id => $numbers) {
            if (count($numbers) > 1 || isset($disputed[$id])) {
                array_push($several, ...$numbers);

                continue;
            }
            $known[$numbers[0]] = $id;
            $how[$numbers[0]] = 'title';
        }
        sort($several);

        return ['known' => $known, 'how' => $how, 'none' => $none, 'several' => $several, 'other_id' => $other, 'retitled' => $retitled];
    }

    private function keyOf(ConferenceAbstract $abstract): string
    {
        return self::titleKey((string) ($this->slugs[$abstract->conference_id] ?? ''), $abstract->title);
    }

    private static function titleKey(string $conference, string $title): string
    {
        return $conference.' '.PublicationImportFile::foldedTitle($title);
    }

    /**
     * What each abstract is given: only what it does not have.
     *
     * @param  array<int, int>  $rowOf  the row by the id of the abstract
     * @param  array<string, mixed>  $plan
     * @return array<int, array{ConferenceAbstract, array<string, mixed>}>
     */
    private function fills(array $rowOf, array $plan, bool $lock = false): array
    {
        $ids = array_keys($rowOf);
        // Whole rows, never a list of columns: the check of the withheld talks would take a missing recording for none.
        $abstracts = ConferenceAbstract::query()->whereKey($ids)->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->get();
        $has = [];
        foreach ([...array_map(fn (array $kind) => $kind[0], WorkRows::KINDS), 'people' => 'work_researchers'] as $kind => $table) {
            // With a lock, because a plain read inside a transaction shows the state from its beginning.
            $has[$kind] = array_flip(DB::table($table)->where('work_type', self::KIND)->whereIn('work_id', $ids)->distinct()
                ->when($lock, fn ($query) => $query->sharedLock())->pluck('work_id')->all());
        }

        $fills = [];
        foreach ($abstracts as $abstract) {
            $number = $rowOf[$abstract->id];
            $row = $plan['rows'][$number];
            // Taken or given another title since the plan.
            if (($abstract->literature_id !== null && $abstract->literature_id !== $row['literature_id'])
                || ($plan['how'][$number] === 'title' && $this->keyOf($abstract) !== self::titleKey($row['conference'], $row['title']))) {
                continue;
            }
            $fill = [];
            foreach (['literature_id', 'method'] as $column) {
                if (blank($abstract->getAttribute($column)) && $row[$column] !== null) {
                    $fill[$column] = $row[$column];
                }
            }
            foreach (array_keys($has) as $kind) {
                if ($row[$kind] !== [] && ! isset($has[$kind][$abstract->id]) && ! ($kind === 'people' && $abstract->people_by_hand)) {
                    $fill[$kind] = $row[$kind];
                }
            }
            // Nobody left to connect is no change: a second run of the same file must find nothing to do.
            if (isset($fill['people']) && $this->free($fill['people']) === 0) {
                unset($fill['people']);
            }
            $fills[$abstract->id] = [$abstract, $fill];
        }

        return $fills;
    }

    /** @param  list<int>  $people */
    private function free(array $people): int
    {
        return count(array_filter(array_unique($people), fn (int $id) => ! isset($this->objected[$id])));
    }

    /**
     * The counts for the report.
     *
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    private function numbers(array $plan): array
    {
        $this->objected = WorkRows::objected();
        $filled = array_fill_keys(array_keys(self::FILLS), 0);
        $completed = $connected = $leftOut = 0;
        $known = array_diff_key($plan['known'], $plan['problems']);
        foreach (array_chunk(array_flip($known), self::CHUNK, true) as $chunk) {
            foreach ($this->fills($chunk, $plan) as [, $fill]) {
                $completed += $fill === [] ? 0 : 1;
                foreach (array_keys($fill) as $kind) {
                    $filled[$kind]++;
                }
                $free = $this->free($fill['people'] ?? []);
                $connected += $free;
                $leftOut += count(array_unique($fill['people'] ?? [])) - $free;
            }
        }

        return ['filled' => $filled, 'completed' => $completed, 'unchanged' => count($known) - $completed, 'connected' => $connected, 'left_out' => $leftOut,
            'how' => array_count_values($plan['how']) + ['id' => 0, 'title' => 0]];
    }
}
