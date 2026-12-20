<?php

namespace Database\Seeders;

use App\Models\PressSource;
use Database\Seeders\Concerns\LocalOnly;
use Illuminate\Database\Seeder;

/**
 * Two invented press sources (R6-02), so that every state of the list shows locally. Local and tests only, through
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
    }
}
