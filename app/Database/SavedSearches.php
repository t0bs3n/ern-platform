<?php

namespace App\Database;

use App\Models\User;
use App\Search\PublicationQuery;
use Illuminate\Support\Facades\DB;

/**
 * A member's saved searches (R2-12). Personal data: every method works on one member's own rows,
 * nothing is logged, and only the member sees them.
 */
final class SavedSearches
{
    public const LIMIT = 50;

    /** The most searches a visitor's browser keeps. */
    public const BROWSER_LIMIT = 50;

    /**
     * The same search always gives the same hash: it is made from the cleaned parameters in their
     * fixed order, never from JSON read back from the database (MySQL reorders the keys).
     *
     * @param  array<string, string>  $params  from PublicationQuery::toParams()
     */
    public static function hash(array $params): string
    {
        return hash('sha256', json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** What is stored for a search: its cleaned parameters without "New", sorting or paging. */
    public static function params(PublicationQuery $query): array
    {
        return PublicationQuery::fromArray($query->toParams(), member: false)->toParams();
    }

    /** @return 'added'|'already'|'full' */
    public function add(User $user, PublicationQuery $query): string
    {
        $params = self::params($query);
        $hash = self::hash($params);

        return DB::transaction(function () use ($user, $params, $hash) {
            // One member's saves run one after the other, so the limit cannot be passed by racing.
            User::whereKey($user->id)->lockForUpdate()->first();
            $rows = DB::table('saved_searches')->where('user_id', $user->id);

            if ((clone $rows)->where('params_hash', $hash)->exists()) {
                return 'already';
            }
            if ((clone $rows)->count() >= self::LIMIT) {
                return 'full';
            }
            DB::table('saved_searches')->insertOrIgnore($this->row($user, $params, $hash, now()));

            return 'added';
        });
    }

    /**
     * Moves the searches a visitor kept in the browser into a member's library. One transaction, the
     * same lock and limit as add(). A second run changes nothing.
     *
     * @param  array<string, PublicationQuery>  $queries  the browser's key => the search, newest first
     * @return array{added: int, already: int, full: int, refused: list<string>} refused: keys the full library could not take
     */
    public function addMany(User $user, array $queries): array
    {
        return DB::transaction(function () use ($user, $queries) {
            User::whereKey($user->id)->lockForUpdate()->first();
            $rows = DB::table('saved_searches')->where('user_id', $user->id);

            $have = array_fill_keys((clone $rows)->pluck('params_hash')->all(), true);
            $count = count($have);
            $take = [];
            $refused = [];
            $already = 0;
            $seen = [];
            foreach ($queries as $key => $query) {
                $params = self::params($query);
                $hash = self::hash($params);
                if (isset($have[$hash]) || isset($seen[$hash])) {
                    $already++;

                    continue;
                }
                $seen[$hash] = true;
                if ($count + count($take) >= self::LIMIT) {
                    $refused[] = (string) $key;

                    continue;
                }
                $take[] = [$params, $hash];
            }

            // The browser lists the newest first: insert the oldest first, so the newest gets the highest id.
            $now = now();
            foreach (array_reverse($take) as [$params, $hash]) {
                DB::table('saved_searches')->insertOrIgnore($this->row($user, $params, $hash, $now));
            }

            return ['added' => count($take), 'already' => $already, 'full' => count($refused), 'refused' => $refused];
        });
    }

    /** @return array<string, mixed> */
    private function row(User $user, array $params, string $hash, $now): array
    {
        return [
            'user_id' => $user->id,
            'params' => json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'params_hash' => $hash,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }
}
