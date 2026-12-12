<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * R4-03: the abstracts of a conference, as printed in a Book of Abstracts (docs/DATA_MODEL.md,
     * "Release 4"). The four list columns have no database default: MySQL and MariaDB do not take a literal
     * default on a json column, so the model sets `[]`. `references` is a reserved word in MySQL: the
     * framework quotes every column, so it works here and in Eloquent; never use it in raw SQL.
     */
    public function up(): void
    {
        Schema::create('conference_abstracts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained()->cascadeOnDelete();
            $table->string('ref', 40)->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->string('title', 400);
            $table->string('byline', 1000);
            $table->json('authors');
            $table->json('sections');
            $table->json('keywords');
            $table->json('references');
            $table->string('format', 10);
            $table->unsignedSmallInteger('book_page')->nullable();
            $table->string('status', 10)->default('draft');
            $table->string('recording_provider', 8)->nullable();
            $table->string('recording_id', 32)->nullable();
            $table->unsignedSmallInteger('recording_minutes')->nullable();
            $table->boolean('recording_soon')->default(false);
            $table->mediumText('transcript')->nullable();
            $table->boolean('transcript_checked')->default(false);
            $table->boolean('recording_agreed')->default(false);
            $table->string('recording_agreed_source', 12)->nullable();
            $table->date('recording_agreed_on')->nullable();
            $table->timestamps();

            $table->index(['conference_id', 'status', 'position']);
            $table->unique(['conference_id', 'ref']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conference_abstracts');
    }
};
