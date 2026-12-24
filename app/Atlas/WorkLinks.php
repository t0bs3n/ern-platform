<?php

namespace App\Atlas;

use App\Models\ConferenceAbstract;
use App\Models\Publication;
use Illuminate\Support\Facades\DB;

/**
 * The links between public works for the generated files (R9-15). The table holds the ids of the import. Here the links
 * of a merged entry move to the entry that was kept, and a link to a work that is not public disappears.
 */
final class WorkLinks
{
    public const MAX_SIMILAR = 8;

    /** @var array<string, int> "k<literature id>" => number of the work in the file */
    private array $numbers = [];

    /** @var array<int, list<string>> number of the work => its literature ids, its own first */
    private array $ids = [];

    /**
     * @param  array<int, int>  $publications  id => number in the file, for the public ones
     * @param  array<int, int>  $abstracts
     */
    public function __construct(array $publications, array $abstracts)
    {
        $merged = Publication::query()->where('status', Publication::MERGED)->whereNotNull('merged_into_id')->pluck('merged_into_id', 'id')->all();
        $others = [];
        foreach (Publication::query()->whereNotNull('literature_id')->orderBy('id')->pluck('literature_id', 'id') as $id => $key) {
            $at = $id;
            for ($seen = []; isset($merged[$at]) && ! isset($seen[$at]); $at = $merged[$at]) {
                $seen[$at] = true;
            }
            if (isset($publications[$at])) {
                $id === $at ? $this->add($publications[$at], $key) : $others[] = [$publications[$at], $key];
            }
        }
        foreach ($others as [$number, $key]) {
            $this->add($number, $key);
        }
        foreach (ConferenceAbstract::query()->whereNotNull('literature_id')->orderBy('id')->pluck('literature_id', 'id') as $id => $key) {
            if (isset($abstracts[$id])) {
                $this->add($abstracts[$id], $key);
            }
        }
    }

    private function add(int $number, string $key): void
    {
        $this->numbers['k'.$key] = $number;
        $this->ids[$number][] = $key;
    }

    /**
     * @param  list<int>  $numbers  a portion of the works
     * @param  array<int, int>  $citations  number => how often the work was cited
     * @return array<int, array{list<int>, list<int>}> number => [cites, similar]
     */
    public function of(array $numbers, array $citations): array
    {
        $wanted = [];
        foreach ($numbers as $number) {
            array_push($wanted, ...($this->ids[$number] ?? []));
        }
        $rows = [];
        foreach (array_chunk($wanted, 500) as $chunk) {
            foreach (DB::table('work_links')->whereIn('from_id', $chunk)->get(['from_id', 'to_id', 'kind']) as $row) {
                $to = $this->numbers['k'.$row->to_id] ?? null;
                if ($to !== null) {
                    $rows['k'.$row->from_id][$row->kind][] = $to;
                }
            }
        }

        $links = [];
        foreach ($numbers as $number) {
            $cites = $similar = [];
            foreach ($this->ids[$number] ?? [] as $place => $key) {
                foreach ($rows['k'.$key]['cites'] ?? [] as $to) {
                    $cites[$to] = $to;
                }
                foreach ($rows['k'.$key]['similar'] ?? [] as $to) {
                    // The links of the entry itself go before those of a merged one, then the more cited work.
                    $similar[$to] ??= [$place === 0 ? 0 : 1, -($citations[$to] ?? 0), $to];
                }
            }
            unset($cites[$number], $similar[$number]);
            sort($cites);
            usort($similar, fn (array $a, array $b) => $a <=> $b);
            $links[$number] = [$cites, array_column(array_slice($similar, 0, self::MAX_SIMILAR), 2)];
        }

        return $links;
    }
}
