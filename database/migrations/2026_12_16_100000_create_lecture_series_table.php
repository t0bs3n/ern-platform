<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** One autumn series (R3-11, docs/DATA_MODEL.md). Dates and topics only: no personal data. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lecture_series', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('year')->unique();
            $table->string('schedule_note', 120);
            $table->string('timezone', 64)->default('Europe/Oslo');
            $table->string('status', 10)->default('draft');
            $table->boolean('takes_proposals')->default(false);
            $table->date('call_closes_on')->nullable();
            $table->string('selection_period', 60)->nullable();
            $table->date('answer_by')->nullable();
            $table->string('dates_agreed_by', 60)->nullable();
            $table->text('across_questions')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lecture_series');
    }
};
