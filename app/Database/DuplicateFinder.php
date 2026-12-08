<?php

namespace App\Database;

use App\Models\Publication;
use App\Teaching\WithheldTalks;

/**
 * Finds published entries that may be the same publication (R2-20): the same folded title and year,
 * or the same folded title and first author's surname. Reads a few columns in PHP, because the
 * folding cannot be done the same way in SQL on every database. Fine at a few thousand entries;
 * revisit past about ten thousand. The page takes no input.
 */
final class DuplicateFinder
{
    public const MAX_PAIRS = 50;

    /** A group of look-alikes never makes more than this many entries into pairs (the newest ones), so one odd title cannot flood the page. */
    private const GROUP_LIMIT = 10;

    public const SAME_YEAR = 'Same title and year';

    public const SAME_AUTHOR = 'Same title and first author';

    /**
     * Newest pairs first (by the higher id), the lower id as "a".
     *
     * @return list<array{a: object, b: object, reason: string}>
     */
    public function pairs(): array
    {
        $byYear = [];
        $byAuthor = [];
        $rows = Publication::query()->published()->select(['id', 'slug', 'title', 'authors', 'year'])->lazyById(1000);
        foreach ($rows as $row) {
            // The same folding as the withheld-talk check (App\Teaching\WithheldTalks), reused on purpose.
            $title = WithheldTalks::fold((string) $row->title);
            if ($title === '') {
                continue;
            }
            $byYear[$title.'|'.$row->year][] = $row;
            $surname = WithheldTalks::fold(Publication::firstSurname((string) $row->authors));
            if ($surname !== '') {
                $byAuthor[$title.'|'.$surname][] = $row;
            }
        }

        $found = [];
        foreach ([self::SAME_YEAR => $byYear, self::SAME_AUTHOR => $byAuthor] as $reason => $groups) {
            foreach ($groups as $group) {
                if (count($group) < 2) {
                    continue;
                }
                usort($group, fn ($x, $y) => $x->id <=> $y->id);
                $group = array_slice($group, -self::GROUP_LIMIT);
                for ($i = 0, $n = count($group); $i < $n; $i++) {
                    for ($j = $i + 1; $j < $n; $j++) {
                        // A pair that is in both kinds of group shows the first reason only.
                        $found[$group[$i]->id.'-'.$group[$j]->id] ??= ['a' => $group[$i], 'b' => $group[$j], 'reason' => $reason];
                    }
                }
            }
        }

        $pairs = array_values($found);
        usort($pairs, fn ($x, $y) => [$y['b']->id, $y['a']->id] <=> [$x['b']->id, $x['a']->id]);

        return array_slice($pairs, 0, self::MAX_PAIRS);
    }
}
