<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * R5-11: sending decisions to the authors (docs/DATA_MODEL.md "submission_decisions"). `revisions_due_on` is the date of
     * "Revised abstracts due on" at the moment of sending (for `revise` only), so that a later change of the conference's date does
     * not change what the author was told. `send_requested_by` is the person who pressed "Send all saved decisions" (the actor of
     * the job's log line). The index serves the every-minute query for the oldest waiting rows. Names are given by hand and are
     * under 64 characters. No JSON column.
     */
    public function up(): void
    {
        Schema::table('submission_decisions', function (Blueprint $table) {
            $table->date('revisions_due_on')->nullable();
            $table->unsignedBigInteger('send_requested_by')->nullable();

            $table->foreign('send_requested_by', 'sub_decisions_send_requested_by_fk')->references('id')->on('users')->nullOnDelete();
            $table->index('send_requested_at', 'sub_decisions_send_requested_index');
        });
    }

    public function down(): void
    {
        // SQLite (the tests) cannot drop a key by name, only by its column; MySQL and MariaDB drop it by the name given above.
        Schema::table('submission_decisions', function (Blueprint $table) {
            $table->dropForeign(DB::getDriverName() === 'sqlite' ? ['send_requested_by'] : 'sub_decisions_send_requested_by_fk');
            $table->dropIndex('sub_decisions_send_requested_index');
        });
        Schema::table('submission_decisions', function (Blueprint $table) {
            $table->dropColumn(['revisions_due_on', 'send_requested_by']);
        });
    }
};
