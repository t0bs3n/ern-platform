<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** R4-35: a member's claim to be an author of an abstract (docs/DATA_MODEL.md, "Release 4", `conference_abstract_claims`). Personal data. */
    public function up(): void
    {
        Schema::create('conference_abstract_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_abstract_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('author_position');
            $table->string('author_name', 120);
            $table->string('note', 500)->nullable();
            $table->string('status', 10);
            $table->unsignedSmallInteger('confirmed_position')->nullable();
            $table->string('refusal_reason', 500)->nullable();
            // Explicitly nullable: MySQL and MariaDB fill a first NOT NULL timestamp column when explicit_defaults_for_timestamp is off.
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            // Named by hand: the generated names are longer than the 64 characters MySQL and MariaDB allow.
            $table->unique(['user_id', 'conference_abstract_id'], 'abstract_claims_user_abstract_unique');
            // NULL values do not collide, so only a confirmed claim holds a position.
            $table->unique(['conference_abstract_id', 'confirmed_position'], 'abstract_claims_position_unique');
            $table->index(['conference_abstract_id', 'status'], 'abstract_claims_abstract_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conference_abstract_claims');
    }
};
