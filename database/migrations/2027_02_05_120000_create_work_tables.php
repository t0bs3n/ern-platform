<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * R9-03: the topics, themes and countries of a work (a publication or an ERN abstract).
 * `work_id` has no foreign key, because it points into two tables: the models delete the rows (App\Atlas\Work).
 * The key columns stand first and in this order, because the backup reads a table by its primary key.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['work_topics' => ['topic', 40], 'work_themes' => ['theme', 60], 'work_countries' => ['country', 2]] as $name => [$column, $length]) {
            Schema::create($name, function (Blueprint $table) use ($column, $length) {
                $table->string('work_type', 16);
                $table->unsignedBigInteger('work_id');
                $column === 'country' ? $table->char($column, $length) : $table->string($column, $length);
                $table->primary(['work_type', 'work_id', $column]);
                $table->index([$column, 'work_type', 'work_id']);
            });
        }
    }

    public function down(): void
    {
        foreach (['work_topics', 'work_themes', 'work_countries'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
