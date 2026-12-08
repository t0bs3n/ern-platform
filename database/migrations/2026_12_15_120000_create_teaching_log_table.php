<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Who did what in the Teaching tab and in "My lectures" (R3-01, docs/DATA_MODEL.md). Ids and action words only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('teaching_log', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 24);
            // No foreign keys on the next two: proposals are deleted by rule, units can be deleted, the line stays.
            $table->unsignedBigInteger('lecture_proposal_id')->nullable();
            $table->unsignedBigInteger('teaching_unit_id')->nullable();
            // A step word, a version or a count. Never free text from a person.
            $table->string('detail', 60)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index('created_at');
            $table->index(['teaching_unit_id', 'created_at']);
            $table->index('lecture_proposal_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teaching_log');
    }
};
