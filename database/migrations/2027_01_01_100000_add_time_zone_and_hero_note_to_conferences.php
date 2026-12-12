<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * R4-01: the conference's time zone, the name shown with times, and the short line under the title.
     * The status word `draft` needs no column change (status is a plain string). Existing rows get the
     * defaults; the conference team corrects them. The other new columns of release 4 come with their
     * tasks (see docs/DATA_MODEL.md, "Release 4: Conference pages").
     */
    public function up(): void
    {
        Schema::table('conferences', function (Blueprint $table) {
            $table->string('timezone', 64)->default('Europe/Berlin')->after('status');
            $table->string('time_label', 40)->default('Berlin time')->after('timezone');
            $table->string('hero_note', 120)->nullable()->after('time_label');
        });
    }

    public function down(): void
    {
        Schema::table('conferences', function (Blueprint $table) {
            $table->dropColumn(['timezone', 'time_label', 'hero_note']);
        });
    }
};
