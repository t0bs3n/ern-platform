<?php

namespace Database\Seeders;

use App\Models\Publication;
use App\Models\Researcher;
use Database\Seeders\Concerns\LocalOnly;
use Illuminate\Database\Seeder;

/**
 * The 40 invented people behind the works of AtlasWorkSeeder (R9-08): 38 shown, one held, one who objected and has no
 * works any more, although the author lines still name them. Local and tests only.
 */
class ResearcherSeeder extends Seeder
{
    use LocalOnly;

    private const INSTITUTIONS = [
        'University of Harbor Lights (example)', 'Quayside Institute of Play (example)', 'Northfen Technical University (example)',
        'Lantern Hill College (example)', null,
    ];

    public function run(): void
    {
        $this->ensureLocal();

        $ids = [];
        foreach (AtlasWorkSeeder::PEOPLE as $n => [$name, $family]) {
            $key = sprintf('seed-p%03d', $n + 1);
            $person = Researcher::where('literature_key', $key)->first() ?? Researcher::createWithUniqueSlug(
                ['name' => $name, 'family_name' => $family, 'institution' => $n === 39 ? null : self::INSTITUTIONS[$n % 5]],
                [
                    'literature_key' => $key,
                    // No real ORCID starts with 9999.
                    'orcid' => $n % 3 === 0 ? sprintf('9999-0000-0000-%04d', $n + 1) : null,
                    'state' => [38 => Researcher::HELD, 39 => Researcher::OBJECTED][$n] ?? Researcher::SHOWN,
                    'objected_at' => $n === 39 ? '2026-12-10 09:00:00' : null,
                ],
            );
            if ($person->state !== Researcher::OBJECTED) {
                $ids[$n] = $person->id;
            }
        }

        for ($i = 0; $i < 60; $i++) {
            $work = Publication::where('literature_id', sprintf('seed-w%03d', $i + 1))->first();
            $work?->setPeople(array_values(array_filter(array_map(fn (int $n) => $ids[$n] ?? null, AtlasWorkSeeder::authorsOf($i)))));
        }
    }
}
