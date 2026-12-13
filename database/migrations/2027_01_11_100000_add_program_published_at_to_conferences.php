<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** R4-12: null means the program of the conference is not public (question 5). Set once by "Publish the program". */
    public function up(): void
    {
        Schema::table('conferences', function (Blueprint $table) {
            $table->timestamp('program_published_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('conferences', function (Blueprint $table) {
            $table->dropColumn('program_published_at');
        });
    }
};
