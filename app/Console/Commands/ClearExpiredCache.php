<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Deletes expired rows of the database cache and its lock table (R1-37), and expired session records (R1-72): the framework
 * removes those only by chance, now and then, so on a quiet site they would stay. Reports only the numbers.
 */
#[Signature('ern:clear-expired-cache')]
#[Description('Delete expired rows from the cache table and expired session records')]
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

        if (config('session.driver') === 'database') {
            $sessions = DB::connection(config('session.connection'))->table((string) config('session.table', 'sessions'))
                ->where('last_activity', '<=', $now - 60 * (int) config('session.lifetime'))->delete();
            $this->info("Deleted {$sessions} expired session record(s).");
        }

        return self::SUCCESS;
    }
}
