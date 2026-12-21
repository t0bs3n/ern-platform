<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** R8-36: a left-out row marked "board" was written when a discharge vote opened (the board does not vote on its own discharge). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assembly_vote_exclusions', function (Blueprint $table) {
            $table->boolean('board')->default(false)->after('user_id');
        });
    }

    public function down(): void
    {
        // The table may have been rebuilt by the older migration's own rollback and re-run (VoteTablesTest), without the column.
        if (Schema::hasColumn('assembly_vote_exclusions', 'board')) {
            Schema::table('assembly_vote_exclusions', function (Blueprint $table) {
                $table->dropColumn('board');
            });
        }
    }
};
