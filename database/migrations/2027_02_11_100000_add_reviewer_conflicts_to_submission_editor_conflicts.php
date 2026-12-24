<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * R5-45: a conflict of interest declared by handing back a review counts for every role of the person. Until now only the review row
 * said so. No row is removed on the way back: the rows are true, and the version before reads them in the same way.
 */
return new class extends Migration
{
    public function up(): void
    {
        $rows = DB::table('submission_reviews')->where('status', 'conflict')->get(['submission_id', 'reviewer_id']);
        foreach ($rows as $row) {
            if (DB::table('users')->where('id', $row->reviewer_id)->whereNull('membership_ended_at')->exists()) {
                DB::table('submission_editor_conflicts')->insertOrIgnore(['submission_id' => $row->submission_id, 'user_id' => $row->reviewer_id]);
            }
        }
    }

    public function down(): void {}
};
