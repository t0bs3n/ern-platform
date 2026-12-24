<?php

use App\Models\TeachingUnit;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** R3-36: whether the permissions of a proposal were given online or on paper, so that a unit made from it says the same. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lecture_proposals', function (Blueprint $table) {
            $table->string('permissions_source', 8)->nullable()->after('permissions_text_version');
        });

        // A linked unit knows it. Without a unit only the speaker can have given them: the lecture team records paper on units.
        foreach (DB::table('lecture_proposals')->whereNotNull('permissions_at')->pluck('id') as $id) {
            $source = DB::table('teaching_units')->where('lecture_proposal_id', $id)->value('permissions_source');
            DB::table('lecture_proposals')->where('id', $id)->update(['permissions_source' => $source ?? TeachingUnit::SOURCE_ONLINE]);
        }
    }

    public function down(): void
    {
        Schema::table('lecture_proposals', function (Blueprint $table) {
            $table->dropColumn('permissions_source');
        });
    }
};
