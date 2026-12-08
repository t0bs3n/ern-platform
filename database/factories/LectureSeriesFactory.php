<?php

namespace Database\Factories;

use App\Models\LectureSeries;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Invented series for tests.
 *
 * @extends Factory<LectureSeries>
 */
class LectureSeriesFactory extends Factory
{
    protected $model = LectureSeries::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'year' => fake()->unique()->numberBetween(2030, 2090),
            'schedule_note' => LectureSeries::DEFAULT_NOTE,
            'timezone' => LectureSeries::DEFAULT_TIMEZONE,
            'status' => LectureSeries::DRAFT,
            'takes_proposals' => false,
        ];
    }

    public function published(): static
    {
        return $this->state(fn () => ['status' => LectureSeries::PUBLISHED, 'published_at' => now()]);
    }
}
