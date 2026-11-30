<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A member's saved publications (R2-10, docs/DATA_MODEL.md). Personal data: seen only by the member. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saved_publications', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('publication_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->primary(['user_id', 'publication_id']);
            $table->index('publication_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saved_publications');
    }
};
