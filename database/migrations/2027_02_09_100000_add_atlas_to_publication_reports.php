<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Notes and objections from the atlas (R9-24) in the list of the problem reports: what a note is about, and the person if it
 * is about one. Still nothing about the sender.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('publication_reports', function (Blueprint $table) {
            $table->unsignedBigInteger('publication_id')->nullable()->change();
            $table->text('note')->nullable()->change();
        });
        Schema::table('publication_reports', function (Blueprint $table) {
            $table->string('about', 10)->default('entry')->after('publication_id');
            $table->foreignId('researcher_id')->nullable()->after('about')->constrained('researchers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        // The old table knows no note without an entry or without a text.
        DB::table('publication_reports')->whereNull('publication_id')->orWhereNull('note')->delete();
        Schema::table('publication_reports', function (Blueprint $table) {
            $table->dropConstrainedForeignId('researcher_id');
            $table->dropColumn('about');
        });
        Schema::table('publication_reports', function (Blueprint $table) {
            $table->unsignedBigInteger('publication_id')->nullable(false)->change();
            $table->text('note')->nullable(false)->change();
        });
    }
};
