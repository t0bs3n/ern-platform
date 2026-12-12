<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * R4-02: the handoff to the host's registration page. Nothing about a registration is stored on the
     * platform: only the host's name, the button text, the host's address, the opening day and a few facts.
     * Without `registration_host` there is no Registration tab. Existing rows stay empty.
     */
    public function up(): void
    {
        Schema::table('conferences', function (Blueprint $table) {
            $table->string('registration_host', 120)->nullable()->after('hero_note');
            $table->string('registration_button', 60)->nullable()->after('registration_host');
            $table->string('registration_url', 500)->nullable()->after('registration_button');
            $table->date('registration_opens_on')->nullable()->after('registration_url');
            $table->json('registration_facts')->nullable()->after('registration_opens_on');
        });
    }

    public function down(): void
    {
        Schema::table('conferences', function (Blueprint $table) {
            $table->dropColumn(['registration_host', 'registration_button', 'registration_url', 'registration_opens_on', 'registration_facts']);
        });
    }
};
