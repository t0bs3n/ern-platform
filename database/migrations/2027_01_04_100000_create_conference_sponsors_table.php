<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * R4-18: the sponsors of a conference (docs/DATA_MODEL.md, "Release 4", `conference_sponsors`). Company data only:
     * no contact person, address or contract. The logo is a private file; only its path and size are stored.
     */
    public function up(): void
    {
        Schema::create('conference_sponsors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('level', 10);
            $table->string('link', 500)->nullable();
            $table->string('logo_path', 255)->nullable();
            $table->unsignedSmallInteger('logo_width')->nullable();
            $table->unsignedSmallInteger('logo_height')->nullable();
            $table->date('agreed_on')->nullable();
            $table->boolean('shown')->default(false);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->index(['conference_id', 'shown', 'level']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conference_sponsors');
    }
};
