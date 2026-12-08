<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The queue of articles found automatically (R2-16). Nothing here is public. All columns of
 * docs/DATA_MODEL.md are made now, so the queue (R2-17) and the classifier (R2-18) need no migration.
 *
 * `found_at` has a default and every other timestamp is nullable: on MySQL and MariaDB with
 * `explicit_defaults_for_timestamp` off, the first plain timestamp column would otherwise change
 * itself on every update.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('publication_candidates', function (Blueprint $table) {
            $table->id();
            $table->string('source', 16);
            $table->string('source_id', 64);
            $table->string('doi', 255)->nullable();
            $table->string('type', 16);
            $table->text('title');
            $table->text('authors');
            $table->unsignedSmallInteger('year');
            $table->string('venue', 500);
            $table->string('language', 8)->default('en');
            $table->boolean('open_access')->default(false);
            $table->string('url', 2048)->nullable();
            $table->text('abstract')->nullable();
            $table->string('status', 12)->default('new');
            $table->boolean('esports')->nullable();
            $table->string('suggested_topic', 40)->nullable();
            $table->string('classifier_note', 255)->nullable();
            $table->unsignedTinyInteger('classify_attempts')->default(0);
            $table->timestamp('classified_at')->nullable();
            $table->foreignId('publication_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('found_at')->useCurrent();

            $table->unique(['source', 'source_id']);
            $table->unique('doi');
            $table->index(['status', 'found_at']);
            $table->index('decided_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('publication_candidates');
    }
};
