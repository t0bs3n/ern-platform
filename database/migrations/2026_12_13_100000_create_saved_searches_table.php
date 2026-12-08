<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A member's saved searches (R2-12, docs/DATA_MODEL.md). Personal data: the words reveal what a person reads. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saved_searches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // No default: MySQL refuses a default on a JSON column.
            $table->json('params');
            $table->char('params_hash', 64);
            $table->timestamps();
            $table->unique(['user_id', 'params_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saved_searches');
    }
};
