<?php

namespace App\Atlas;

use App\Database\PublicationImportFile;
use App\Models\ConferenceAbstract;
use App\Models\Publication;
use App\Teaching\WithheldTalks;
use Illuminate\Support\Facades\DB;

/**
 * Brings the works of the literature database in (R9-09). plan() only reads, write() only writes, so the trial run and
 * the import decide the same.
 *
 * An entry that is in the database keeps everything it has, and above all its review. Only what is empty is filled, each
 * kind as a whole; the number of citations follows the newer day.
 */
final class ImportWorks
{
    private const CHUNK = 200;

    private const KIND = 'publication';

    /** What a known entry can be given, with the words of the report. */
    public const FILLS = [
        'topics' => 'topics', 'themes' => 'themes', 'countries' => 'countries', 'people' => 'people', 'method' => 'method',
        'keywords' => 'keywords', 'venue' => 'venue', 'literature_id' => 'connection', 'citations' => 'citations',
    ];

    /** The rows of the file that are being written, for the message when the database refuses them. */
    public string $at = '';

    /** @var array<int, array{literature_id: ?string, doi: ?string, kept: int, surname: string, initial: ?string, authors: string}> */
    private array $entries = [];

    /** @var array<string, array<int|string, mixed>> */
    private array $index = [];

