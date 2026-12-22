<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The ERNC27 call ends at the end of 4 January 2027 anywhere on Earth (UTC-12), and revised abstracts come by e-mail (Tobi,
 * 22 December 2026, R1-68). For servers that already loaded the content: only the value that the platform set itself, and only
 * the two lines of the call text as they were loaded.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('conferences')->where('slug', 'ernc27')->where('submission_deadline_at', '2027-01-05 04:59:00')
            ->update(['submission_deadline_at' => '2027-01-05 11:59:00', 'updated_at' => now()]);

        $page = DB::table('pages')->where('slug', 'ernc27-call-for-abstracts')->first(['id', 'body']);
        if ($page === null || ! is_string($page->body)) {
            return;
        }
        $body = str_replace([
            '| Monday 4 January 2027 | Deadline for presentation and poster abstracts, panel proposals, and workshop proposals |',
            '| Wednesday 31 March 2027 | Revised abstracts due (where revisions were requested) |',
        ], [
            '| Monday 4 January 2027 | Deadline for presentation and poster abstracts, panel proposals, and workshop proposals (end of the day, anywhere on Earth) |',
            '| Wednesday 31 March 2027 | Revised abstracts due (where revisions were requested), by e-mail to ernc@esportsresearch.net |',
        ], $page->body);
        if ($body !== $page->body) {
            DB::table('pages')->where('id', $page->id)->update(['body' => $body, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Nothing to undo: the texts and the time are the right ones.
    }
};
