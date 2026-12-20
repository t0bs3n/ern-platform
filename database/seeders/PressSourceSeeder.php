<?php

namespace Database\Seeders;

use App\Models\PressItem;
use App\Models\PressSource;
use Database\Seeders\Concerns\LocalOnly;
use Illuminate\Database\Seeder;

/**
 * Two invented press sources (R6-02) and a few invented headlines in each status (R6-04), so that every state of the list and of the
 * editor's check shows locally. Local and tests only, through
 * DatabaseSeeder. Staging and live get the feeds the board approved, entered by hand (R6-16).
 */
class PressSourceSeeder extends Seeder
{
    use LocalOnly;

    public function run(): void
    {
        $this->ensureLocal();

        foreach ([
            ['Press one (example)', 'https://press-one.example.org/feed', 'https://press-one.example.org', []],
            ['Press two (example)', 'https://press-two.example.org/atom.xml', 'https://www.press-two.example.org', [
                'status' => PressSource::PAUSED,
                'last_success_at' => '2026-12-01 06:00:00',
                'last_fetched_at' => '2026-12-02 06:00:00',
                'last_problem' => 'timeout',
                'failures' => 1,
            ]],
        ] as [$name, $feed, $site, $extra]) {
            $hash = PressSource::hashOf($feed);
            if (PressSource::where('feed_hash', $hash)->exists()) {
                continue;
            }
            (new PressSource)->forceFill($extra + [
                'name' => $name, 'feed_url' => $feed, 'feed_hash' => $hash, 'site_url' => $site,
                'status' => PressSource::ACTIVE, 'created_by' => null,
            ])->save();
        }

        $this->headlines();
    }

    /** Invented headlines of the first source: waiting, shown and left out (one of them recently). All titles say "(example)". */
    private function headlines(): void
    {
        $source = PressSource::where('feed_hash', PressSource::hashOf('https://press-one.example.org/feed'))->first();
        if ($source === null || PressItem::where('press_source_id', $source->id)->exists()) {
            return;
        }
        $now = now();
        foreach ([
            ['Invented team wins the (example) league final', 'Results', 1, PressItem::WAITING, null],
            ['Invented player (example) moves to a new club', 'Transfers', 2, PressItem::WAITING, null],
            ['Invented study on training habits (example)', 'Research', 3, PressItem::SHOWN, $now->copy()->subDay()],
            ['Invented sponsor joins a tournament (example)', 'Business', 4, PressItem::LEFT_OUT, $now->copy()->subDays(2)],
        ] as [$title, $category, $n, $status, $decided]) {
            $url = 'https://press-one.example.org/articles/'.$n;
            (new PressItem)->forceFill([
                'press_source_id' => $source->id,
                'guid_hash' => hash('sha256', 'guid-'.$n),
                'url_hash' => hash('sha256', $url),
                'title' => $title,
                'url' => $url,
                'category' => $category,
                'published_at' => $now->copy()->subDays($n),
                'found_at' => $now->copy()->subDays($n),
                'status' => $status,
                'decided_at' => $decided,
            ])->save();
        }
    }
}
