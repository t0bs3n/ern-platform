<?php

namespace App\Database;

use App\Models\SavedSearch;
use App\Models\User;
use App\Search\PublicationQuery;
use App\Teaching\WithdrawalRecord;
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
            DB::table('saved_searches')->insertOrIgnore($this->row($user, $params, $hash, now(), SavedSearch::WEEK, now()));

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
                DB::table('saved_searches')->insertOrIgnore($this->row($user, $params, $hash, $now, SavedSearch::NONE, null));
            }

            return ['added' => count($take), 'already' => $already, 'full' => count($refused), 'refused' => $refused];
        });
    }

    /**
     * Sets how often a member's own search is e-mailed (R6-06). Null when the row is not the member's (or was removed meanwhile).
     * The member row is locked first, the same order as add() and the stop link and the job of release 6. Switching on from "No e-mail"
     * starts the "last looked" time at now; week and month keep it; "No e-mail" empties it. Switching off from on writes one record
     * line after the commit, so that a restore can switch it off again (R6-10).
     *
     * @return array{was_on: bool, now_on: bool}|null
     */
    public function setFrequency(User $user, int $id, string $frequency): ?array
    {
        $done = DB::transaction(function () use ($user, $id, $frequency) {
            User::whereKey($user->id)->lockForUpdate()->first();
            $search = $user->savedSearches()->whereKey($id)->lockForUpdate()->first();
            if ($search === null) {
                return null;
            }
            $wasOn = $search->emailsOn();
            if ($search->email_frequency !== $frequency) {
                $checked = match ($frequency) {
                    SavedSearch::NONE => null,
                    default => $wasOn ? ($search->digest_checked_at ?? now()) : now(),
                };
                DB::table('saved_searches')->where('id', $search->id)->update([
                    'email_frequency' => $frequency,
                    'digest_checked_at' => $checked,
                ]);
            }

            return ['was_on' => $wasOn, 'now_on' => $frequency !== SavedSearch::NONE, 'created' => $search->created_at?->getTimestamp()];
        });
        if ($done === null) {
            return null;
        }
        if ($done['was_on'] && ! $done['now_on']) {
            self::recordOff($id, $done['created']);
        }

        return ['was_on' => $done['was_on'], 'now_on' => $done['now_on']];
    }

    /**
     * Removes a member's own search (R2-12). When its e-mails were on, one record line follows the commit (decided by Tobi, 20 December
     * 2026), so that a search a restore brings back comes back silent. False when the row is not the member's.
     */
    public function remove(User $user, int $id): bool
    {
        $gone = DB::transaction(function () use ($user, $id) {
            User::whereKey($user->id)->lockForUpdate()->first();
            $search = $user->savedSearches()->whereKey($id)->lockForUpdate()->first();
            if ($search === null) {
                return null;
            }
            $search->delete();

            return $search->emailsOn() ? ['created' => $search->created_at?->getTimestamp()] : [];
        });
        if ($gone === null) {
            return false;
        }
        if ($gone !== []) {
            self::recordOff($id, $gone['created']);
        }

        return true;
    }

    /**
     * Switches the e-mails of every saved search of one member off (R6-07, the one-click stop link). The member row is locked first,
     * the same order as setFrequency(), add() and the job of release 6. Only searches whose e-mails are on are changed (so the count is
     * the same on SQLite, MySQL and MariaDB); "No e-mail" has no checked time. Null when the member is gone or the membership ended. After
     * the commit, and only when something was on, one `member` record line follows (a restore switches them off again, R6-10).
     *
     * @return int|null how many searches were switched off
     */
    public function stopAll(User $user): ?int
    {
        $done = DB::transaction(function () use ($user) {
            $member = User::whereKey($user->id)->lockForUpdate()->first();
            if ($member === null || $member->membership_ended_at !== null) {
                return null;
            }
            $count = DB::table('saved_searches')->where('user_id', $member->id)
                ->whereIn('email_frequency', [SavedSearch::WEEK, SavedSearch::MONTH])
                ->update(['email_frequency' => SavedSearch::NONE, 'digest_checked_at' => null]);

            return ['count' => $count, 'user' => $member->id, 'created' => $member->created_at?->getTimestamp()];
        });
        if ($done === null) {
            return null;
        }
        if ($done['count'] > 0 && $done['created'] !== null) {
            WithdrawalRecord::appendSearchMemberSafely([[$done['user'], $done['created']]]);
        }

        return $done['count'];
    }

    /** One record line "e-mails off" after a commit, so that a restore does not bring the e-mails back. No search words. */
    public static function recordOff(int $id, ?int $created): void
    {
        if ($created !== null) {
            WithdrawalRecord::appendSearchSafely([[$id, $created]]);
        }
    }

    /** @return array<string, mixed> */
    private function row(User $user, array $params, string $hash, $now, string $frequency, $checked): array
    {
        return [
            'user_id' => $user->id,
            'params' => json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'params_hash' => $hash,
            'email_frequency' => $frequency,
            'digest_checked_at' => $checked,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }
}
