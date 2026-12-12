<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A board entry on About Us has a term (R8-19): the first and the last day in office. Both are optional. An entry whose
 * `term_until` lies before today shows under "Former ERN Board Members".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('team_members', function (Blueprint $table) {
            $table->date('term_from')->nullable()->after('position');
            $table->date('term_until')->nullable()->after('term_from');
        });
    }

    public function down(): void
    {
        Schema::table('team_members', function (Blueprint $table) {
            $table->dropColumn(['term_from', 'term_until']);
        });
    }
};
