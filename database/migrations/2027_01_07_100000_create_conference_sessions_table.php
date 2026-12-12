<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** R4-11: the sessions of a conference (docs/DATA_MODEL.md, "Release 4", `conference_sessions`). Times are UTC. */
    public function up(): void
    {
        Schema::create('conference_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained()->cascadeOnDelete();
            $table->string('title', 120);
            $table->string('kind', 10);
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('note', 300)->nullable();
            $table->string('stream_url', 300)->nullable();
            $table->timestamps();

            $table->index(['conference_id', 'starts_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conference_sessions');
    }
};
