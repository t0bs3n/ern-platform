<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * R5-01: the submission settings of a conference. The deadline is a datetime that holds UTC (typed in the conference's zone).
     * The strands are json without a database default (MySQL and MariaDB take none on json).
     */
    public function up(): void
    {
        Schema::table('conferences', function (Blueprint $table) {
            $table->boolean('submissions_on_platform')->default(false);
            $table->dateTime('submission_deadline_at')->nullable();
            $table->date('decisions_on')->nullable();
            $table->date('revisions_due_on')->nullable();
            $table->date('register_by_on')->nullable();
            $table->json('submission_strands')->nullable();
            $table->unsignedSmallInteger('submission_word_limit')->default(500);
        });
    }

    public function down(): void
    {
        Schema::table('conferences', function (Blueprint $table) {
            $table->dropColumn(['submissions_on_platform', 'submission_deadline_at', 'decisions_on', 'revisions_due_on', 'register_by_on', 'submission_strands', 'submission_word_limit']);
        });
    }
};
