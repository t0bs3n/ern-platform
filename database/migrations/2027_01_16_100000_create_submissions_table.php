<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * R5-02: the submissions of a conference, and the counter of its reference numbers (decided by Tobi on 13 December 2026:
     * a number is never given twice, also not after a submission is deleted). Only the sha256 of the private link's token is
     * stored; there is no column for the token, an internet address or a browser. `sections` is json without a database
     * default (MySQL and MariaDB take none on json); the model sets `[]`. The timestamps are nullable, so that the tests also
     * pass on servers with explicit_defaults_for_timestamp off.
     */
    public function up(): void
    {
        Schema::table('conferences', function (Blueprint $table) {
            $table->unsignedInteger('submissions_next_number')->default(1);
        });

        Schema::create('submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conference_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->string('reference', 40)->nullable();
            $table->string('status', 10)->default('draft');
            $table->string('title', 300)->nullable();
            $table->string('format', 10)->nullable();
            $table->string('strand', 80)->nullable();
            $table->string('author_name', 150)->nullable();
            $table->string('email', 255);
            $table->string('affiliation', 150)->nullable();
            $table->text('coauthors')->nullable();
            $table->json('sections');
            $table->text('reference_list')->nullable();
            $table->string('keywords', 400)->nullable();
            $table->json('unavailable_days')->nullable();
            $table->boolean('registration_promised')->default(false);
            $table->boolean('coauthors_agreed')->default(false);
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('revised_at')->nullable();
            $table->json('before_revision')->nullable();
            $table->boolean('editor_conflict')->default(false);
            $table->foreignId('conference_abstract_id')->nullable()->unique()->constrained('conference_abstracts')->nullOnDelete();
            $table->timestamps();

            $table->unique(['conference_id', 'reference']);
            $table->index(['conference_id', 'status']);
            $table->index('email');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('submissions');

        Schema::table('conferences', function (Blueprint $table) {
            $table->dropColumn('submissions_next_number');
        });
    }
};
