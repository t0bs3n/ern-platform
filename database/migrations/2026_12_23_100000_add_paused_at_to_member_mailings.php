<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sending in batches (R8-06, docs/DATA_MODEL.md). `paused_at` is when the current pause began (shown as "Paused since",
 * and the base of the overview line after 30 minutes in R8-21). `refused_runs` counts how many runs in a row the mail
 * server refused the address of one member (550, 551 or 553 with 5.1.x); `refused_user_id` is the member that count
 * belongs to (no foreign key: only a marker). The third time the member is listed as "could not be sent".
 * The timestamp is explicitly nullable, so that MySQL and MariaDB keep it empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('member_mailings', function (Blueprint $table) {
            $table->timestamp('paused_at')->nullable()->after('pause_reason');
            $table->unsignedTinyInteger('refused_runs')->default(0)->after('paused_at');
            $table->unsignedBigInteger('refused_user_id')->nullable()->after('refused_runs');
        });
    }

    public function down(): void
    {
        Schema::table('member_mailings', function (Blueprint $table) {
            $table->dropColumn(['paused_at', 'refused_runs', 'refused_user_id']);
        });
    }
};
