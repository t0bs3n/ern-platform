<?php

namespace Database\Factories;

use App\Models\Conference;
use App\Models\ConferenceAbstract;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Invented abstracts for tests. Institutions end in "(example)"; titles and names are never from a real book.
 *
 * @extends Factory<ConferenceAbstract>
 */
class ConferenceAbstractFactory extends Factory
{
    public const HEADINGS = ['Introduction', 'Purpose', 'Methods', 'Results', 'Practical Implications', 'Conclusion'];

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $authors = [];
        foreach (range(1, fake()->numberBetween(2, 3)) as $ignored) {
            $authors[] = fake()->firstName().' '.fake()->lastName();
        }
        $byline = implode(', ', array_slice($authors, 0, -1)).' and '.end($authors).', '.fake()->city().' University (example)';

        return [
            'conference_id' => Conference::factory(),
            'title' => 'An invented abstract about '.fake()->unique()->words(3, true),
            'byline' => $byline,
            'authors' => $authors,
            'sections' => array_map(fn (string $heading) => ['heading' => $heading, 'text' => 'An invented sentence for the section '.strtolower($heading).'.'], self::HEADINGS),
            'keywords' => ['invented', 'example'],
            'references' => ['An Invented Author (2020). An invented article. Journal of Invented Studies (example).', 'Another Invented Author (2021). Another invented article. Journal of Invented Studies (example).'],
            'format' => 'talk',
            'status' => ConferenceAbstract::DRAFT,
        ];
    }

    public function published(): static
    {
        return $this->state(fn () => ['status' => ConferenceAbstract::PUBLISHED]);
    }

    public function hidden(): static
    {
        return $this->state(fn () => ['status' => ConferenceAbstract::HIDDEN]);
    }

    /** A recording with an invented 11-character id (tests only; no seeder uses it). */
    public function withRecording(): static
    {
        return $this->state(fn () => ['recording_provider' => 'youtube', 'recording_id' => 'abcdefghijk', 'recording_minutes' => 20]);
    }

    public function agreed(): static
    {
        return $this->state(fn () => ['recording_agreed' => true, 'recording_agreed_source' => 'writing', 'recording_agreed_on' => now()->subDay()->toDateString()]);
    }

    public function withTranscript(): static
    {
        return $this->state(fn () => ['transcript' => "0:00 An invented first line.\n0:20 An invented second line."]);
    }
}
