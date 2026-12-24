<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** R9-09: the team has set the people of this work by hand. The import then never adds any, also when the list is empty. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['publications', 'conference_abstracts'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->boolean('people_by_hand')->default(false));
        }
    }

    public function down(): void
    {
        foreach (['publications', 'conference_abstracts'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('people_by_hand'));
        }
    }
};
