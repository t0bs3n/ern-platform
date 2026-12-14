<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * R5-08: one reviewer assigned to one submission, and the review itself (docs/DATA_MODEL.md "submission_reviews"). The
     * index and key names are given by hand: the names Laravel makes from long table names pass 64 characters on MySQL and
     * MariaDB. The two timestamps are explicitly nullable, so that the tests also pass on servers with
     * explicit_defaults_for_timestamp off. A row without a reviewer (the member left) stays; the unique index allows several
     * rows with an empty reviewer on all three databases.
     */
    public function up(): void
    {
        Schema::create('submission_reviews', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('submission_id');
            $table->unsignedBigInteger('reviewer_id')->nullable();
            $table->unsignedBigInteger('assigned_by')->nullable();
            $table->string('status', 10)->default('open');
            $table->string('recommendation', 10)->nullable();
            $table->text('comments')->nullable();
            $table->timestamp('assigned_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->foreign('submission_id', 'sub_reviews_submission_fk')->references('id')->on('submissions')->cascadeOnDelete();
            $table->foreign('reviewer_id', 'sub_reviews_reviewer_fk')->references('id')->on('users')->nullOnDelete();
            $table->foreign('assigned_by', 'sub_reviews_assigned_by_fk')->references('id')->on('users')->nullOnDelete();
            $table->unique(['submission_id', 'reviewer_id'], 'sub_reviews_submission_reviewer_unique');
            $table->index(['reviewer_id', 'status'], 'sub_reviews_reviewer_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('submission_reviews');
    }
};
