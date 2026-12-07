<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Who changed what in the Content and Conference tabs (R1-38, docs/DATA_MODEL.md). Ids and words only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_log', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 20);
            // No foreign key: the item may be deleted, the line stays.
            $table->unsignedBigInteger('item_id');
            $table->string('action', 20);
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_log');
    }
};
