<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Who did what in the Database tab (R2-08, docs/DATA_MODEL.md). Ids and an action word only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('database_log', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 24);
            $table->foreignId('publication_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('candidate_id')->nullable();
            $table->string('detail', 60)->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('database_log');
    }
};
