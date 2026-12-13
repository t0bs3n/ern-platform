<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * R4-21: a teaching unit made from an ERNC talk links to the abstract of that talk (docs/DATA_MODEL.md, "teaching_units:
 * new column"). One abstract belongs to at most one unit. Deleting the abstract keeps the unit and empties the link.
 */
return new class extends Migration
{
    public function up(): void
    {
        // The default index names are 43 and 44 characters long.
        Schema::table('teaching_units', function (Blueprint $table) {
            $table->foreignId('conference_abstract_id')->nullable()->unique()->constrained('conference_abstracts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('teaching_units', fn (Blueprint $table) => $table->dropForeign(['conference_abstract_id']));
        Schema::table('teaching_units', fn (Blueprint $table) => $table->dropUnique(['conference_abstract_id']));
        Schema::table('teaching_units', fn (Blueprint $table) => $table->dropColumn('conference_abstract_id'));
    }
};
