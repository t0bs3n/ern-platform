<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** R9-03: up to three topic keys, separated by semicolons, the best first. Filled by the article check from R9-06 on. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('publication_candidates', function (Blueprint $table) {
            $table->string('suggested_topics', 130)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('publication_candidates', function (Blueprint $table) {
            $table->dropColumn('suggested_topics');
        });
    }
};
