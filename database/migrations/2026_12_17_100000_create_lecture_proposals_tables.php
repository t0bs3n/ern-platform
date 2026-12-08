<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lecture proposals and the lecture team's feedback (R3-14, docs/DATA_MODEL.md). There is no column for the
 * private link's token, only for its hash. No internet address and no browser detail. The same migration adds
 * the three columns that R3-01 and R3-11 left out, with their foreign keys, now that lecture_proposals exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lecture_proposals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lecture_series_id')->nullable()->constrained('lecture_series')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('source', 8)->default('form');
            $table->char('token_hash', 64)->unique();
            $table->string('title', 200);
            $table->text('description');
            $table->string('level', 30);
            $table->string('format', 60);
            $table->text('outcomes')->nullable();
            $table->string('name', 150);
            $table->string('email', 255);
            $table->text('expertise')->nullable();
            $table->text('materials_offer')->nullable();
            $table->text('support_wish')->nullable();
            $table->string('availability', 200)->nullable();
            $table->string('timezone_note', 100)->nullable();
            $table->unsignedTinyInteger('step')->default(0);
            $table->string('outcome', 16)->nullable();
            $table->timestamp('outcome_at')->nullable();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('internal_notes')->nullable();
            $table->boolean('perm_recording')->default(false);
            $table->boolean('perm_slides_share')->default(false);
            $table->boolean('perm_slides_adapt')->default(false);
            $table->timestamp('permissions_at')->nullable();
            $table->string('permissions_text_version', 16)->nullable();
            $table->timestamp('permission_withdrawn_at')->nullable();
            $table->string('slides_path', 255)->nullable();
            $table->string('slides_ext', 5)->nullable();
            $table->timestamp('slides_uploaded_at')->nullable();
            $table->text('mat_reading')->nullable();
            $table->text('mat_questions')->nullable();
            $table->text('mat_activity')->nullable();
            $table->timestamp('materials_changed_at')->nullable();
            $table->timestamp('materials_sent_at')->nullable();
            $table->timestamp('materials_accepted_at')->nullable();
            $table->timestamps();
            $table->index('email');
            $table->index(['step', 'outcome']);
        });

        Schema::create('proposal_feedback', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lecture_proposal_id')->constrained('lecture_proposals')->cascadeOnDelete();
            $table->text('body');
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::table('teaching_units', function (Blueprint $table) {
            $table->foreignId('lecture_proposal_id')->nullable()->unique()->constrained('lecture_proposals')->nullOnDelete();
        });

        Schema::table('series_lectures', function (Blueprint $table) {
            $table->foreignId('proposal_id')->nullable()->unique()->constrained('lecture_proposals')->nullOnDelete();
            $table->foreignId('public_proposal_id')->nullable()->constrained('lecture_proposals')->nullOnDelete();
        });
    }

    public function down(): void
    {
        // The foreign key goes first, then the unique index, then the column (MySQL refuses the other order,
        // and SQLite refuses to drop a column that still has an index).
        Schema::table('series_lectures', fn (Blueprint $table) => $table->dropForeign(['proposal_id']));
        Schema::table('series_lectures', fn (Blueprint $table) => $table->dropUnique(['proposal_id']));
        Schema::table('series_lectures', fn (Blueprint $table) => $table->dropColumn('proposal_id'));
        Schema::table('series_lectures', fn (Blueprint $table) => $table->dropConstrainedForeignId('public_proposal_id'));

        Schema::table('teaching_units', fn (Blueprint $table) => $table->dropForeign(['lecture_proposal_id']));
        Schema::table('teaching_units', fn (Blueprint $table) => $table->dropUnique(['lecture_proposal_id']));
        Schema::table('teaching_units', fn (Blueprint $table) => $table->dropColumn('lecture_proposal_id'));

        Schema::dropIfExists('proposal_feedback');
        Schema::dropIfExists('lecture_proposals');
    }
};
