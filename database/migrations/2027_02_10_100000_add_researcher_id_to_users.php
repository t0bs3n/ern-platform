<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Which person of the atlas a member says they are (R9-25). One member per person, one person per member. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('researcher_id')->nullable()->unique()->constrained('researchers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['researcher_id']);
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['researcher_id']);
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('researcher_id');
        });
    }
};
