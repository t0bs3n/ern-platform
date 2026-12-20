<?php

namespace Tests\Support;

use App\Enums\Role;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/**
 * R5-14: accepted submissions with a sent "accept" decision, the conference team and the two addresses of the button. Built on
 * MakesDecisions (invented conference ERNC28, final editor, admin; time pinned to 1 December 2028). Invented people only.
 */
trait MakesAcceptedSubmissions
{
    use MakesDecisions;

    protected User $team;

    protected function setUpAccepted(): void
    {
        $this->setUpDecisions();
        $this->team = User::factory()->withRoles(Role::ConferenceTeam)->create(['first_name' => 'Tamsin', 'last_name' => 'Teamwell']);
    }

    protected function abstractsUrl(string $slug = 'ernc28'): string
    {
        return '/admin/conference/'.$slug.'/submissions/abstracts';
    }

    /** An accepted submission with a sent accept decision. @param  array<string, mixed>  $attributes */
    protected function accepted(array $attributes = [], bool $sent = true, string $result = SubmissionDecision::ACCEPT): Submission
    {
        $row = Submission::factory()->create($attributes + ['conference_id' => $this->conference->id, 'status' => Submission::ACCEPTED]);
        $factory = SubmissionDecision::factory()->result($result)->state(['submission_id' => $row->id, 'decided_by' => $this->editor->id]);
        ($sent ? $factory->sent() : $factory)->create();

        return $row;
    }

    protected function press(?User $by = null, string $slug = 'ernc28'): TestResponse
    {
        return $this->actingAs($by ?? $this->team)->post($this->abstractsUrl($slug));
    }
}
