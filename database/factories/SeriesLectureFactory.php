<?php

namespace Database\Factories;

use App\Models\LectureSeries;
use App\Models\SeriesLecture;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Invented lectures for tests. Topics are made up, speakers end in "(example)".
 *
 * @extends Factory<SeriesLecture>
 */
class SeriesLectureFactory extends Factory
{
    protected $model = SeriesLecture::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'lecture_series_id' => LectureSeries::factory(),
            'number' => fake()->unique()->numberBetween(1, 20),
            'starts_at' => '2030-09-11 14:00:00',
            'minutes' => 45,
            'topic' => 'An invented topic about '.fake()->words(2, true),
        ];
    }

    /** A lecture with a public speaker line (tests only). */
    public function withPublicSpeaker(): static
    {
        return $this->state(fn () => [
            'public_title' => 'An invented public title',
            'public_speaker' => fake()->firstName().' '.fake()->lastName().', '.fake()->city().' University (example)',
            'public_description' => 'An invented description.',
            'public_level' => 'Master',
        ]);
    }
}
