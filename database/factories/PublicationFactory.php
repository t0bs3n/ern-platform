<?php

namespace Database\Factories;

use App\Models\Publication;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Invented publications for tests.
 *
 * @extends Factory<Publication>
 */
class PublicationFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        $surname = fake()->unique()->lastName();

        return [
            'type' => 'article',
            'title' => 'An invented study of '.fake()->words(3, true),
            'authors' => $surname.', '.strtoupper(fake()->randomLetter()).'., & '.fake()->lastName().', '.strtoupper(fake()->randomLetter()).'.',
            'year' => fake()->numberBetween(2015, 2026),
            'venue' => 'Journal of Invented Studies, '.fake()->numberBetween(1, 20).'(1)',
            'doi' => '10.9999/invented.'.fake()->unique()->numberBetween(1000, 999999),
            'language' => 'en',
            'topic' => fake()->randomElement(Publication::TOPICS),
            'open_access' => fake()->boolean(),
            'summary' => 'An invented summary.',
            'source' => 'manual',
            'added_at' => now()->subDays(fake()->numberBetween(1, 400)),
            'checked_at' => now(),
        ];
    }

    public function hidden(): static
    {
        return $this->state(fn () => ['status' => Publication::HIDDEN]);
    }
}
