<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The essential readings of a teaching unit (R3-01, docs/DATA_MODEL.md). Needs `teaching_units`, so it is dated later. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('teaching_unit_publication', function (Blueprint $table) {
            $table->foreignId('teaching_unit_id')->constrained()->cascadeOnDelete();
            $table->foreignId('publication_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position')->default(0);
            $table->primary(['teaching_unit_id', 'publication_id']);
            // The cascade and the move of readings on a merge (R2-20) look up by publication.
            $table->index('publication_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teaching_unit_publication');
    }
};
