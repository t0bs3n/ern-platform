<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The e-mails to all members (R8-05, docs/DATA_MODEL.md). The column assembly_id is left out on purpose:
 * R8-08 adds it together with assemblies.invitation_mailing_id, because the two keys point at each other.
 * No address is stored: the recipients are read from `users` at sending time. The timestamp columns are
 * explicitly nullable, so that MySQL and MariaDB keep them empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_mailings', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 10);
            $table->string('subject', 150);
            $table->text('body');
            $table->string('status', 10)->default('draft')->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedBigInteger('cursor_user_id')->default(0);
            $table->unsignedInteger('recipients_count')->nullable();
            $table->unsignedInteger('sent_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->unsignedInteger('by_post_count')->default(0);
            $table->string('pause_reason', 20)->nullable();
            $table->timestamps();
        });

        Schema::create('member_mailing_failures', function (Blueprint $table) {
            $table->foreignId('mailing_id')->constrained('member_mailings')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->primary(['mailing_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('member_mailing_failures');
        Schema::dropIfExists('member_mailings');
    }
};
