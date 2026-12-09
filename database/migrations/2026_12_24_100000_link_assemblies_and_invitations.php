<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The invitation of a General Assembly (R8-08, docs/DATA_MODEL.md). The two keys point at each other:
 * `member_mailings.assembly_id` (unique: a second invitation of the same assembly is impossible in the database too;
 * several empty values stay allowed) and `assemblies.invitation_mailing_id`. `member_mailing_failures.reason` tells
 * why a member is on the list of an invitation: `unusable` (the address could not be used, the R8-06 meaning) or
 * `by_post` (the member was left out because of the post switch at the moment their turn came).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('member_mailings', function (Blueprint $table) {
            $table->foreignId('assembly_id')->nullable()->unique()->after('kind')->constrained('assemblies')->nullOnDelete();
        });

        Schema::table('assemblies', function (Blueprint $table) {
            $table->foreignId('invitation_mailing_id')->nullable()->constrained('member_mailings')->nullOnDelete();
        });

        Schema::table('member_mailing_failures', function (Blueprint $table) {
            $table->string('reason', 8)->default('unusable');
        });
    }

    public function down(): void
    {
        Schema::table('member_mailing_failures', function (Blueprint $table) {
            $table->dropColumn('reason');
        });

        // Foreign keys first, then the columns (MySQL and MariaDB refuse to drop a column that a key uses).
        Schema::table('assemblies', function (Blueprint $table) {
            $table->dropForeign(['invitation_mailing_id']);
        });
        Schema::table('assemblies', function (Blueprint $table) {
            $table->dropColumn('invitation_mailing_id');
        });

        Schema::table('member_mailings', function (Blueprint $table) {
            $table->dropForeign(['assembly_id']);
        });
        Schema::table('member_mailings', function (Blueprint $table) {
            $table->dropUnique(['assembly_id']);
        });
        Schema::table('member_mailings', function (Blueprint $table) {
            $table->dropColumn('assembly_id');
        });
    }
};
