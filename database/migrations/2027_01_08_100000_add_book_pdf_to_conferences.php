<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** R4-19: the Book of Abstracts as a file (docs/DATA_MODEL.md, "Release 4", `conferences`). `book_pdf_url` stays as the fallback link. */
    public function up(): void
    {
        Schema::table('conferences', function (Blueprint $table) {
            $table->string('book_pdf_path', 255)->nullable()->after('book_pdf_url');
            $table->unsignedSmallInteger('book_pdf_pages')->nullable()->after('book_pdf_path');
            $table->unsignedInteger('book_pdf_bytes')->nullable()->after('book_pdf_pages');
        });
    }

    public function down(): void
    {
        Schema::table('conferences', function (Blueprint $table) {
            $table->dropColumn(['book_pdf_path', 'book_pdf_pages', 'book_pdf_bytes']);
        });
    }
};
