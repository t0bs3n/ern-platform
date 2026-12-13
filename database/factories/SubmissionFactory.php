<?php

namespace Database\Factories;

use App\Conference\SubmissionWindow;
use App\Models\Conference;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Invented submissions for tests: submitted by default, with an invented name, an `@example.org` address and an institution
 * that says "(example)". The reference follows the conference's name and a counter.
 *
 * @extends Factory<Submission>
 */
class SubmissionFactory extends Factory
{
    private static int $counter = 0;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $n = ++self::$counter;
        $sections = [];
        foreach (SubmissionWindow::HEADINGS as $heading) {
            $sections[] = ['heading' => $heading, 'text' => 'An invented text for the section '.$heading.' of submission '.$n.'.'];
        }

        return [
            'conference_id' => Conference::factory()->upcoming(),
            'token_hash' => fn () => hash('sha256', Str::random(48)),
            'reference' => fn (array $attributes) => strtoupper((string) Conference::query()->whereKey($attributes['conference_id'])->value('name')).'-'.sprintf('%03d', $n),
            'status' => Submission::SUBMITTED,
            'title' => 'An invented title number '.$n,
            'format' => 'talk',
            'strand' => 'Example strand',
            'author_name' => 'Invented Author'.$n,
            'email' => 'author'.$n.'@example.org',
            'affiliation' => 'Example University (example)',
            'sections' => $sections,
            'reference_list' => 'Author, A. (2020). An invented article. Journal of Invented Studies (example), 1(1), 1-10.',
            'keywords' => 'example, invented, test',
            'registration_promised' => true,
            'coauthors_agreed' => true,
            'submitted_at' => now(),
        ];
    }

    public function draft(): static
    {
        return $this->state(fn () => ['status' => Submission::DRAFT, 'reference' => null, 'submitted_at' => null, 'draft_saved_at' => now(), 'registration_promised' => false, 'coauthors_agreed' => false]);
    }

    /** Submitted while signed in: the link to the account, and its name and address. */
    public function forUser(User $user): static
    {
        return $this->state(fn () => ['user_id' => $user->id, 'author_name' => $user->full_name, 'email' => $user->email]);
    }

    public function status(string $status): static
    {
        return $this->state(fn () => ['status' => $status]);
    }
}
