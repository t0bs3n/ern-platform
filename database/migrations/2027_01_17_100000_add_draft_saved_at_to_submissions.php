<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * R5-04: the time of the last save of a draft ("Draft, last saved at ..."). `updated_at` cannot say it: a renewed link
     * (R5-06) changes `updated_at` too. Set when a draft is stored and at every "Save the draft", never by "Submit now". No
     * keeping period counts from it (R5-18 counts from the deadline). Explicitly nullable, so that MySQL and MariaDB with
     * explicit_defaults_for_timestamp off do not make it NOT NULL with a default of now.
     */
    public function up(): void
    {
        Schema::table('submissions', function (Blueprint $table) {
            $table->timestamp('draft_saved_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('submissions', function (Blueprint $table) {
            $table->dropColumn('draft_saved_at');
        });
    }
};
