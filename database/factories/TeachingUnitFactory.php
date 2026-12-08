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

    /** A published unit with a teaching package (tests only). */
    public function ready(): static
    {
        return $this->recordingOnly()->state(fn () => ['status' => TeachingUnit::READY]);
    }

    /** A published recording whose unit is still in preparation (tests only). */
    public function recordingOnly(): static
    {
        return $this->state(fn () => [
            'status' => TeachingUnit::RECORDING,
            'permission_recording' => true,
            'recording_minutes' => 40,
            'version_minor' => 0,
            'published_at' => now()->subDay(),
        ]);
    }
}
