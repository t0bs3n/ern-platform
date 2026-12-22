<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who declared a conflict of interest as the final editor (R5-43). The mark `submissions.editor_conflict` says only that somebody
 * did. This table keeps the person, so that they stay out of the decision after they give the role away.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('submission_editor_conflicts', function (Blueprint $table) {
            $table->foreignId('submission_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained();
            $table->primary(['submission_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('submission_editor_conflicts');
    }
};
