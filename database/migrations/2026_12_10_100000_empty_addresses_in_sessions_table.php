<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * R1-37: the session table keeps no internet address and no browser details. New rows are written
 * without them; this empties the rows written before. Data only, the columns stay.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table(config('session.table', 'sessions'))->update(['ip_address' => null, 'user_agent' => null]);
    }

    public function down(): void
    {
        // The removed values cannot come back.
    }
};
