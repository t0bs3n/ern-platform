<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * R5-10: the final editor's decision per round (docs/DATA_MODEL.md "submission_decisions"). Key and index names are given by
     * hand and stay under 64 characters. The three timestamps are explicitly nullable, so that the tests also pass on servers
     * with explicit_defaults_for_timestamp off (a second NOT NULL timestamp is refused there); the code always sets `saved_at`.
     * A row without an editor (the member left) stays. There is no JSON column.
     */
    public function up(): void
    {
        Schema::create('submission_decisions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('submission_id');
            $table->unsignedTinyInteger('round');
            $table->string('result', 10);
            $table->text('feedback')->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('saved_at')->nullable();
            $table->timestamp('send_requested_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->unsignedTinyInteger('send_failures')->default(0);
            $table->timestamps();

            $table->foreign('submission_id', 'sub_decisions_submission_fk')->references('id')->on('submissions')->cascadeOnDelete();
            $table->foreign('decided_by', 'sub_decisions_decided_by_fk')->references('id')->on('users')->nullOnDelete();
            $table->unique(['submission_id', 'round'], 'sub_decisions_submission_round_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('submission_decisions');
    }
};
