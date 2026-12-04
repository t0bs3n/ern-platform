<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Text fixes from the review of 4 December 2026, for servers that already loaded the texts:
 * US spelling ("panelists"), "e-mail" as everywhere else, and the ERNC26 summary without the
 * heading that the page already prints above it.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->replaceIn('pages', 'ernc27-call-for-abstracts', 'body', 'panellists', 'panelists');
        $this->replaceIn('pages', 'code-of-conduct', 'body', 'or email ernc@', 'or e-mail ernc@');
        $this->replaceIn('conferences', 'ernc26', 'summary', "### Conference Overview\n\n", '', startOnly: true);
    }

    public function down(): void
    {
        // Nothing to undo: the old texts were mistakes.
    }

    private function replaceIn(string $table, string $slug, string $column, string $from, string $to, bool $startOnly = false): void
    {
        $row = DB::table($table)->where('slug', $slug)->first(['id', $column]);
        $text = $row?->{$column};
        if (! is_string($text) || ! str_contains($text, $from) || ($startOnly && ! str_starts_with($text, $from))) {
            return;
        }
        $new = $startOnly ? $to.substr($text, strlen($from)) : str_replace($from, $to, $text);
        DB::table($table)->where('id', $row->id)->update([$column => $new, 'updated_at' => now()]);
    }
};
