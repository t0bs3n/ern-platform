<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** R4-11: the rooms of a conference (docs/DATA_MODEL.md, "Release 4", `conference_rooms`). */
    public function up(): void
    {
        Schema::create('conference_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['conference_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conference_rooms');
    }
};
