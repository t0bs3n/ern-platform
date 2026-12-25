<?php

namespace App\Backup;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Writes the whole database as SQL, and reads such a file back (R0-12). Plain PHP, so it needs
 * no mysqldump on the hosting. Every statement is one line, so a restore can read line by line.
 * Works on MySQL (the server) and SQLite (the tests).
 */
class SqlDumper
{
    /**
     * Tables whose rows are not worth keeping: they rebuild themselves. Their structure is kept.
     * `assembly_voters` and `assembly_ballots` are left out on purpose (R8-11, decided by Tobi on 9 December 2026): the record of
     * who voted never sits in a backup, and the counts are written into the vote when it is closed. A restore cancels the votes
     * that were open in the backup (see RestoreBackup).
     */
    public const SKIP_ROWS = ['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'assembly_voters', 'assembly_ballots'];

    /** The last line of every backup. Without it, the file was cut off. */
    public const END = '-- end of ERN backup';

    /** The last line of backups made before the end line existed (December 2026). */
    private const OLD_ENDS = ['SET FOREIGN_KEY_CHECKS=1;', 'PRAGMA foreign_keys=ON;'];

    public function __construct(private ?Connection $db = null)
    {
        $this->db ??= DB::connection();
    }

    /** @param resource $out a writable stream, for example from gzopen */
    public function dump($out): void
    {
        $mysql = $this->isMysql();
        $write = function (string $line) use ($out): void {
            if (gzwrite($out, $line."\n") === false) {
                throw new RuntimeException('The backup file could not be written.');
            }
        };

        // The framework opens a new connection by itself when the old one is lost. The rest would then be read outside the snapshot,
        // and a row could be missing without a word (R1-83).
        $connection = $mysql ? $this->connectionId() : null;
        // Before the change of R1-60 the columns are TIMESTAMP, written in the server's own zone. The backup that this very upload makes
        // is read in that zone, or every time in it would be an hour or two early (R1-86).
        $oldTimes = $mysql && $this->hasTimestampColumns();
        if ($oldTimes) {
            $before = (string) $this->db->selectOne('SELECT @@session.time_zone AS z')->z;
            $zone = config('database.stored_times_zone');
            $this->db->statement('SET time_zone = '.($zone === null ? 'DEFAULT' : $this->db->getPdo()->quote($zone)));
        }
        // On MySQL all tables are read from one consistent snapshot, so rows written during the
        // backup cannot leave references to rows the backup does not have.
        if ($mysql) {
            $this->db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $this->db->statement('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        }
        try {
            $this->writeAll($write, $mysql);
            if ($mysql && $this->connectionId() !== $connection) {
                throw new RuntimeException('The database connection was lost during the backup.');
            }
        } finally {
            if ($mysql) {
                $this->db->statement('COMMIT');
            }
            if ($oldTimes) {
                $this->db->statement('SET time_zone = '.$this->db->getPdo()->quote($before));
            }
        }
    }

    private function hasTimestampColumns(): bool
    {
        return (int) $this->db->selectOne("SELECT COUNT(*) AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND DATA_TYPE = 'timestamp'")->n > 0;
    }

    private function connectionId(): int
    {
        return (int) $this->db->selectOne('SELECT CONNECTION_ID() AS id')->id;
    }

    /** @param \Closure(string): void $write */
    private function writeAll(\Closure $write, bool $mysql): void
    {
        $write('-- ERN platform database backup, '.now()->toIso8601String().', driver '.$this->db->getDriverName());
        $write($mysql ? 'SET FOREIGN_KEY_CHECKS=0;' : 'PRAGMA foreign_keys=OFF;');

        foreach ($this->tables() as $table) {
            $write('DROP TABLE IF EXISTS '.$this->name($table).';');
            $write($this->oneLine($this->createStatement($table)).';');
            if (in_array($table, self::SKIP_ROWS, true)) {
                continue;
            }
            [$columns, $binary, $key] = $this->columns($table);
            $names = implode(', ', array_map(fn ($c) => $this->name($c), $columns));
            foreach ($this->rows($table, $columns, $key) as $row) {
                $values = implode(', ', array_map(fn ($c) => $this->value($row[$c], in_array($c, $binary, true)), $columns));
                $write('INSERT INTO '.$this->name($table).' ('.$names.') VALUES ('.$values.');');
            }
        }

        if (! $mysql) {
            foreach ($this->db->select("select sql from sqlite_master where type = 'index' and sql is not null") as $index) {
                $write($this->oneLine($index->sql).';');
            }
        }
        $write($mysql ? 'SET FOREIGN_KEY_CHECKS=1;' : 'PRAGMA foreign_keys=ON;');
        $write(self::END);
    }

    /**
     * Reads a whole backup without changing anything and throws if it is cut off or broken, so
     * that a restore never starts on a file it cannot finish.
     *
     * @param  resource  $in  a readable stream, for example from gzopen
     */
    public function verify($in): void
    {
        $last = '';
        while (($line = gzgets($in)) !== false) {
            $line = rtrim($line, "\r\n");
            if ($line !== '') {
                $last = $line;
            }
        }
        if (! $this->isEnd($in, $last)) {
            throw new RuntimeException('The backup file is incomplete or damaged.');
        }
    }

    /** @param resource $in */
    private function isEnd($in, string $last): bool
    {
        return gzeof($in) && ($last === self::END || in_array($last, self::OLD_ENDS, true));
    }

    /** @param resource $in a readable stream, for example from gzopen */
    public function restore($in): void
    {
        // Rows go in batches of 1,000 per transaction: one commit per row made larger restores
        // take minutes. Table and setting lines run outside a batch (some cannot run inside one).
        $open = false;
        $rows = 0;
        $last = '';
        try {
            while (($line = gzgets($in)) !== false) {
                $line = rtrim($line, "\r\n");
                $last = $line !== '' ? $line : $last;
                if ($line === '' || str_starts_with($line, '-- ')) {
                    continue;
                }
                $insert = str_starts_with($line, 'INSERT INTO ');
                if (! $insert && $open) {
                    $this->db->commit();
                    $open = false;
                }
                if ($insert && ! $open) {
                    $this->db->beginTransaction();
                    $open = true;
                    $rows = 0;
                }
                $this->db->unprepared($line);
                if ($insert && ++$rows >= 1000) {
                    $this->db->commit();
                    $open = false;
                }
            }
            if ($open) {
                $this->db->commit();
                $open = false;
            }
            // A file that stops being readable half way looks like its end. Only the end line says that everything is in.
            if (! $this->isEnd($in, $last)) {
                throw new RuntimeException('The backup file could not be read to its end.');
            }
        } catch (\Throwable $e) {
            if ($open) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /** Whether the database has no table at all (the very first upload). An unreachable database throws, it is never "empty". */
    public function isEmpty(): bool
    {
        return $this->tables() === [];
    }

    /** MySQL and MariaDB (either connection name) write and read the same backups. */
    private function isMysql(): bool
    {
        return in_array($this->db->getDriverName(), ['mysql', 'mariadb'], true);
    }

    /** @return list<string> */
    private function tables(): array
    {
        if ($this->isMysql()) {
            return array_map(fn ($row) => array_values((array) $row)[0], $this->db->select('SHOW FULL TABLES WHERE Table_type = \'BASE TABLE\''));
        }

        return array_map(fn ($row) => $row->name, $this->db->select("select name from sqlite_master where type = 'table' and name not like 'sqlite_%' order by name"));
    }

    private function createStatement(string $table): string
    {
        if ($this->isMysql()) {
            return (string) array_values((array) $this->db->selectOne('SHOW CREATE TABLE '.$this->name($table)))[1];
        }

        return (string) $this->db->selectOne('select sql from sqlite_master where type = ? and name = ?', ['table', $table])->sql;
    }

    /**
     * The columns to write (generated ones are left out: the database computes them), those that
     * hold raw bytes, and the primary key to read the rows in a stable order.
     *
     * @return array{0: list<string>, 1: list<string>, 2: list<string>}
     */
    private function columns(string $table): array
    {
        $columns = $binary = $key = [];

        if ($this->isMysql()) {
            $rows = $this->db->select('SELECT COLUMN_NAME, DATA_TYPE, COLUMN_KEY, EXTRA FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', [$table]);
            foreach ($rows as $c) {
                // Only real generated columns. A default like CURRENT_TIMESTAMP ("DEFAULT_GENERATED")
                // is an ordinary column whose value must be kept.
                if (in_array(strtoupper((string) $c->EXTRA), ['VIRTUAL GENERATED', 'STORED GENERATED'], true)) {
                    continue;
                }
                $columns[] = $c->COLUMN_NAME;
                if (in_array(strtolower($c->DATA_TYPE), ['binary', 'varbinary', 'blob', 'tinyblob', 'mediumblob', 'longblob'], true)) {
                    $binary[] = $c->COLUMN_NAME;
                }
                if ($c->COLUMN_KEY === 'PRI') {
                    $key[] = $c->COLUMN_NAME;
                }
            }
        } else {
            foreach ($this->db->select('PRAGMA table_xinfo('.$this->name($table).')') as $c) {
                if ((int) $c->hidden !== 0) {
                    continue;
                }
                $columns[] = $c->name;
                if (str_contains(strtolower((string) $c->type), 'blob')) {
                    $binary[] = $c->name;
                }
                if ((int) $c->pk > 0) {
                    $key[(int) $c->pk] = $c->name;
                }
            }
            ksort($key);
            $key = array_values($key);
        }

        return [$columns, $binary, $key ?: $columns];
    }

    /**
     * @param  list<string>  $columns
     * @param  list<string>  $key
     * @return \Generator<int, array<string, mixed>>
     */
    private function rows(string $table, array $columns, array $key): \Generator
    {
        $query = $this->db->table($table)->select($columns);
        foreach ($key as $column) {
            $query->orderBy($column);
        }
        foreach ($query->lazy(500) as $row) {
            yield (array) $row;
        }
    }

    private function value(mixed $value, bool $binary = false): string
    {
        if ($value === null) {
            return 'NULL';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        // Hex keeps every value, also with quotes and line breaks, on one line and unchanged.
        $hex = bin2hex((string) $value);
        if ($hex === '') {
            return "''";
        }

        if ($binary) {
            return $this->isMysql() ? '0x'.$hex : "X'".$hex."'";
        }

        return $this->isMysql() ? 'CONVERT(0x'.$hex.' USING utf8mb4)' : "CAST(X'".$hex."' AS TEXT)";
    }

    private function name(string $name): string
    {
        return $this->isMysql() ? '`'.str_replace('`', '``', $name).'`' : '"'.str_replace('"', '""', $name).'"';
    }

    private function oneLine(string $sql): string
    {
        return trim((string) preg_replace('/\s*\R\s*/', ' ', $sql));
    }
}
