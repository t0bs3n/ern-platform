<?php

namespace Database\Factories;

use App\Models\Publication;
use App\Models\Researcher;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Invented researchers for tests.
 *
 * @extends Factory<Researcher>
 */
class ResearcherFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        // Three letters more: the British list has too few family names for a test with hundreds.
        $family = fake()->lastName().fake()->unique()->lexify('???');

        return ['name' => fake()->firstName().' '.$family, 'family_name' => $family, 'institution' => 'University of Harbor Lights (example)'];
    }

    public function held(): static
    {
        return $this->state(fn () => ['state' => Researcher::HELD]);
    }

    /** As an objection leaves the row: no institution, no works. */
    public function objected(): static
    {
        return $this->state(fn () => ['state' => Researcher::OBJECTED, 'objected_at' => now(), 'institution' => null]);
    }

    public function withWorks(int $n): static
    {
        return $this->afterCreating(function (Researcher $person) use ($n): void {
            Publication::factory()->count($n)->create()->each(fn (Publication $work) => $work->setPeople([$person->id]));
        });
    }
}
