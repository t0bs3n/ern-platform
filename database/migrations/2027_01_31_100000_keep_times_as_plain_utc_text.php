<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Every TIMESTAMP column becomes DATETIME (R1-60). The platform writes UTC. A TIMESTAMP column on a server with a German
 * clock takes that text for German time, so one hour each spring did not exist and every save in it failed. DATETIME keeps
 * the text as it is, whatever the server's clock says.
 *
 * No stored time moves: the old rows were written in the server's own zone, so the session goes back to that zone while the
 * database turns the columns around, and gives exactly the text the platform has read until now. Columns that are DATETIME
 * already are not touched, so a run that stopped half way can simply run again. The version before reads the new columns
 * just as well.
 */
return new class extends Migration
{
    public function up(): void
    {
        $db = DB::connection();
        if (! in_array($db->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }
        $tables = $db->select("SELECT DISTINCT c.TABLE_NAME AS name FROM information_schema.COLUMNS c JOIN information_schema.TABLES t
            ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME AND t.TABLE_TYPE = 'BASE TABLE'
            WHERE c.TABLE_SCHEMA = DATABASE() AND c.DATA_TYPE = 'timestamp' ORDER BY c.TABLE_NAME");

        // The bare connection on purpose: the framework would silently connect again after a break, in UTC, and the rest of the
        // columns would move. The bare connection stops with an error instead.
        $pdo = $db->getPdo();
        $zone = config('database.stored_times_zone');
        $pdo->exec('SET time_zone = '.($zone === null ? 'DEFAULT' : $pdo->quote($zone)));
        try {
            foreach ($tables as $table) {
                $name = '`'.str_replace('`', '``', $table->name).'`';
                // The server's own definition of each column, so that NULL, defaults and comments stay.
                $create = (string) $pdo->query('SHOW CREATE TABLE '.$name)->fetchColumn(1);
                preg_match_all('/^\s+(`(?:[^`]|``)+`) timestamp\b(.*?),?$/m', $create, $columns, PREG_SET_ORDER);
                if ($columns === []) {
                    throw new RuntimeException('The time columns of a table could not be read.');
                }
                $pdo->exec('ALTER TABLE '.$name.' '.implode(', ', array_map(fn (array $c) => 'MODIFY '.$c[1].' datetime'.$c[2], $columns)));
            }
        } finally {
            try {
                $pdo->exec("SET time_zone = '+00:00'");
            } catch (PDOException) {
                // The connection is gone: the first error is the one to show.
            }
        }
    }

    /** Nothing to undo: the version before reads DATETIME columns correctly. */
    public function down(): void {}
};
