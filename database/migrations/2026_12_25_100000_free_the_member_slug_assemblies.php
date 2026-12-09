<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * R8-09: the address /members/assemblies belongs to the General Assemblies now, so `assemblies` is a reserved slug.
 * A member whose page slug is `assemblies` gets the first free `assemblies-N` (N from 2). Query builder only.
 * down() does nothing: the old slug cannot come back safely (a new member may have taken it, and it is reserved now).
 */
return new class extends Migration
{
    public function up(): void
    {
        $member = DB::table('users')->where('slug', 'assemblies')->first(['id']);
        if ($member === null) {
            return;
        }

        $n = 2;
        while (DB::table('users')->where('slug', 'assemblies-'.$n)->exists()) {
            $n++;
        }

        DB::table('users')->where('id', $member->id)->update(['slug' => 'assemblies-'.$n]);
    }

    public function down(): void
    {
        // Nothing to undo: see above.
    }
};
