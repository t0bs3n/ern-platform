<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** R9-12: what a work was before the last decision in the review list, so that "Undo" can bring it back. No person in it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('publications', function (Blueprint $table) {
            $table->json('review_before')->nullable();
            $table->index('reviewed_at');
        });
    }

    public function down(): void
    {
        Schema::table('publications', function (Blueprint $table) {
            $table->dropIndex(['reviewed_at']);
            $table->dropColumn('review_before');
        });
    }
};
