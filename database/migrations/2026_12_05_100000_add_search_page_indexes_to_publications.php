<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The search page counts languages and finds the last check date on every view. With thousands
 * of entries both scanned the whole table (second review of 4 December 2026).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('publications', function (Blueprint $table) {
            $table->index(['status', 'language']);
            $table->index(['status', 'checked_at']);
        });
    }

    public function down(): void
    {
        Schema::table('publications', function (Blueprint $table) {
            $table->dropIndex(['status', 'language']);
            $table->dropIndex(['status', 'checked_at']);
        });
    }
};
