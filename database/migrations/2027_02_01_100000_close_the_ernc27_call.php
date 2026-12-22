<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The ERNC27 call ends on 4 January 2027 (R1-64), for servers that already loaded the content: its deadline (23:59 in Raleigh, only
 * where none is set), and a call text without links to the form and the two Word files of the old website.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('conferences')->where('slug', 'ernc27')->whereNull('submission_deadline_at')
            ->update(['submission_deadline_at' => '2027-01-05 04:59:00', 'updated_at' => now()]);

        $page = DB::table('pages')->where('slug', 'ernc27-call-for-abstracts')->first(['id', 'body']);
        if ($page === null || ! is_string($page->body)) {
            return;
        }
        $body = str_replace('[online submission form](https://esportsresearch.net/submission/)', '[online submission form](/conferences/ernc27/submit)', $page->body);
        // A text saved in the admin area has \r\n at its line ends. Only the line with both old files, as it was loaded. A line that somebody has changed stays, and the check of the call text at the cutover finds it.
        $body = preg_replace('~^- \*\*Templates:\*\* \[Abstract template A \(Word\)\]\(https://esportsresearch\.net/wp-content/[^)\s]+\) · \[Panel and workshop proposal form B \(Word\)\]\(https://esportsresearch\.net/wp-content/[^)\s]+\)(?=\r?$)~mu',
            '- **Templates:** if you need template A or B, write to ernc@esportsresearch.net.', $body) ?? $body;
        if ($body !== $page->body) {
            DB::table('pages')->where('id', $page->id)->update(['body' => $body, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Nothing to undo: the old addresses end with the old website.
    }
};
