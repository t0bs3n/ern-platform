<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Keywords and the origin of the abstract (R2-27, docs/DATA_MODEL.md). The keywords are the authors' own words,
 * stored as one text "a; b; c" and shown to everyone. `abstract_source` says where the abstract came from
 * (table, crossref, openalex, editor). `abstract_loaded_at` is the time the abstract was set or asked for, so
 * the loader does not ask the same DOI again. The full-text index on the server learns the keywords.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('publications', function (Blueprint $table) {
            $table->string('keywords', 1000)->nullable()->after('abstract');
            $table->string('abstract_source', 16)->nullable()->after('keywords');
            $table->timestamp('abstract_loaded_at')->nullable()->after('abstract_source');
        });

        // Abstracts that are there already: from the import table, or else written by the team.
        DB::table('publications')->whereNotNull('abstract')->where('source', 'import')
            ->update(['abstract_source' => 'table', 'abstract_loaded_at' => now()]);
        DB::table('publications')->whereNotNull('abstract')->whereNull('abstract_source')
            ->update(['abstract_source' => 'editor', 'abstract_loaded_at' => now()]);

        if ($this->hasFullText()) {
            Schema::table('publications', function (Blueprint $table) {
                $table->dropFullText('publications_search');
            });
            Schema::table('publications', function (Blueprint $table) {
                $table->fullText(['title', 'authors', 'venue', 'summary', 'abstract', 'keywords'], 'publications_search');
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
                $table->fullText(['title', 'authors', 'venue', 'summary', 'abstract'], 'publications_search');
            });
        }

        Schema::table('publications', function (Blueprint $table) {
            $table->dropColumn(['keywords', 'abstract_source', 'abstract_loaded_at']);
        });
    }

    private function hasFullText(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }
};
