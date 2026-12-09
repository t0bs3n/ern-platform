<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who was present at a General Assembly (R8-10, docs/DATA_MODEL.md). Personal data, part of the minutes. There is no column
 * about votes, on purpose. `checked_in_at` is nullable in the schema (so MySQL and MariaDB with explicit_defaults_for_timestamp
 * off add no default and no ON UPDATE), but the code always sets it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assembly_attendance', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assembly_id')->constrained('assemblies')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 250);
            $table->string('kind', 14)->nullable();
            $table->timestamp('checked_in_at')->nullable();
            $table->timestamp('left_at')->nullable();
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unique(['assembly_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assembly_attendance');
    }
};
