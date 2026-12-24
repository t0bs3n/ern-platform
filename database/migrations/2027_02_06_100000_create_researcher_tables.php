<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * R9-08: the people who wrote the works of the atlas, and which works they wrote. Public bibliographic data, never
 * member data. `work_id` has no foreign key, as in the other tables of a work (R9-03). The key columns stand first and in
 * this order, because the backup reads a table by its primary key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('researchers', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 120)->unique();
            $table->string('literature_key', 32)->nullable()->unique();
            $table->string('name', 150);
            $table->string('family_name', 100);
            $table->string('match_name', 150)->index();
            $table->string('institution', 200)->nullable();
            $table->string('orcid', 19)->nullable()->unique();
            $table->string('state', 10)->default('shown');
            $table->dateTime('objected_at')->nullable();
            $table->float('map_x')->nullable();
            $table->float('map_y')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();
            $table->index(['state', 'updated_at']);
        });

        Schema::create('work_researchers', function (Blueprint $table) {
            $table->string('work_type', 16);
            $table->unsignedBigInteger('work_id');
            $table->foreignId('researcher_id')->constrained('researchers')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->primary(['work_type', 'work_id', 'researcher_id']);
            $table->index('researcher_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_researchers');
        Schema::dropIfExists('researchers');
    }
};
