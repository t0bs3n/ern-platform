<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The abstract of the publication itself (R2-06, docs/DATA_MODEL.md). Plain text, shown to signed-in members
 * only. The `summary` stays the ERN team's own text. The full-text index on the server learns the new column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('publications', function (Blueprint $table) {
            $table->text('abstract')->nullable()->after('summary');
        });

        if ($this->hasFullText()) {
            Schema::table('publications', function (Blueprint $table) {
                $table->dropFullText('publications_search');
            });
            Schema::table('publications', function (Blueprint $table) {
                $table->fullText(['title', 'authors', 'venue', 'summary', 'abstract'], 'publications_search');
            });
        }
    }

    public function down(): void
    {
        if ($this->hasFullText()) {
            Schema::table('publications', function (Blueprint $table) {
                $table->dropFullText('publications_search');
            });
            Schema::table('publications', function (Blueprint $table) {
                $table->fullText(['title', 'authors', 'venue', 'summary'], 'publications_search');
            });
        }

        Schema::table('publications', function (Blueprint $table) {
            $table->dropColumn('abstract');
        });
    }

    private function hasFullText(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }
};
