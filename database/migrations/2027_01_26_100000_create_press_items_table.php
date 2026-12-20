<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * R6-03: the headlines the platform collects from the press feeds (docs/DATA_MODEL.md "press_items").
     * A varchar(2048) cannot be in a unique key on MySQL and MariaDB, so the two unique keys use sha256 hashes:
     * `guid_hash` (the feed's own id of the item) and `url_hash` (the normalized link; a feed that makes a new id on every
     * fetch would otherwise fill the check list with the same headline every day).
     * The three times are explicitly nullable: on MySQL and MariaDB with `explicit_defaults_for_timestamp` off, a first
     * NOT NULL timestamp updates itself on every save, so R6-04's status change would move `published_at`. The code always
     * fills `published_at` and `found_at`. There is no `timestamps()`: the times below are the record.
     */
    public function up(): void
    {
        Schema::create('press_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('press_source_id')->constrained('press_sources')->cascadeOnDelete();
            $table->char('guid_hash', 64);
            $table->char('url_hash', 64);
            $table->string('title', 300);
            $table->string('url', 2048);
            $table->string('category', 40)->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('found_at')->nullable();
            $table->string('status', 10)->default('waiting');
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();

            $table->unique(['press_source_id', 'guid_hash'], 'press_items_source_guid_unique');
            $table->unique(['press_source_id', 'url_hash'], 'press_items_source_url_unique');
            $table->index(['status', 'published_at'], 'press_items_status_published_index');
            $table->index(['status', 'found_at'], 'press_items_status_found_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('press_items');
    }
};
