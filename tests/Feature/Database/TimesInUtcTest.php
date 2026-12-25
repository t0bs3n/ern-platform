<?php

namespace Tests\Feature\Database;

use App\Backup\SqlDumper;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** R1-60: times are stored as plain UTC text. DatabaseMigrations, because a change of a table ends the transaction of a test. */
class TimesInUtcTest extends TestCase
{
    use DatabaseMigrations;

    private const MIGRATION = '2027_01_31_100000_keep_times_as_plain_utc_text';

    /** Winter, summer, the hour that happens twice in Germany, the days around the changes. */
    private const TIMES = ['2026-01-15 12:00:00', '2026-07-15 12:00:00', '2026-10-25 00:30:00', '2026-10-25 01:30:00', '2026-10-25 02:30:00', '2026-10-25 03:30:00', '2026-03-29 01:59:59', '2026-03-29 03:00:00', '2000-02-29 23:59:59'];

    private function onlyOnTheServersDatabase(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->markTestSkipped('SQLite has no time zone.');
        }
    }

    private function migrateTimes(): void
    {
        (require database_path('migrations/'.self::MIGRATION.'.php'))->up();
    }

    /** Hours the server's own clock is ahead of UTC at a UTC time. */
    private function serverOffset(string $utc): float
    {
        $seconds = strtotime($utc.' UTC');
        DB::statement('SET time_zone = DEFAULT');
        $local = (string) DB::selectOne('SELECT FROM_UNIXTIME(?) AS t', [$seconds])->t;
        DB::statement("SET time_zone = '+00:00'");

        return (strtotime($local.' UTC') - $seconds) / 3600;
    }

    /**
     * Two tables as they were before the change: TIMESTAMP columns, filled by a session in the given zone.
     *
     * @return array<int, string> the text by user id
     */
    private function oldRows(string $zone): array
    {
        $rows = [];
        foreach (self::TIMES as $time) {
            $user = User::factory()->create();
            $rows[$user->id] = $time;
        }
        DB::statement('SET time_zone = '.$zone);
        DB::statement('ALTER TABLE users MODIFY created_at timestamp NULL DEFAULT NULL, MODIFY approved_at timestamp NULL DEFAULT NULL');
        DB::statement('ALTER TABLE member_admin_log MODIFY created_at timestamp NOT NULL DEFAULT current_timestamp()');
        foreach ($rows as $id => $time) {
            DB::table('users')->where('id', $id)->update(['created_at' => $time, 'approved_at' => null]);
            DB::table('member_admin_log')->insert(['action' => 'list_exported', 'member_id' => $id, 'created_at' => $time]);
        }
        DB::statement("SET time_zone = '+00:00'");

        return $rows;
    }

    /** @param  array<int, string>  $rows */
    private function assertSameTimes(array $rows): void
    {
        $this->assertSame($rows, DB::table('users')->whereIn('id', array_keys($rows))->orderBy('id')->pluck('created_at', 'id')->all());
        $this->assertSame($rows, DB::table('member_admin_log')->orderBy('member_id')->pluck('created_at', 'member_id')->all());
        $this->assertSame(0, DB::table('users')->whereIn('id', array_keys($rows))->whereNotNull('approved_at')->count());
    }

    private function timestampColumns(): int
    {
        return (int) DB::selectOne("SELECT COUNT(*) AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND DATA_TYPE = 'timestamp'")->n;
    }

    public function test_both_connections_are_set_to_utc(): void
    {
        $this->assertSame('+00:00', config('database.connections.mysql.timezone'));
        $this->assertSame('+00:00', config('database.connections.mariadb.timezone'));
        $this->assertNull(config('database.stored_times_zone'));
    }

    public function test_later_migrations_use_datetime_columns(): void
    {
        foreach (File::files(database_path('migrations')) as $file) {
            if (strcmp($file->getFilename(), self::MIGRATION.'.php') > 0) {
                $this->assertDoesNotMatchRegularExpression('/->(timestamp|timestamps|timestampTz|timestampsTz|nullableTimestamps|softDeletes|softDeletesTz)\(/', $file->getContents(),
                    $file->getFilename().': use dateTime() or datetimes(), never a TIMESTAMP column (docs/DECISIONS.md, R1-60).');
            }
        }
        $this->assertFileExists(database_path('migrations/'.self::MIGRATION.'.php'));
    }

    public function test_the_mariadb_run_really_uses_a_german_server(): void
    {
        $expected = getenv('ERN_EXPECT_DB_ZONE');
        if ($expected === false || $expected === '') {
            $this->markTestSkipped('Only where ERN_EXPECT_DB_ZONE is set (the MariaDB run on GitHub).');
        }

        $this->assertSame('Europe/Berlin', $expected);
        $this->assertEquals(1, $this->serverOffset('2026-01-15 12:00:00'));
        $this->assertEquals(2, $this->serverOffset('2026-07-15 12:00:00'));
    }

    public function test_the_session_runs_in_utc_and_no_timestamp_column_is_left(): void
    {
        $this->onlyOnTheServersDatabase();

        $this->assertSame('+00:00', DB::selectOne('SELECT @@session.time_zone AS z')->z);
        $this->assertSame(0, $this->timestampColumns());
    }

    public function test_a_save_in_the_hour_that_does_not_exist_in_germany_works(): void
    {
        $this->travelTo('2027-03-28 02:30:00');
        $user = User::factory()->create();

        $this->assertSame('2027-03-28 02:30:00', DB::table('users')->where('id', $user->id)->value('created_at'));
    }

    public function test_times_written_in_another_zone_read_the_same_afterwards(): void
    {
        $this->onlyOnTheServersDatabase();
        $rows = $this->oldRows("'+02:00'");
        config(['database.stored_times_zone' => '+02:00']);
        // The test would prove nothing if the old rows read right without the change.
        $this->assertNotSame($rows, DB::table('users')->whereIn('id', array_keys($rows))->orderBy('id')->pluck('created_at', 'id')->all());

        $this->migrateTimes();

        $this->assertSameTimes($rows);
        $this->assertSame('+00:00', DB::selectOne('SELECT @@session.time_zone AS z')->z);
    }

    public function test_times_written_in_the_servers_own_zone_read_the_same_afterwards(): void
    {
        $this->onlyOnTheServersDatabase();
        $rows = $this->oldRows('DEFAULT');

        $this->migrateTimes();

        $this->assertSameTimes($rows);
    }

    public function test_a_run_that_stopped_half_way_can_run_again_and_moves_nothing(): void
    {
        $this->onlyOnTheServersDatabase();
        $rows = $this->oldRows('DEFAULT');
        // The first table is done already, the second is not.
        DB::statement('SET time_zone = DEFAULT');
        DB::statement('ALTER TABLE member_admin_log MODIFY created_at datetime NOT NULL DEFAULT current_timestamp()');
        DB::statement("SET time_zone = '+00:00'");

        $this->migrateTimes();
        $this->assertSameTimes($rows);
        $this->migrateTimes();
        $this->assertSameTimes($rows);
        $this->assertSame(0, $this->timestampColumns());
    }

    public function test_nullability_defaults_and_indexes_stay(): void
    {
        $this->onlyOnTheServersDatabase();
        $columns = fn () => array_map(fn ($c) => (array) $c, DB::select("SELECT COLUMN_NAME, IS_NULLABLE, LOWER(REPLACE(COALESCE(COLUMN_DEFAULT, 'none'), '()', '')) AS d, COLUMN_KEY FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('users', 'member_admin_log') ORDER BY TABLE_NAME, ORDINAL_POSITION"));
        $this->oldRows('DEFAULT');
        $before = $columns();

        $this->migrateTimes();

        $this->assertSame($before, $columns());
    }

    public function test_the_version_before_reads_and_writes_the_same_on_the_new_columns(): void
    {
        $this->onlyOnTheServersDatabase();
        $rows = $this->oldRows('DEFAULT');
        $this->migrateTimes();

        // The version before connects without a zone, so its session is in the server's own.
        config(['database.connections.before' => ['timezone' => null] + config('database.connections.'.DB::getDefaultConnection())]);
        $this->assertSame($rows, DB::connection('before')->table('users')->whereIn('id', array_keys($rows))->orderBy('id')->pluck('created_at', 'id')->all());
        DB::connection('before')->table('users')->where('id', array_key_first($rows))->update(['created_at' => '2027-03-28 02:30:00']);
        $this->assertSame('2027-03-28 02:30:00', DB::table('users')->where('id', array_key_first($rows))->value('created_at'));
        DB::purge('before');
    }

    /** R1-86: the backup that the upload makes directly before the change of R1-60 must bring the right times back. */
    public function test_a_backup_of_the_old_columns_restores_to_the_right_times(): void
    {
        $this->onlyOnTheServersDatabase();
        $rows = $this->oldRows('DEFAULT');
        $file = storage_path('framework/testing/old-times-'.getmypid().'.sql.gz');
        File::ensureDirectoryExists(dirname($file));

        $out = gzopen($file, 'wb');
        DB::statement("SET time_zone = '+02:00'");
        app(SqlDumper::class)->dump($out);
        gzclose($out);
        $this->assertSame('+02:00', DB::selectOne('SELECT @@session.time_zone AS z')->z, 'The connection keeps the zone it had.');
        DB::statement("SET time_zone = '+00:00'");
        DB::table('member_admin_log')->delete();
        DB::table('users')->delete();
        $in = gzopen($file, 'rb');
        app(SqlDumper::class)->restore($in);
        gzclose($in);
        File::delete($file);
        // As ern:restore-backup does it: the rows were written in UTC.
        config(['database.stored_times_zone' => '+00:00']);
        $this->migrateTimes();

        $this->assertSameTimes($rows);
    }
}
