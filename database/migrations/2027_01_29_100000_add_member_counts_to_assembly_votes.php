<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** R8-38: for a dissolution vote only, the members present and the members of ERN (all and ordinary) at the moment of closing. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assembly_votes', function (Blueprint $table) {
            $table->unsignedInteger('present_all_count')->nullable()->after('present_count');
            $table->unsignedInteger('present_ordinary_count')->nullable()->after('present_all_count');
            $table->unsignedInteger('members_count')->nullable()->after('present_ordinary_count');
            $table->unsignedInteger('ordinary_members_count')->nullable()->after('members_count');
        });
    }

    public function down(): void
    {
        $columns = array_filter(['present_all_count', 'present_ordinary_count', 'members_count', 'ordinary_members_count'], fn (string $column) => Schema::hasColumn('assembly_votes', $column));
        if ($columns !== []) {
            Schema::table('assembly_votes', function (Blueprint $table) use ($columns) {
                $table->dropColumn(array_values($columns));
            });
        }
    }
};
