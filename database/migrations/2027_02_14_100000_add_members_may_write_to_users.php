<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** "Members may write to me" (R1-47). On for every member, so nothing changes until a member switches it off. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('members_may_write')->default(true);
        });
        // An ended account has every switch off (App\Members\AnonymizeMember).
        DB::table('users')->whereNotNull('membership_ended_at')->update(['members_may_write' => false]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('members_may_write');
        });
    }
};
