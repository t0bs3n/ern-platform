<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Votes at a General Assembly (R8-11, docs/DATA_MODEL.md "Secret ballots"). `assembly_voters` (who voted) and `assembly_ballots`
 * (what was voted) share nothing but the vote id: no user, session, network or time column on the ballot, no id and no time on
 * the voters, and a random 32-character id for a ballot. The timestamps of `assembly_votes` are explicitly nullable, so MySQL
 * and MariaDB with explicit_defaults_for_timestamp off add no default and no ON UPDATE.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assembly_votes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assembly_id')->constrained('assemblies')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('kind', 10);
            $table->string('topic', 16);
            $table->string('title', 300);
            $table->unsignedTinyInteger('places')->nullable();
            $table->string('majority', 16);
            $table->foreignId('subject_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 10)->default('draft');
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedSmallInteger('present_count')->nullable();
            $table->unsignedSmallInteger('ballots_count')->nullable();
            $table->unsignedSmallInteger('yes_count')->nullable();
            $table->unsignedSmallInteger('no_count')->nullable();
            $table->unsignedSmallInteger('abstain_count')->nullable();
            $table->unsignedSmallInteger('empty_count')->nullable();
            $table->boolean('passed')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->foreignId('applied_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
        });

        Schema::create('assembly_candidates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vote_id')->constrained('assembly_votes')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 250);
            $table->unsignedTinyInteger('position');
            $table->unsignedSmallInteger('votes')->nullable();
            $table->unsignedTinyInteger('rank')->nullable();
            $table->string('outcome', 12)->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->unique(['vote_id', 'user_id']);
        });

        Schema::create('assembly_vote_exclusions', function (Blueprint $table) {
            $table->foreignId('vote_id')->constrained('assembly_votes')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->primary(['vote_id', 'user_id']);
        });

        // Who has voted. No id and no time: on InnoDB the rows are stored in key order (vote, member), not in the order of voting.
        Schema::create('assembly_voters', function (Blueprint $table) {
            $table->foreignId('vote_id')->constrained('assembly_votes')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->primary(['vote_id', 'user_id']);
        });

        // What was voted. A random key (never an auto-increment number, never time-ordered), nothing about a person.
        Schema::create('assembly_ballots', function (Blueprint $table) {
            $table->char('id', 32)->primary();
            $table->foreignId('vote_id')->constrained('assembly_votes')->cascadeOnDelete();
            $table->string('answer', 8)->nullable();
            $table->string('choices', 120)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assembly_ballots');
        Schema::dropIfExists('assembly_voters');
        Schema::dropIfExists('assembly_vote_exclusions');
        Schema::dropIfExists('assembly_candidates');
        Schema::dropIfExists('assembly_votes');
    }
};
