<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The profile photo (R8-17): the path of the file on the private disk, when it was set, and the member's own switch
 * "Show my photo on About Us" (used from R8-18). The time column is explicitly nullable (a MySQL or MariaDB server with
 * explicit_defaults_for_timestamp off would otherwise fill it). No index: the table holds about 700 rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('photo_path', 255)->nullable();
            $table->timestamp('photo_updated_at')->nullable();
            $table->boolean('show_photo_on_about')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['photo_path', 'photo_updated_at', 'show_photo_on_about']);
        });
    }
};
