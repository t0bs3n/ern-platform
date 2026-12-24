<?php

namespace Database\Factories;

use App\Models\PublicationCandidate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Invented found articles for tests and the local seeder. Every institution and journal carries "(example)".
 *
 * @extends Factory<PublicationCandidate>
 */
class PublicationCandidateFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        $n = fake()->unique()->numberBetween(1000, 999999);

        return [
            'source' => 'crossref',
            'source_id' => 'invented-'.$n,
            'doi' => '10.9998/found.'.$n,
            'type' => 'article',
            'title' => 'An invented study of '.fake()->words(3, true).' in esports',
            'authors' => fake()->unique()->lastName().', A., & '.fake()->lastName().', B.',
            'year' => 2026,
            'venue' => 'Journal of Invented Esports Studies (example), '.fake()->numberBetween(1, 20).'(1)',
            'language' => 'en',
            'open_access' => false,
            'url' => null,
            'abstract' => 'An invented abstract about esports.',
            'status' => PublicationCandidate::NEW,
            'found_at' => now()->subHours(fake()->numberBetween(1, 200)),
        ];
    }

    public function esports(?string $topics = null, bool $esports = true): static
    {
        return $this->state(fn () => ['esports' => $esports, 'suggested_topics' => $topics]);
    }
}
