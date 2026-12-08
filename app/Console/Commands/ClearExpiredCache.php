<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Deletes expired rows of the database cache and its lock table (R1-37). Reports only the number. */
#[Signature('ern:clear-expired-cache')]
#[Description('Delete expired rows from the cache table')]
class ClearExpiredCache extends Command
{
    public function handle(): int
    {
        $store = (array) config('cache.stores.database');
        $connection = DB::connection($store['connection'] ?? null);
        $now = now()->getTimestamp();
        $deleted = 0;

        foreach ([$store['table'] ?? 'cache', $store['lock_table'] ?? 'cache_locks'] as $table) {
            $deleted += $connection->table($table)->where('expiration', '<=', $now)->delete();
        }

        $this->info("Deleted {$deleted} expired cache row(s).");

        return self::SUCCESS;
    }
}
