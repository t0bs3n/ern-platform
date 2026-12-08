<?php

namespace Database\Factories;

use App\Models\TeachingUnit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Invented teaching units for tests. Speaker lines end in "(example)". Titles are never from the mockup.
 *
 * @extends Factory<TeachingUnit>
 */
class TeachingUnitFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'title' => 'An invented lecture about '.fake()->unique()->words(3, true),
            'speaker_line' => fake()->firstName().' '.fake()->lastName().', '.fake()->city().' University (example)',
            'topic' => fake()->randomElement(['Research methods', 'Community and culture', 'Governance and integrity']),
            'level' => fake()->randomElement(TeachingUnit::LEVELS),
            'prerequisites' => 'None',
        ];
    }
}
