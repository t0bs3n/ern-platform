<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One "saved at" time for each of the three texts of the speaker's materials (R3-23), so that "My lectures" can say
 * per item whether it is waiting to be sent for review. The existing `materials_changed_at` is one value for all items.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lecture_proposals', function (Blueprint $table) {
            $table->timestamp('mat_reading_at')->nullable()->after('mat_activity');
            $table->timestamp('mat_questions_at')->nullable()->after('mat_reading_at');
            $table->timestamp('mat_activity_at')->nullable()->after('mat_questions_at');
        });
    }

    public function down(): void
    {
        Schema::table('lecture_proposals', function (Blueprint $table) {
            $table->dropColumn(['mat_reading_at', 'mat_questions_at', 'mat_activity_at']);
        });
    }
};
