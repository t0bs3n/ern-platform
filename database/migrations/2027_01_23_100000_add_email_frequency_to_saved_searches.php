<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * R6-06: how often a member wants an e-mail about new entries of a saved search (docs/DATA_MODEL.md "saved_searches: new columns").
     * Every row that exists before this migration gets `none` from the default: older searches stay silent (question 2 of release 6).
     * `digest_checked_at` is explicitly nullable (MariaDB with `explicit_defaults_for_timestamp` off would otherwise add a default).
     * The index serves the daily job (R6-08); its name is given, to stay far under 64 characters.
     */
    public function up(): void
    {
        Schema::table('saved_searches', function (Blueprint $table) {
            $table->string('email_frequency', 5)->default('none');
            $table->timestamp('digest_checked_at')->nullable();
            $table->index(['email_frequency', 'digest_checked_at'], 'saved_searches_digest_due_index');
        });
    }

    public function down(): void
    {
        Schema::table('saved_searches', function (Blueprint $table) {
            // SQLite needs the index gone before its columns.
            $table->dropIndex('saved_searches_digest_due_index');
        });
        Schema::table('saved_searches', function (Blueprint $table) {
            $table->dropColumn(['email_frequency', 'digest_checked_at']);
        });
    }
};
