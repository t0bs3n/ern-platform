<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Teaching units (R3-01, docs/DATA_MODEL.md). The column `lecture_proposal_id` is not here:
 * `lecture_proposals` does not exist yet, and MySQL refuses a foreign key to a missing table.
 * The migration of R3-14 adds it. Every timestamp is nullable, and no text or JSON column has a
 * default (MySQL refuses one).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('teaching_units', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 90)->unique();
            $table->string('title', 250);
            $table->string('speaker_line', 500);
            $table->string('topic', 60);
            $table->string('level', 30);
            $table->string('prerequisites', 200)->default('None');
            $table->string('brief_start', 600)->nullable();
            $table->string('brief_purpose', 600)->nullable();
            $table->string('brief_conclusion', 600)->nullable();
            $table->text('outcomes')->nullable();
            $table->text('questions_before')->nullable();
            $table->text('questions_seminar')->nullable();
            $table->text('activity')->nullable();
            $table->string('recording_provider', 8)->nullable();
            $table->string('recording_id', 32)->nullable();
            $table->unsignedSmallInteger('recording_minutes')->nullable();
            $table->json('chapters')->nullable();
            $table->date('recorded_on')->nullable();
            $table->string('recorded_where', 150)->nullable();
            $table->mediumText('transcript')->nullable();
            $table->boolean('transcript_checked')->default(false);
            $table->string('slides_path', 255)->nullable();
            $table->string('slides_ext', 5)->nullable();
            $table->boolean('permission_recording')->default(false);
            $table->boolean('permission_slides_share')->default(false);
            $table->boolean('permission_slides_adapt')->default(false);
            $table->timestamp('permissions_at')->nullable();
            $table->string('permissions_text_version', 16)->nullable();
            $table->timestamp('permission_withdrawn_at')->nullable();
            $table->string('permissions_source', 8)->nullable();
            $table->string('status', 10)->default('draft');
            $table->unsignedSmallInteger('version_minor')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->json('draft')->nullable();
            $table->timestamp('draft_saved_at')->nullable();
            $table->foreignId('draft_saved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'topic']);
            $table->index(['status', 'level']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teaching_units');
    }
};
