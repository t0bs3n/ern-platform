<?php

namespace Database\Factories;

use App\Models\LectureProposal;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Invented proposals for tests. Names and titles are made up, addresses end in @example.test.
 *
 * @extends Factory<LectureProposal>
 */
class LectureProposalFactory extends Factory
{
    protected $model = LectureProposal::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'source' => LectureProposal::SOURCE_FORM,
            'publish_agreed_at' => now(),
            'token_hash' => hash('sha256', Str::random(48)),
            'title' => 'An invented lecture about '.fake()->words(2, true),
            'description' => 'An invented description of a lecture.',
            'level' => 'Master',
            'format' => LectureProposal::FORMATS[0],
            'name' => fake()->firstName().' '.fake()->lastName(),
            'email' => fake()->unique()->userName().'@example.test',
            'step' => 0,
        ];
    }
}
