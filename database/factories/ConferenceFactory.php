<?php

namespace Database\Factories;

use App\Models\Conference;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Invented conferences for tests: short names such as EXCONF3, never a real conference.
 *
 * @extends Factory<Conference>
 */
class ConferenceFactory extends Factory
{
    private static int $counter = 0;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $n = ++self::$counter;

        return [
            'slug' => 'exconf'.$n,
            'name' => 'EXCONF'.$n,
            'theme' => 'An invented conference theme',
            'place' => 'Example City',
            'mode' => 'In person',
            'start_date' => '2026-05-12',
            'end_date' => '2026-05-14',
            'status' => Conference::PAST,
            'timezone' => 'Europe/Berlin',
            'time_label' => 'Berlin time',
        ];
    }

    public function upcoming(): static
    {
        return $this->state(fn () => ['status' => Conference::UPCOMING, 'start_date' => now()->addMonths(6)->toDateString(), 'end_date' => now()->addMonths(6)->addDays(2)->toDateString()]);
    }

    public function draft(): static
    {
        return $this->state(fn () => ['status' => Conference::DRAFT]);
    }
}
