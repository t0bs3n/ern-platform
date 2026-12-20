<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * R5-14: "an abstract was made from this submission once" (docs/DATA_MODEL.md "submissions"). Set in the same transaction as
     * `conference_abstract_id` and never emptied by the application, so that an abstract an admin deleted (the database then empties
     * the link) is not made again by the button. A time, not personal data. No index: it is only read together with the link.
     */
    public function up(): void
    {
        Schema::table('submissions', function (Blueprint $table) {
            $table->timestamp('abstract_made_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('submissions', function (Blueprint $table) {
            $table->dropColumn('abstract_made_at');
        });
    }
};
