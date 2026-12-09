<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The time at which the speaker agreed that name, title and description are published (R3-34). A proposal sent
 * through the public form counts as agreed by sending, so existing form rows get the time they were sent and nothing
 * already in the program changes. A proposal added by hand stays empty until the lecture team ticks the box.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lecture_proposals', function (Blueprint $table) {
            $table->timestamp('publish_agreed_at')->nullable()->after('source');
        });

        // Fixed statement, no input.
        DB::table('lecture_proposals')->where('source', 'form')->update(['publish_agreed_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('lecture_proposals', function (Blueprint $table) {
            $table->dropColumn('publish_agreed_at');
        });
    }
};
