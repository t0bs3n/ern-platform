<?php

namespace App\Console\Concerns;

/** How an import names rows: numbers and fixed words, at most 50 of each. Never a cell. */
trait ReportsImportRows
{
    /** @param  list<int>  $rows */
    private function numbers(array $rows): string
    {
        $text = implode(', ', array_slice($rows, 0, 50));

        return count($rows) > 50 ? $text.' and '.(count($rows) - 50).' more' : $text;
    }

    /** @param  array<int, string>  $problems  the reason word by row */
    private function problems(array $problems): void
    {
        $this->line('Problems: '.count($problems));
        foreach (array_slice($problems, 0, 50, true) as $row => $reason) {
            $this->line('Row '.$row.': '.$reason);
        }
        if (count($problems) > 50) {
            $this->line('and '.(count($problems) - 50).' more');
        }
    }
}
