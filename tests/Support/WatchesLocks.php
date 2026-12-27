<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * An import locks what it looks up, and only then looks (R1-94). In MySQL the first plain read of a transaction fixes what every later
 * plain read shows, so one that comes before the lock would hide a correction that somebody has just saved.
 */
trait WatchesLocks
{
    /**
     * Runs the import and checks that its transaction begins with a locking read of each of these tables, in this order. The locking
     * reads ask for the id only (of the conference: the whole row).
     *
     * @param  list<string>  $tables
     */
    protected function assertLocksFirst(array $tables, callable $import): void
    {
        $level = DB::transactionLevel();
        $queries = [];
        DB::listen(function ($query) use (&$queries, $level): void {
            if (DB::transactionLevel() > $level) {
                $queries[] = str_replace('`', '"', $query->sql);
            }
        });
        $import();

        foreach ($tables as $n => $table) {
            $this->assertStringStartsWith('select '.($table === 'conferences' ? '*' : '"id"').' from "'.$table.'"', $queries[$n] ?? '');
            // SQLite has no row locks and no words for them.
            if (DB::getDriverName() !== 'sqlite') {
                $this->assertStringContainsString('for update', $queries[$n]);
            }
        }
    }
}
