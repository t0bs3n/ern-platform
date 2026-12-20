<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * R6-02: the press sites whose public feed the platform reads (docs/DATA_MODEL.md "press_sources").
     * `feed_hash` (sha256 of the normalized feed address) is the unique key: a unique index on the 2,048-character
     * address itself would pass on SQLite but be refused by MySQL and MariaDB (key longer than 3,072 bytes).
     * The timestamp columns are explicitly nullable (MySQL and MariaDB).
     */
    public function up(): void
    {
        Schema::create('press_sources', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->string('feed_url', 2048);
            $table->char('feed_hash', 64)->unique('press_sources_feed_hash_unique');
            $table->string('site_url', 2048);
            $table->string('status', 8)->default('active');
            $table->string('etag', 255)->nullable();
            $table->string('last_modified', 64)->nullable();
            $table->timestamp('last_fetched_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->string('last_problem', 20)->nullable();
            $table->unsignedTinyInteger('failures')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('press_sources');
    }
};
