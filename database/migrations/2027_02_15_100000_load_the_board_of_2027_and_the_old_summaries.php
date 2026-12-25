<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The board elected on 16 December 2026 and the full summaries of ERNC21, 22, 24 and 25 (R1-89), for servers that already loaded
 * the content. Only where the text or the list is still exactly the one that was loaded: what somebody has changed stays.
 * It reads files of database/seeders/content (conferences.json, team.json, about-former-board.md): they keep their names and their
 * shape, because the restore of an older backup runs this change again.
 */
return new class extends Migration
{
    /** The sha256 of the short summaries as they were loaded. */
    private const SUMMARIES = [
        'ernc21' => '7a8459a8aa5bd0c1408b27d5bb64e6229466e178f4727671c26674c583fc7f3b',
        'ernc22' => '12022b8af651ea3526413aea93e8cfc47363718e1b6919ad9994406297d47a8c',
        'ernc24' => 'd764277346f1714ba64eec6012216edb91d1a29fb16e1f5c9f7319bdbf373ab1',
        'ernc25' => '8c2ca7c74b3e08baf28f609660d6e758aaee3285f16ab2aa35cd2dfc8ea86f50',
    ];

    /** The sha256 of the board of 2026 as it was loaded: a line "name|affiliation|role" for each person, in order. */
    private const BOARD = '05b9f560d76abd693969297f4e1596f5fc289bc88d2a3a018dcec6932801c456';

    private const FORMER = 'Usva Friman, Martin Maties, Craig McNulty, Stephanie Orme, Maria Ruotsalainen, Maria Törhönen';

    public function up(): void
    {
        $this->summaries();
        $this->board();
        $this->committee();
    }

    private function summaries(): void
    {
        foreach ($this->json('conferences.json') as $new) {
            $row = DB::table('conferences')->where('slug', $new['slug'])->first(['id', 'summary']);
            if ($row !== null && hash('sha256', (string) $row->summary) === (self::SUMMARIES[$new['slug']] ?? null)) {
                DB::table('conferences')->where('id', $row->id)
                    ->update(['summary' => $new['summary'], 'facts' => null, 'old_summary_url' => null, 'updated_at' => now()]);
            }
        }

        // On one line the name of the chair ran into the university.
        $row = DB::table('conferences')->where('slug', 'ernc26')->first(['id', 'summary']);
        $summary = str_replace("**Tsubasa Shinohara**\nUniversity", '**Tsubasa Shinohara**, University', (string) $row?->summary);
        if ($row !== null && $summary !== (string) $row->summary) {
            DB::table('conferences')->where('id', $row->id)->update(['summary' => $summary, 'updated_at' => now()]);
        }
    }

    private function board(): void
    {
        $rows = DB::table('team_members')->where('group', 'board')->orderBy('position')->orderBy('id')->get();
        $lines = $rows->map(fn (object $row) => $row->name.'|'.$row->affiliation.'|'.$row->role_title)->implode("\n");
        // An entry with a member account or a term is somebody's work.
        $touched = $rows->contains(fn (object $row) => $row->user_id !== null || $row->term_from !== null || $row->term_until !== null);
        $page = DB::table('pages')->where('slug', 'about-former-board')->first(['id', 'body']);
        // Both or none: with a changed text about the former board, the four who stepped down would stand nowhere.
        if ($touched || hash('sha256', $lines) !== self::BOARD || $page === null || trim((string) $page->body) !== self::FORMER) {
            return;
        }

        DB::transaction(function () use ($rows, $page): void {
            DB::table('team_members')->whereIn('id', $rows->pluck('id'))->delete();
            foreach ($this->json('team.json')['board'] as $position => [$name, $affiliation, $role]) {
                DB::table('team_members')->insert([
                    'group' => 'board', 'name' => $name, 'affiliation' => $affiliation, 'role_title' => $role,
                    'position' => ($position + 1) * 10, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            DB::table('pages')->where('id', $page->id)
                ->update(['body' => file_get_contents(database_path('seeders/content/about-former-board.md')), 'updated_at' => now()]);
        });
    }

    /** Three members of the Scientific Committee of ERNC27 stay in it and are no longer on the board. */
    private function committee(): void
    {
        $page = DB::table('pages')->where('slug', 'ernc27-call-for-abstracts')->first(['id', 'body']);
        $body = str_replace(
            'Nicolas Besombes, Tom Brock, Amanda C. Cote, Joanne Donoghue, Seth E. Jenny, Yaewon Jin, Brian McCauley, and Tobias M. Scholz (ERN Board); Oliver Leis (ERN);',
            'Amanda C. Cote, Seth E. Jenny, Yaewon Jin, Brian McCauley, and Tobias M. Scholz (ERN Board); Nicolas Besombes, Tom Brock, Joanne Donoghue, and Oliver Leis (ERN);',
            (string) $page?->body,
        );
        if ($page !== null && $body !== (string) $page->body) {
            DB::table('pages')->where('id', $page->id)->update(['body' => $body, 'updated_at' => now()]);
        }
    }

    /** @return array<int|string, mixed> */
    private function json(string $file): array
    {
        return json_decode((string) file_get_contents(database_path('seeders/content/'.$file)), true, flags: JSON_THROW_ON_ERROR);
    }

    public function down(): void
    {
        // Nothing to undo: the board of 2026 is out of office, and the short summaries are the beginning of the full ones.
    }
};
