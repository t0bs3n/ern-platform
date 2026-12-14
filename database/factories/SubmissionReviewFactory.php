<?php

namespace Database\Factories;

use App\Models\Submission;
use App\Models\SubmissionReview;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Invented reviews for tests: open by default, assigned now. The comments are invented sentences.
 *
 * @extends Factory<SubmissionReview>
 */
class SubmissionReviewFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'submission_id' => Submission::factory(),
            'reviewer_id' => User::factory(),
            'assigned_by' => null,
            'status' => SubmissionReview::OPEN,
            'assigned_at' => now(),
        ];
    }

    public function open(): static
    {
        return $this->state(fn () => ['status' => SubmissionReview::OPEN, 'recommendation' => null, 'comments' => null, 'completed_at' => null]);
    }

    public function done(string $recommendation = 'accept'): static
    {
        return $this->state(fn () => [
            'status' => SubmissionReview::DONE,
            'recommendation' => $recommendation,
            'comments' => 'An invented comment about the abstract.',
            'completed_at' => now(),
        ]);
    }

    public function conflict(): static
    {
        return $this->state(fn () => ['status' => SubmissionReview::CONFLICT, 'recommendation' => null, 'comments' => null, 'completed_at' => null]);
    }
}
