<?php

namespace Database\Seeders;

use App\Models\Publication;
use App\Models\PublicationCandidate;
use Database\Seeders\Concerns\LocalOnly;
use Illuminate\Database\Seeder;

/** Four invented found articles for the queue (R2-17). Local and tests only. */
class PublicationCandidateSeeder extends Seeder
{
    use LocalOnly;

    public function run(): void
    {
        $this->ensureLocal();

        $rows = [
            ['title' => 'Stress and recovery among invented esports players', 'esports' => true, 'suggested_topic' => 'Psychology', 'classifier_note' => null],
            ['title' => 'Prize money rules in an invented tournament circuit', 'esports' => true, 'suggested_topics' => 'law-and-regulation;business-and-economics', 'classifier_note' => null],
            ['title' => 'An invented study that only mentions esports once', 'esports' => null, 'suggested_topic' => null, 'classifier_note' => null],
            ['title' => 'Invented chess clubs and their members', 'esports' => false, 'suggested_topic' => null, 'classifier_note' => 'About chess, not esports.'],
        ];

        foreach ($rows as $i => $row) {
            $doi = '10.9998/seed.'.($i + 1);
            if (PublicationCandidate::where('doi', $doi)->exists() || Publication::where('doi', $doi)->exists()) {
                continue;
            }
            PublicationCandidate::factory()->create($row + [
                'source_id' => 'seed-'.($i + 1), 'doi' => $doi, 'authors' => 'Sample'.($i + 1).', A., & Example, B.',
                'venue' => 'Journal of Invented Esports Studies (example), '.($i + 3).'(2)',
                'abstract' => 'An invented abstract for the queue (example).',
                'found_at' => now()->subDays(4 - $i),
            ]);
        }
    }
}
