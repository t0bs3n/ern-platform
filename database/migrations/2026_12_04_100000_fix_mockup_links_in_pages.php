<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Two page texts were loaded with links of the mockup ("#conduct", "#concern"), which lead
 * nowhere on the platform. Where they are still in a page, they now point to the real pages.
 */
return new class extends Migration
{
    private const LINKS = [
        'ernc27-call-for-abstracts' => ['](#conduct)', '](/code-of-conduct)'],
        'code-of-conduct' => ['](#concern)', '](/report-a-concern)'],
    ];

    public function up(): void
    {
        foreach (self::LINKS as $slug => [$from, $to]) {
            $this->replace($slug, $from, $to);
        }
    }

    public function down(): void
    {
        foreach (self::LINKS as $slug => [$from, $to]) {
            $this->replace($slug, $to, $from);
        }
    }

    private function replace(string $slug, string $from, string $to): void
    {
        $page = DB::table('pages')->where('slug', $slug)->first(['id', 'body']);
        if ($page && str_contains($page->body, $from)) {
            DB::table('pages')->where('id', $page->id)->update(['body' => str_replace($from, $to, $page->body), 'updated_at' => now()]);
        }
    }
};
