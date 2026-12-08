<?php

namespace Database\Factories;

use App\Models\LectureProposal;
use App\Models\ProposalFeedback;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Invented feedback for tests.
 *
 * @extends Factory<ProposalFeedback>
 */
class ProposalFeedbackFactory extends Factory
{
    protected $model = ProposalFeedback::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'lecture_proposal_id' => LectureProposal::factory(),
            'body' => 'Invented feedback from the lecture team.',
        ];
    }
}
