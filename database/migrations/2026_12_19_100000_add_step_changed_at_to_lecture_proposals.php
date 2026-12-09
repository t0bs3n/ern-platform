<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The time of the last change of step or outcome (R3-26). The deletion rules count from it, because a renewed private
 * link or a changed address changes `updated_at` but is no sign of life of the proposal. Existing rows start from
 * `updated_at`, which is never earlier than their real last change: the backfill can only keep a row longer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lecture_proposals', function (Blueprint $table) {
            $table->timestamp('step_changed_at')->nullable()->after('outcome_at');
        });

        // Fixed statement, no input.
        DB::table('lecture_proposals')->update(['step_changed_at' => DB::raw('coalesce(updated_at, created_at)')]);
    }

    public function down(): void
    {
        Schema::table('lecture_proposals', function (Blueprint $table) {
            $table->dropColumn('step_changed_at');
        });
    }
};
