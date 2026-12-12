<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** R4-13: the text the conference team writes (Markdown) for the Program tab before the program is published. */
    public function up(): void
    {
        Schema::table('conferences', function (Blueprint $table) {
            $table->text('program_note')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('conferences', function (Blueprint $table) {
            $table->dropColumn('program_note');
        });
    }
};
