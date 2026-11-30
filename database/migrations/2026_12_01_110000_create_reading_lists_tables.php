<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Reading lists of the database (R2-07, docs/DATA_MODEL.md). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reading_lists', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 80)->unique();
            $table->string('name', 150);
            $table->string('note', 500);
            $table->string('order', 12)->default('newest_first');
            $table->string('status', 12)->default('draft');
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('reading_list_publication', function (Blueprint $table) {
            $table->foreignId('reading_list_id')->constrained()->cascadeOnDelete();
            $table->foreignId('publication_id')->constrained()->cascadeOnDelete();
            $table->timestamp('added_at')->nullable();
            $table->primary(['reading_list_id', 'publication_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reading_list_publication');
        Schema::dropIfExists('reading_lists');
    }
};