    /** Whether works that nobody has reviewed are published. A missing value means no. */
    public static function publishesUnreviewed(): bool
    {
        return config('ern.literature_first_import') === true;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    public function plan(array $rows): array
    {
        $this->readEntries();
        $problems = [];

        $abstracts = ConferenceAbstract::query()->whereNotNull('literature_id')->pluck('literature_id')->mapWithKeys(fn ($id) => ['k'.$id => true])->all();
        foreach ($rows as $number => $row) {
            if (isset($abstracts['k'.$row['literature_id']])) {
                $problems[$number] = 'literature id belongs to an ERN abstract';

                continue;
            }
        }
        $problems += WorkRows::nameToId($rows, $problems);

        $plan = ['rows' => $rows, 'problems' => $problems] + $this->match($rows);
        $plan['counts'] = $this->numbers($plan);
        [$this->entries, $this->index] = [[], []];

        return $plan;
    }

    /**
     * Which row leads to which entry, for the note of the trial run (R1-93). Not what is filled and not who objected: both are read
     * again at the import, and normal work on the site must not stop it.
     *
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    public function decided(array $plan): array
    {
        $decided = array_intersect_key($plan, array_flip(['known', 'new', 'give_id', 'merged', 'other_id', 'ambiguous']));
        // By row: an entry that is found another way now is still the same entry.
        array_walk($decided, fn (array &$list) => ksort($list));

        return $decided + ['people' => array_column($plan['rows'], 'people')];
    }

    /**
     * Inside a transaction.
     *
     * @param  array<string, mixed>  $plan
     * @return array{new: int, completed: int, connected: int, left_out: int}
     */
    public function write(array $plan): array
    {
        $counts = ['new' => 0, 'completed' => 0, 'connected' => 0, 'left_out' => 0];

        // Known entries first and by id: the lock order of a merge.
        $rowOf = array_flip($plan['known']);
        ksort($rowOf);
        foreach (array_chunk($rowOf, self::CHUNK, true) as $chunk) {
            $this->at = min($chunk).' to '.max($chunk);
            $rows = [];
            foreach ($this->fills($chunk, $plan['rows'], lock: true) as $id => $fill) {
                $columns = array_diff_key($fill, WorkRows::KINDS, ['people' => true]);
                if ($columns !== []) {
                    // Not through the model: no date of the entry changes, nobody has edited it.
                    DB::table('publications')->where('id', $id)->update($columns);
                }
                foreach (array_diff_key($fill, $columns) as $kind => $values) {
                    $rows[$kind][$id] = $values;
                }
                $counts['completed'] += $fill === [] ? 0 : 1;
            }
            $this->insertRows($rows, $counts);
        }
        foreach ($plan['give_id'] as $number => $id) {
            $this->at = $number.' to '.$number;
            DB::table('publications')->where('id', $id)->whereNull('literature_id')->update(['literature_id' => $plan['rows'][$number]['literature_id']]);
        }

        $slugs = array_flip(Publication::query()->pluck('slug')->all());
        $now = now()->toDateTimeString();
        foreach (array_chunk($plan['new'], self::CHUNK) as $numbers) {
            $this->at = min($numbers).' to '.max($numbers);
            $insert = [];
            foreach ($numbers as $number) {
                $row = $plan['rows'][$number];
                [$status, $review] = self::standing($row['review']);
                $slug = Publication::firstFree(Publication::slugBase($row['authors'], $row['year']), fn (string $slug) => isset($slugs[$slug]));
                $slugs[$slug] = true;
                $insert[] = array_diff_key($row, WorkRows::KINDS, ['people' => true]) + [
                    'slug' => $slug, 'source' => 'literature', 'status' => $status, 'checked_at' => $review === Publication::REVIEWED ? $now : null,
                    'created_at' => $now, 'updated_at' => $now,
                ];
                $insert[array_key_last($insert)]['review'] = $review;
            }
            DB::table('publications')->insert($insert);

            $rowByKey = [];
            foreach ($numbers as $number) {
                $rowByKey['k'.$plan['rows'][$number]['literature_id']] = $plan['rows'][$number];
            }
            $rows = [];
            foreach (DB::table('publications')->whereIn('literature_id', array_column($insert, 'literature_id'))->pluck('literature_id', 'id') as $id => $key) {
                foreach ([...array_keys(WorkRows::KINDS), 'people'] as $kind) {
                    if ($rowByKey['k'.$key][$kind] !== []) {
                        $rows[$kind][$id] = $rowByKey['k'.$key][$kind];
                    }
                }
            }
            $this->insertRows($rows, $counts);
            $counts['new'] += count($numbers);
        }

        return $counts;
    }

    /** @return array{string, string} status and review of a new work */
    private static function standing(string $review): array
    {
        return match (true) {
            $review === Publication::REVIEWED => [Publication::PUBLISHED, Publication::REVIEWED],
            $review === Publication::OPEN && self::publishesUnreviewed() => [Publication::PUBLISHED, Publication::OPEN],
            default => [Publication::HIDDEN, Publication::UNCLEAR],
        };
    }

    /**
     * @param  array<string, array<int, list<mixed>>>  $rows
     * @param  array{new: int, completed: int, connected: int, left_out: int}  $counts
     */
    private function insertRows(array $rows, array &$counts): void
    {
        foreach ($rows as $kind => $byWork) {
            if ($kind !== 'people') {
                WorkRows::insert(self::KIND, $kind, $byWork);

                continue;
            }
            foreach (WorkRows::people(self::KIND, $byWork) as $what => $number) {
                $counts[$what] += $number;
            }
        }
    }

    /** What the matching needs of every entry, of any status. The merges are followed to the kept entry. */
    private function readEntries(): void
    {
        $this->entries = [];
        $this->index = ['id' => [], 'doi' => [], 'title' => []];
        $into = [];
        foreach (DB::table('publications')->select(['id', 'title', 'authors', 'year', 'doi', 'literature_id', 'merged_into_id'])->lazyById(1000) as $row) {
            $id = (int) $row->id;
            $doi = $row->doi === null ? null : mb_strtolower((string) $row->doi);
            $this->entries[$id] = ['literature_id' => $row->literature_id, 'doi' => $doi, 'kept' => $id,
                'surname' => self::folded(Publication::firstSurname((string) $row->authors)), 'initial' => self::initial((string) $row->authors), 'authors' => md5(self::folded((string) $row->authors))];
            if ($row->merged_into_id !== null) {
                $into[$id] = (int) $row->merged_into_id;
            }
            if ($row->literature_id !== null) {
                $this->index['id']['k'.$row->literature_id] = $id;
            }
            if ($doi !== null) {
                $this->index['doi'][$doi] = $id;
            }
            $title = PublicationImportFile::titleKey(['title' => (string) $row->title, 'year' => (int) $row->year]);
            if ($title !== null) {
                $this->index['title'][$title][] = $id;
            }
        }
        foreach ($into as $id => $target) {
            for ($step = 0; $step < 10 && isset($into[$target]); $step++) {
                $target = $into[$target];
            }
            $this->entries[$id]['kept'] = $target;
        }
    }

    /**
     * Which entry a row stands for. In passes over the whole file, so the order of the rows does not matter: the id,
     * then the DOI, then title, year and first author. Two works called "Editorial" in one year must not give one
     * author the other one's people, so the first author's family name and initial have to agree too.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{known: array<int, int>, how: array<int, string>, new: list<int>, give_id: array<int, int>, merged: list<int>, other_id: list<int>, ambiguous: list<int>, same_title: list<int>}
     */
    private function match(array $rows): array
    {
        $known = $how = $give = [];
        $merged = $otherId = $ambiguous = $sameTitle = [];
        $claimed = [];
        // A row that leads to a merged entry: it counts for the kept one, unless that has a row of its own or belongs to another row.
        $take = function (int $number, int $entry, string $by, bool $barred = false) use (&$known, &$how, &$give, &$merged, &$claimed): void {
            $kept = $this->entries[$entry]['kept'];
            if ($kept !== $entry && ($barred || $by === 'id' || $this->entries[$kept]['literature_id'] !== null || isset($claimed[$kept]))) {
                $merged[] = $number;
                if ($this->entries[$entry]['literature_id'] === null) {
                    $give[$number] = $entry; // So the links of this id still lead to the kept entry.
                    $claimed[$entry] = true;
                }

                return;
            }
            $known[$number] = $kept;
            $how[$number] = $by;
            $claimed[$kept] = $claimed[$entry] = true;
        };

        $rest = [];
        foreach ($rows as $number => $row) {
            $entry = $this->index['id']['k'.$row['literature_id']] ?? null;
            $entry === null ? $rest[$number] = $row : $take($number, $entry, 'id');
        }

        // A row that names an entry itself comes before one that only leads to it through a merge.
        $titles = [];
        $direct = $through = [];
        foreach ($rest as $number => $row) {
            $entry = $row['doi'] === null ? null : ($this->index['doi'][$row['doi']] ?? null);
            if ($entry === null) {
                $titles[$number] = $row;
            } elseif ($this->entries[$entry]['kept'] === $entry) {
                $direct[$number] = $entry;
            } else {
                $through[$number] = $entry;
            }
        }
        asort($through); // Two merged entries of one kept entry: the older one counts, not the first row.
        foreach ($direct + $through as $number => $entry) {
            if ($this->entries[$entry]['literature_id'] !== null || isset($claimed[$entry])) {
                $otherId[] = $number;
            } else {
                $take($number, $entry, 'doi');
            }
        }

        $new = [];
        $inFile = [];
        $notFor = $this->contested($titles, $claimed);
        $fits = [];
        foreach ($titles as $number => $row) {
            $fits[$number] = ($notFor[$number] ?? null) === true ? [] : array_values(array_filter($this->index['title'][(string) PublicationImportFile::titleKey($row)] ?? [],
                fn (int $id) => ! isset($claimed[$id]) && ! isset($notFor[$number][$id]) && $this->couldBe($id, $row)));
        }
        // First the rows that fit an entry itself, then those that only lead to one through a merge, and each by the oldest
        // entry they fit: the order in the file must not decide.
        $rank = array_map(function (array $ids): array {
            $itself = array_filter($ids, fn (int $id) => $this->entries[$id]['kept'] === $id);

            return $itself !== [] ? [0, min($itself)] : [1, $ids === [] ? PHP_INT_MAX : min($ids)];
        }, $fits);
        asort($rank);
        foreach (array_keys($rank) as $number) {
            $row = $titles[$number];
            if (($notFor[$number] ?? null) === true) {
                $ambiguous[] = $number;

                continue;
            }
            $title = PublicationImportFile::titleKey($row);
            $same = $title === null ? [] : ($this->index['title'][$title] ?? []);
            $fitting = array_filter($fits[$number], fn (int $id) => ! isset($claimed[$id]));
            $targets = [];
            foreach ($fitting as $id) {
                // The kept entry itself before one that was merged into it.
                $kept = $this->entries[$id]['kept'];
                $targets[$kept] = ($targets[$kept] ?? null) === $kept ? $kept : $id;
            }
            if (count($targets) > 1) {
                $ambiguous[] = $number;
            } elseif ($targets !== []) {
                $take($number, reset($targets), 'title', barred: isset($notFor[$number][array_key_first($targets)]));
            } else {
                $new[] = $number;
                if ($title !== null && ($same !== [] || isset($inFile[$title]))) {
                    $sameTitle[] = $number;
                }
                $inFile[(string) $title] = true;
            }
        }

        foreach ([&$new, &$merged, &$otherId, &$ambiguous, &$sameTitle] as &$list) {
            sort($list);
        }

        return ['known' => $known, 'how' => $how, 'new' => $new, 'give_id' => $give, 'merged' => $merged, 'other_id' => $otherId, 'ambiguous' => $ambiguous, 'same_title' => $sameTitle];
    }

    /**
     * Whether an entry with the title and the year of the row can be the same work.
     *
     * @param  array<string, mixed>  $row
     */
    private function couldBe(int $id, array $row): bool
    {
        $entry = $this->entries[$id];
        // A merged entry often has no DOI any more: the one of the entry it leads to counts as well.
        $dois = array_filter([$entry['doi'], $this->entries[$entry['kept']]['doi']], fn (?string $doi) => $doi !== null);

        return $entry['literature_id'] === null
            && ($row['doi'] === null || array_diff($dois, [$row['doi']]) === [])
            && $entry['surname'] === self::folded(Publication::firstSurname($row['authors']))
            && ($entry['initial'] === null || ($initial = self::initial($row['authors'])) === null || $entry['initial'] === $initial);
    }

    /** The first letter of the first author's given name. Null when the line has none, as for an organization. */
    private static function initial(string $authors): ?string
    {
        $given = self::folded(explode(',', $authors)[1] ?? '');

        return preg_match('/[\p{L}\p{N}]/u', $given, $found) === 1 ? $found[0] : null;
    }

    /**
     * Several rows that fit one entry by title: only the one with the same author line may have it. When that is not
     * exactly one, nobody can say, whatever the order of the rows.
     *
     * @param  array<int, array<string, mixed>>  $titles
     * @param  array<int, bool>  $claimed
     * @return array<int, true|array<int, true>> by row: true when it cannot be decided, or the entries that belong to another row
     */
    private function contested(array $titles, array $claimed): array
    {
        $rowsOf = [];
        foreach ($titles as $number => $row) {
            foreach ($this->index['title'][(string) PublicationImportFile::titleKey($row)] ?? [] as $id) {
                if (! isset($claimed[$id]) && $this->couldBe($id, $row)) {
                    $rowsOf[$id][] = $number;
                }
            }
        }

        $notFor = [];
        foreach ($rowsOf as $id => $numbers) {
            if (count($numbers) < 2) {
                continue;
            }
            $exact = array_filter($numbers, fn (int $number) => md5(self::folded($titles[$number]['authors'])) === $this->entries[$id]['authors']);
            foreach ($numbers as $number) {
                if (count($exact) !== 1) {
                    $notFor[$number] = true;
                } elseif (! in_array($number, $exact, true) && ($notFor[$number] ?? null) !== true) {
                    $notFor[$number][$id] = true;
                }
            }
        }

        return $notFor;
    }

    /**
     * What each known entry gets: the columns with their values, and the kinds of rows it has none of.
     *
     * @param  array<int, int>  $rowOf  the row by the id of the entry
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function fills(array $rowOf, array $rows, bool $lock = false): array
    {
        $ids = array_keys($rowOf);
        $entries = DB::table('publications')->whereIn('id', $ids)->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())
            ->get(['id', 'status', 'literature_id', 'venue', 'method', 'keywords', 'citations', 'citations_on', 'people_by_hand']);
        $has = [];
        foreach ([...array_map(fn (array $kind) => $kind[0], WorkRows::KINDS), 'people' => 'work_researchers'] as $kind => $table) {
            $has[$kind] = array_flip(DB::table($table)->where('work_type', self::KIND)->whereIn('work_id', $ids)->distinct()
                ->when($lock, fn ($query) => $query->sharedLock())->pluck('work_id')->all());
        }

        $fills = [];
        foreach ($entries as $entry) {
            $id = (int) $entry->id;
            $row = $rows[$rowOf[$id]];
            $fill = [];
            // Merged since the plan: the next run counts the row for the kept entry.
            if ($entry->status === Publication::MERGED) {
                $fills[$id] = $fill;

                continue;
            }
            foreach (['literature_id', 'venue', 'method', 'keywords'] as $column) {
                if (blank($entry->{$column}) && filled($row[$column])) {
                    $fill[$column] = $row[$column];
                }
            }
            $day = $entry->citations_on === null ? null : substr((string) $entry->citations_on, 0, 10);
            if ($row['citations'] !== null && ($day === null || $row['citations_on'] >= $day)
                && ($day !== $row['citations_on'] || $entry->citations === null || (int) $entry->citations !== $row['citations'])) {
                $fill += ['citations' => $row['citations'], 'citations_on' => $row['citations_on']];
            }
            foreach (array_keys($has) as $kind) {
                if ($row[$kind] !== [] && ! isset($has[$kind][$id]) && ! ($kind === 'people' && $entry->people_by_hand)) {
                    $fill[$kind] = $row[$kind];
                }
            }
            // Nobody left to connect is no change: a second run of the same file must find nothing to do.
            if (isset($fill['people']) && $this->free($fill['people']) === []) {
                unset($fill['people']);
            }
            $fills[$id] = $fill;
        }

        return $fills;
    }

    /** @var array<int, bool>|null */
    private ?array $objected = null;

    /**
     * Without the people who objected. Only for the counts and the question whether there is anything to do:
     * WorkRows::people() decides itself, under a lock.
     *
     * @param  list<int>  $people
     * @return list<int>
     */
    private function free(array $people): array
    {
        $this->objected ??= WorkRows::objected();

        return array_values(array_filter($people, fn (int $id) => ! isset($this->objected[$id])));
    }

    /**
     * The counts for the report.
     *
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    private function numbers(array $plan): array
    {
        $this->objected = null;
        $standing = ['reviewed' => 0, 'open' => 0, 'hidden' => 0];
        $types = array_fill_keys(array_keys(Publication::TYPES), 0);
        $connected = $leftOut = 0;
        $connect = function (array $people) use (&$connected, &$leftOut): void {
            $free = count($this->free($people));
            $connected += $free;
            $leftOut += count($people) - $free;
        };
        foreach ($plan['new'] as $number) {
            $row = $plan['rows'][$number];
            [$status, $review] = self::standing($row['review']);
            $standing[$status === Publication::HIDDEN ? 'hidden' : $review]++;
            $types[$row['type']]++;
            if (! isset($plan['problems'][$number])) {
                $connect($row['people']);
            }
        }

        $filled = array_fill_keys(array_keys(self::FILLS), 0);
        $completed = 0;
        $known = array_diff_key($plan['known'], $plan['problems']);
        foreach (array_chunk(array_flip($known), 500, true) as $chunk) {
            foreach ($this->fills($chunk, $plan['rows']) as $fill) {
                $completed += $fill === [] ? 0 : 1;
                foreach (array_intersect_key($fill, $filled) as $kind => $values) {
                    $filled[$kind]++;
                }
                $connect($fill['people'] ?? []);
            }
        }

        return ['standing' => $standing, 'types' => $types, 'filled' => $filled, 'completed' => $completed, 'unchanged' => count($known) - $completed,
            'connected' => $connected, 'left_out' => $leftOut, 'how' => array_count_values($plan['how']) + ['id' => 0, 'doi' => 0, 'title' => 0]];
    }

    /** A name or an author line, folded like a title. One that folding would lose (Chinese) stays as it is. */
    private static function folded(string $name): string
    {
        return PublicationImportFile::losesLetters($name) ? mb_strtolower($name) : WithheldTalks::fold($name);
    }
}
