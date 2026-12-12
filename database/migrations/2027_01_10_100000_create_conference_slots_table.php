<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** R4-12: one talk or item of a session (docs/DATA_MODEL.md, "Release 4", `conference_slots`). Times are UTC. */
    public function up(): void
    {
        Schema::create('conference_slots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_session_id')->constrained()->cascadeOnDelete();
            // A room with slots cannot be removed (restrict); null is an item in every room.
            $table->foreignId('conference_room_id')->nullable()->constrained()->restrictOnDelete();
            // One slot per abstract; deleting the abstract deletes its slot.
            $table->foreignId('conference_abstract_id')->nullable()->unique()->constrained()->cascadeOnDelete();
            $table->string('title', 400)->nullable();
            $table->string('speaker_line', 300)->nullable();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->timestamps();

            $table->index(['conference_session_id', 'starts_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conference_slots');
    }
};
