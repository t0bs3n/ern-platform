<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** R9-03: which work cites or resembles which, by their ids in the literature database. Filled by the import (R9-10). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_links', function (Blueprint $table) {
            $table->string('from_id', 32);
            $table->string('to_id', 32);
            $table->string('kind', 8);
            $table->primary(['from_id', 'to_id', 'kind']);
            $table->index(['to_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_links');
    }
};
