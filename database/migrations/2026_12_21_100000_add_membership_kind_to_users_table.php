<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The kind of membership (R8-01): `ordinary` or `extraordinary`, empty while not set, and the honorary mark.
 * No backfill: every existing member starts as "Not set" (decided by Tobi on 9 December 2026). No index:
 * the table holds about 700 rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('membership_kind', 14)->nullable();
            $table->boolean('honorary')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['membership_kind', 'honorary']);
        });
    }
};
