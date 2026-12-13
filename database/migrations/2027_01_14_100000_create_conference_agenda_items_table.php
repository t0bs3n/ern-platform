<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A member's personal agenda of a conference (R4-14, docs/DATA_MODEL.md "Release 4"). Personal data: seen only by the member.
 * Same shape as `saved_publications`. Deleting a slot (also through its session or abstract) deletes its agenda rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conference_agenda_items', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conference_slot_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->primary(['user_id', 'conference_slot_id']);
            $table->index('conference_slot_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conference_agenda_items');
    }
};
