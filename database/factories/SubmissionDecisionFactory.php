<?php

namespace Database\Factories;

use App\Models\Submission;
use App\Models\SubmissionDecision;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Invented decisions for tests: round 1, acceptance, saved now and not sent. The feedback is an invented sentence.
 *
 * @extends Factory<SubmissionDecision>
 */
class SubmissionDecisionFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'submission_id' => Submission::factory(),
            'round' => 1,
            'result' => SubmissionDecision::ACCEPT,
            'feedback' => 'An invented note from the editor.',
            'decided_by' => null,
            'saved_at' => now(),
        ];
    }

    public function result(string $result, int $round = 1): static
    {
        return $this->state(fn () => ['result' => $result, 'round' => $round]);
    }

    public function sent(): static
    {
        return $this->state(fn () => ['sent_at' => now()]);
    }
}
