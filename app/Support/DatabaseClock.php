<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** Whether the platform's connection to the database runs in UTC (R1-60), for the System page. */
class DatabaseClock
{
    /** @param  array{string, string}|null  $clocks  the database's local time and its UTC time, or null to ask the database */
    public function __construct(private ?array $clocks = null) {}

    /** @return array{right: bool, text: string} */
    public function status(): array
    {
        $clocks = $this->clocks;
        if ($clocks === null) {
            // SQLite (tests, a computer) has no zone of its own.
            if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                return ['right' => true, 'text' => 'UTC. This is right.'];
            }
            $row = DB::selectOne('SELECT NOW() AS here, UTC_TIMESTAMP() AS utc');
            $clocks = [(string) $row->here, (string) $row->utc];
        }

        $minutes = intdiv(strtotime($clocks[0].' UTC') - strtotime($clocks[1].' UTC'), 60);
        if ($minutes === 0) {
            return ['right' => true, 'text' => 'UTC. This is right.'];
        }
        $hours = rtrim(rtrim(number_format(abs($minutes) / 60, 2), '0'), '.');

        return ['right' => false, 'text' => 'Not UTC: '.$hours.($hours === '1' ? ' hour ' : ' hours ').($minutes > 0 ? 'ahead' : 'behind').'. This is wrong.'];
    }
}
