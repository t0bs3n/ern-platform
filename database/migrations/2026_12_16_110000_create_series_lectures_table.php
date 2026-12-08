<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One lecture date of a series (R3-11, docs/DATA_MODEL.md). The columns proposal_id and
 * public_proposal_id are left out on purpose: the migration of R3-14 adds them with their foreign keys,
 * once lecture_proposals exists. The public_* columns are created empty: R3-21 fills them.
 * starts_at is a dateTime, not a timestamp: it holds the UTC value as written (see DATA_MODEL.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('series_lectures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lecture_series_id')->constrained('lecture_series')->cascadeOnDelete();
            $table->unsignedTinyInteger('number');
            $table->dateTime('starts_at');
            $table->unsignedSmallInteger('minutes')->default(45);
            $table->string('topic', 200);
            $table->string('topic_description', 500)->nullable();
            $table->text('questions')->nullable();
            $table->string('public_title', 200)->nullable();
            $table->string('public_speaker', 300)->nullable();
            $table->text('public_description')->nullable();
            $table->string('public_level', 30)->nullable();
            $table->foreignId('teaching_unit_id')->nullable()->constrained('teaching_units')->nullOnDelete();
            $table->timestamps();
            $table->unique(['lecture_series_id', 'number']);
            $table->index('starts_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('series_lectures');
    }
};
