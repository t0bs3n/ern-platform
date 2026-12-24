<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** R9-03: the id of an ERN abstract in the literature database, and its method. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conference_abstracts', function (Blueprint $table) {
            $table->string('literature_id', 32)->nullable()->unique();
            $table->string('method', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('conference_abstracts', function (Blueprint $table) {
            $table->dropUnique(['literature_id']);
        });
        Schema::table('conference_abstracts', function (Blueprint $table) {
            $table->dropColumn(['literature_id', 'method']);
        });
    }
};
