<?php

namespace Database\Seeders;

use App\Models\Conference;
use App\Models\ConferenceSponsor;
use Database\Seeders\Concerns\LocalOnly;
use Illuminate\Database\Seeder;

/**
 * Four invented sponsors for ERNC27 (R4-18), every name ends in "(example)" and every link points to example.org.
 * No logo files: a file written by a seeder would stay on the disk after `migrate:fresh`. Called by DatabaseSeeder only.
 * Seeding twice adds nothing: a name that exists is skipped.
 */
class ConferenceSponsorSeeder extends Seeder
{
    use LocalOnly;

    public function run(): void
    {
        $this->ensureLocal();

        $conference = Conference::where('slug', 'ernc27')->first();
        if ($conference === null) {
            return;
        }

        $rows = [
            ['Example University (example)', 'host', 'https://example.org/university', '2026-10-01', true, 0],
            ['Example Games Studio (example)', 'main', 'https://example.org/studio', '2026-10-15', true, 0],
            ['Example Arena Systems (example)', 'sponsor', 'https://example.org/arena', '2026-11-02', true, 0],
            ['Example Stream Network (example)', 'sponsor', 'https://example.org/stream', null, false, 1],
        ];

        foreach ($rows as [$name, $level, $link, $agreed, $shown, $position]) {
            if ($conference->sponsors()->where('name', $name)->exists()) {
                continue;
            }
            $sponsor = new ConferenceSponsor(['name' => $name, 'level' => $level, 'link' => $link, 'agreed_on' => $agreed, 'position' => $position]);
            $sponsor->conference_id = $conference->id;
            $sponsor->forceFill(['shown' => $shown])->save();
        }
    }
}
