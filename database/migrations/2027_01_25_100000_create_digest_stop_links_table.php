<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * R6-07: one row per saved-search e-mail that was sent (docs/DATA_MODEL.md "digest_stop_links"). Only the sha256 of the link's token
     * is stored. `created_at` is the only timestamp (as in `saved_publications`) and has a default, so MySQL and MariaDB need no
     * explicit nullable. The index on it serves the deleting job (R6-09). All index names are given, far under 64 characters.
     */
    public function up(): void
    {
        Schema::create('digest_stop_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('token_hash', 64)->unique('digest_stop_links_token_hash_unique');
            $table->timestamp('created_at')->useCurrent();
            $table->index('created_at', 'digest_stop_links_created_at_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('digest_stop_links');
    }
};
