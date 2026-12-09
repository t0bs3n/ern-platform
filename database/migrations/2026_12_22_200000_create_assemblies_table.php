<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The General Assemblies (R8-07, docs/DATA_MODEL.md). The column invitation_mailing_id is left out on
 * purpose: R8-08 adds it together with member_mailings.assembly_id, because the two keys point at
 * each other. starts_at is a dateTime, not a timestamp: it holds the UTC value as written. The
 * timestamp columns are explicitly nullable, so that MySQL and MariaDB keep them empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assemblies', function (Blueprint $table) {
            $table->id();
            $table->string('title', 150);
            $table->string('format', 10);
            $table->dateTime('starts_at');
            $table->string('timezone', 64)->default('Europe/Berlin');
            $table->string('place', 300)->nullable();
            $table->string('video_link', 500)->nullable();
            $table->text('agenda');
            $table->boolean('names_statutes')->default(false);
            $table->boolean('names_dissolution')->default(false);
            $table->boolean('names_merger')->default(false);
            $table->boolean('names_legal_form')->default(false);
            $table->text('board_message')->nullable();
            $table->string('status', 10)->default('draft');
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->string('chair_name', 150)->nullable();
            $table->string('minute_taker_name', 150)->nullable();
            $table->string('minutes_path', 255)->nullable();
            $table->timestamp('minutes_uploaded_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index('starts_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assemblies');
    }
};
