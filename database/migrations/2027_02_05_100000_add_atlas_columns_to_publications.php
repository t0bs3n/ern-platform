<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** R9-03: where an entry stands in the review, its method and its citations, and its id in the literature database. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('publications', function (Blueprint $table) {
            $table->string('literature_id', 32)->nullable()->unique();
            // A new row without a word is `open` ("Not reviewed yet"): nobody has looked at it.
            $table->string('review', 10)->default('open');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('reviewed_at')->nullable();
            $table->string('method', 20)->nullable();
            $table->unsignedInteger('citations')->nullable();
            $table->date('citations_on')->nullable();
            $table->index(['status', 'review']);
            $table->index(['review', 'id']);
        });

        // Every entry so far was put in by a person. Without a date: nobody noted one. The query builder leaves updated_at alone.
        DB::table('publications')->update(['review' => 'reviewed']);
    }

    public function down(): void
    {
        Schema::table('publications', function (Blueprint $table) {
            $table->dropForeign(['reviewed_by']);
        });
        Schema::table('publications', function (Blueprint $table) {
            $table->dropUnique(['literature_id']);
            $table->dropIndex(['status', 'review']);
            $table->dropIndex(['review', 'id']);
        });
        Schema::table('publications', function (Blueprint $table) {
            $table->dropColumn(['literature_id', 'review', 'reviewed_by', 'reviewed_at', 'method', 'citations', 'citations_on']);
        });
    }
};
