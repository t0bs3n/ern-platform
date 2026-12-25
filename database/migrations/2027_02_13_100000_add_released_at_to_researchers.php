<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** R1-84: when somebody decided by hand that a held person is another one than who objected. An import does not ask again then. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('researchers', function (Blueprint $table) {
            $table->dateTime('released_at')->nullable()->after('objected_at');
        });
    }

    public function down(): void
    {
        Schema::table('researchers', function (Blueprint $table) {
            $table->dropColumn('released_at');
        });
    }
};
