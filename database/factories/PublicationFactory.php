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
        // Three letters more: the British list has too few family names for a test with hundreds.
        $surname = fake()->lastName().fake()->unique()->lexify('???');

        return [
            'type' => 'article',
            'title' => 'An invented study of '.fake()->words(3, true),
            'authors' => $surname.', '.strtoupper(fake()->randomLetter()).'., & '.fake()->lastName().', '.strtoupper(fake()->randomLetter()).'.',
            'year' => fake()->numberBetween(2015, 2026),
            'venue' => 'Journal of Invented Studies, '.fake()->numberBetween(1, 20).'(1)',
            'doi' => '10.9999/invented.'.fake()->unique()->numberBetween(1000, 999999),
            'language' => 'en',
            'topic' => null,
            'open_access' => fake()->boolean(),
            'summary' => 'An invented summary.',
            'source' => 'manual',
            'added_at' => now()->subDays(fake()->numberBetween(1, 400)),
            'checked_at' => now(),
            'review' => Publication::REVIEWED,
        ];
    }

    /** Found by machine, not checked by a person: public, marked "Not reviewed yet". */
    public function open(): static
    {
        return $this->state(fn () => ['review' => Publication::OPEN]);
    }

    public function unclear(): static
    {
        return $this->state(fn () => ['review' => Publication::UNCLEAR, 'status' => Publication::HIDDEN]);
    }

    public function out(): static
    {
        return $this->state(fn () => ['review' => Publication::OUT, 'status' => Publication::HIDDEN]);
    }

    /** From the literature database: with its id there, and never "new" for readers. */
    public function literature(): static
    {
        return $this->state(fn () => ['source' => 'literature', 'literature_id' => 'test-'.fake()->unique()->numberBetween(1, 999999), 'added_at' => null]);
    }

    public function withoutVenue(): static
    {
        return $this->state(fn () => ['venue' => '']);
    }

    public function hidden(): static
    {
        return $this->state(fn () => ['status' => Publication::HIDDEN]);
    }
}
