<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** R8-37: what an election is for in the board election of two steps: null (not for the board), whole, chair1 or chair2. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assembly_votes', function (Blueprint $table) {
            $table->string('board_part', 8)->nullable()->after('places');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('assembly_votes', 'board_part')) {
            Schema::table('assembly_votes', function (Blueprint $table) {
                $table->dropColumn('board_part');
            });
        }
    }
};
