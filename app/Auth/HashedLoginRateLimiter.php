<?php

namespace App\Auth;

use App\Models\User;
use App\Support\Input;
use App\Support\LimitKey;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\LoginRateLimiter;
use RuntimeException;
use Throwable;

/**
 * The framework's lock at sign-in (5 wrong tries a minute per account and internet address), with a
 * keyed hash instead of a readable key (R1-37).
 *
 * The counter follows the account, not the spelling of the typed address (R1-55). Two typed addresses
 * share a counter exactly when the database treats them as the same address in "WHERE email = ?".
 * MySQL and MariaDB ignore capitals, accents, invisible characters and spaces at the end there, so
 * the database itself turns the typed address into its sort weights (WEIGHT_STRING with the collation
 * of users.email), and the key is built from those. The e-mail column is unique under the same
 * collation, so all spellings that find one account land on one counter, and no other spelling does.
 * Nothing is looked up for this, and the rule is the same for an address with and without an account,
 * so the lock cannot tell a stranger who is a member.
 *
 * SQLite (tests, local) compares the column byte by byte, so there the lowercased address itself is
 * the exact counterpart.
 */
class HashedLoginRateLimiter extends LoginRateLimiter
{
    /** No address is longer than the column. A longer typed text counts as no address at all. */
    private const LONGEST = 255;

    /** @var array<string, string> The checked collation of users.email per connection, asked once per process. */
    private static array $collations = [];

    /**
     * The typed address in the one form in which the account is looked up (FortifyServiceProvider) and
     * the lock counts. A list, broken UTF-8 or an overlong text is the empty address, which no account has.
     */
    public static function address(Request $request): string
    {
        $typed = Input::text($request->input(Fortify::username()));
        if (! mb_check_encoding($typed, 'UTF-8')) {
            return '';
        }
        $typed = Str::lower($typed);

        return mb_strlen($typed, 'UTF-8') <= self::LONGEST ? $typed : '';
    }

    protected function throttleKey(Request $request): string
    {
        $address = self::address($request);

        // Fortify asks for the key up to three times per request: ask the database once.
        [$cachedAddress, $key] = $request->attributes->get('ern.login_throttle_key', [null, null]);

        if (! is_string($key) || $cachedAddress !== $address) {
            $key = LimitKey::for('login', ...[...$this->identity($address), (string) $request->ip()]);
            $request->attributes->set('ern.login_throttle_key', [$address, $key]);
        }

        return $key;
    }

    /**
     * What stands for the address in the key: its sort weights on MySQL and MariaDB, its bytes elsewhere.
     * The first part names the kind, and the value is written in hex, so the two kinds can never meet
     * and no typed text can imitate another key.
     *
     * @return array{string, string}
     */
    private function identity(string $address): array
    {
        try {
            $connection = (new User)->getConnection();

            if (in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
                return ['weights', bin2hex($this->weights($connection, $address))];
            }
        } catch (Throwable $e) {
            // Sign-in must not fail over this. The address is counted by its bytes, as on SQLite, until
            // the database answers again. Only the kind of error is logged, never the address.
            Log::warning('The sign-in lock could not ask the database how it compares addresses.', ['error' => $e::class]);
        }

        return ['bytes', bin2hex($address)];
    }

    /**
     * The collation of users.email, read from the database's own description of the column once per process
     * and connection (it does not change while the platform runs; a migration that changed it would come with
     * a new upload and so a new process). Holds only letters, digits and underscores.
     */
    private function collation(Connection $connection): string
    {
        $name = (string) $connection->getName();
        if (isset(self::$collations[$name])) {
            return self::$collations[$name];
        }

        $column = collect($connection->getSchemaBuilder()->getColumns((new User)->getTable()))->firstWhere('name', 'email');
        $collation = is_array($column) ? ($column['collation'] ?? null) : null;
        if (! is_string($collation) || preg_match('/\A[A-Za-z0-9_]+\z/', $collation) !== 1) {
            throw new RuntimeException('The collation of the e-mail column is not known.');
        }

        return self::$collations[$name] = $collation;
    }

    /**
     * The sort weights of the address under the collation of users.email, without the weights of spaces
     * at the end when the collation ignores those (PAD SPACE). Checked on MariaDB 10.11 with
     * utf8mb4_unicode_ci: two texts are equal for the database exactly when these weights are equal.
     */
    private function weights(Connection $connection, string $address): string
    {
        $collation = $this->collation($connection);

        // The collation name comes from the database's own description of the column and holds only
        // letters, digits and underscores (checked above). The typed address is a bound value.
        $row = $connection->selectOne(
            "select weight_string(cast(? as char) collate {$collation}) as weights, "
            ."weight_string(cast(' ' as char) collate {$collation}) as space, "
            ."(cast('a' as char) collate {$collation} = cast('a ' as char) collate {$collation}) as pads",
            [$address],
        );

        $weights = $row->weights ?? null;
        $space = $row->space ?? null;
        if (! is_string($weights) || ! is_string($space)) {
            throw new RuntimeException('The database gave no sort weights.');
        }

        if ((int) $row->pads === 1 && $space !== '') {
            while (str_ends_with($weights, $space)) {
                $weights = substr($weights, 0, -strlen($space));
            }
        }

        return $weights;
    }
}
