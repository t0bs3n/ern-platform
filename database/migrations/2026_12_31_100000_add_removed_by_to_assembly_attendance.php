<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who removed a member from the attendance list (R8-15, decided by Tobi on 12 December 2026). Set only by an admin's "Remove" and
 * cleared by any later check-in. A row with this column set is not counted on the result sheet: the person never attended, or was
 * added by mistake. A member's own "I am leaving the assembly" leaves it empty, so the member stays in the minutes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assembly_attendance', function (Blueprint $table) {
            $table->foreignId('removed_by')->nullable()->after('added_by')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('assembly_attendance', function (Blueprint $table) {
            $table->dropConstrainedForeignId('removed_by');
        });
    }
};
