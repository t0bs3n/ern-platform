<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The publications of the research database (R2-01, docs/DATA_MODEL.md). Entries are never
 * deleted by the application: they are hidden or merged, so shared links keep working.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('publications', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 120)->unique();
            $table->string('legacy_id', 64)->nullable()->unique();
            $table->string('type', 16);
            $table->text('title');
            $table->text('authors');
            $table->unsignedSmallInteger('year');
            $table->string('venue', 500);
            $table->string('doi', 255)->nullable()->unique();
            $table->string('url', 2048)->nullable();
            $table->string('language', 8)->default('en');
            $table->string('topic', 40)->nullable();
            $table->boolean('open_access')->default(false);
            $table->text('summary')->nullable();
            $table->string('status', 12)->default('published');
            $table->foreignId('merged_into_id')->nullable()->constrained('publications')->nullOnDelete();
            $table->string('source', 16);
            $table->string('source_id', 64)->nullable();
            $table->timestamp('added_at')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'added_at']);
            $table->index(['status', 'year']);
            $table->index(['status', 'topic']);
            $table->index(['source', 'source_id']);
        });

        // Full-text search on the server (R2-02). SQLite has no such index; the tests use LIKE.
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            Schema::table('publications', function (Blueprint $table) {
                $table->fullText(['title', 'authors', 'venue', 'summary'], 'publications_search');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('publications');
    }
};
