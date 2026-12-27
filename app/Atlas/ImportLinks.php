<?php

namespace App\Atlas;

use App\Models\ConferenceAbstract;
use App\Models\Publication;
use Illuminate\Support\Facades\DB;

/**
 * Replaces all links between works: who cites whom, and what reads alike (R9-10). plan() only reads, write() only writes.
 *
 * The ids are stored as the file gives them. Merged entries are followed when the files of the atlas are made (R9-15).
 */
final class ImportLinks
{
    private const CHUNK = 1000;

    /** The rows of the file that are being written, for the message when the database refuses them. */
    public string $at = '';

    /**
     * @param  array<string, int>  $links  "from to kind" with the number of the row
     * @return array{links: array<string, int>, problems: array<int, string>, refused: ?string, unknown: int, kinds: array<string, int>, before: int, same: bool}
     */
    public function plan(array $links): array
    {
        $known = [];
        foreach ([Publication::query(), ConferenceAbstract::query()] as $works) {
            foreach ($works->whereNotNull('literature_id')->pluck('literature_id') as $id) {
                $known['k'.$id] = true;
            }
        }
        $kinds = array_fill_keys(LiteratureLinksFile::KINDS, 0);
        $unknown = 0;
        foreach (array_keys($links) as $link) {
            [$from, $to, $kind] = explode(' ', $link);
            if (! isset($known['k'.$from], $known['k'.$to])) {
                unset($links[$link]);
                $unknown++;

                continue;
            }
            $kinds[$kind]++;
        }

        $before = 0;
        $same = true;
        foreach (DB::table('work_links')->select(['from_id', 'to_id', 'kind'])->cursor() as $row) {
            $before++;
            $same = $same && isset($links[$row->from_id.' '.$row->to_id.' '.$row->kind]);
        }

        return [
            'links' => $links, 'problems' => [], 'unknown' => $unknown, 'kinds' => $kinds, 'before' => $before, 'same' => $same && $before === count($links),
            // A file in the wrong order would otherwise empty the table without a word.
            'refused' => $links === [] ? 'No link connects two works that are in the database. Import the works and the abstracts first. The old links stay.' : null,
        ];
    }

    /** Nothing for the note of the trial run (R1-93): this part replaces the whole table, and an id leads to one work only. @return array<string, mixed> */
    public function decided(): array
    {
        return [];
    }

    /**
     * Inside a transaction. Never truncate(): on the server it cannot be taken back.
     *
     * @param  array<string, mixed>  $plan
     * @return array{stored: int}
     */
    public function write(array $plan): array
    {
        if ($plan['same']) {
            return ['stored' => 0];
        }
        $this->at = min($plan['links']).' to '.max($plan['links']);
        DB::table('work_links')->delete();
        foreach (array_chunk($plan['links'], self::CHUNK, true) as $chunk) {
            $this->at = min($chunk).' to '.max($chunk);
            DB::table('work_links')->insert(array_map(fn (string $link) => array_combine(['from_id', 'to_id', 'kind'], explode(' ', $link)), array_keys($chunk)));
        }

        return ['stored' => count($plan['links'])];
    }
}
