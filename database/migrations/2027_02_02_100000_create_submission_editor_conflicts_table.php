<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who declared a conflict of interest as the final editor (R5-43). The mark `submissions.editor_conflict` says only that somebody
 * did. This table keeps the person, so that they stay out of the decision after they give the role away.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('submission_editor_conflicts', function (Blueprint $table) {
            $table->foreignId('submission_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained();
            $table->primary(['submission_id', 'user_id']);
        });

        // Conflicts declared before this table: the content log names who declared the one that is still set.
        foreach (DB::table('submissions')->where('editor_conflict', true)->pluck('id') as $id) {
            $person = DB::table('content_log')->where('kind', 'submission')->where('action', 'editor_conflict')->where('item_id', $id)
                ->orderByDesc('id')->value('actor_id');
            if ($person !== null && DB::table('users')->where('id', $person)->whereNull('membership_ended_at')->exists()) {
                DB::table('submission_editor_conflicts')->insert(['submission_id' => $id, 'user_id' => $person]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('submission_editor_conflicts');
    }
};
