<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// R1-19: members brought over from the old member list. `imported_at` is when the import created the account,
// `invited_at` when the invitation e-mail went out. Both are explicitly nullable, so a MariaDB or MySQL with
// explicit_defaults_for_timestamp off does not fill them with the current time.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('imported_at')->nullable()->index();
            $table->timestamp('invited_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['imported_at']);
            $table->dropColumn(['imported_at', 'invited_at']);
        });
    }
};
