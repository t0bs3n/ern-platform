<?php

namespace Tests\Support;

use App\Models\Submission;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/**
 * R5-16: helpers for the member's page of a submission (`/submissions/mine/{id}`). Builds on MakesRevisions (the conference EXNEXT, the
 * clock at 1 April 2027, 16:00 UTC, revisions due 15 April, submissions deadline 9 March: so drafts are closed unless a test goes back).
 * Everything is invented.
 */
trait MakesMemberSubmissions
{
    use MakesRevisions;

    protected function member(array $override = []): User
    {
        return User::factory()->create($override + ['first_name' => 'Mira', 'last_name' => 'Member'.(++$this->made)]);
    }

    /** The open time of the drafts: before the deadline (9 March 2027, 23:59 New York). */
    protected function beforeDeadline(): void
    {
        $this->travelTo('2027-03-01 12:00:00');
    }

    /** A post to the member page. */
    protected function postMine(User $as, Submission $row, array $data, string $do): TestResponse
    {
        return $this->actingAs($as)->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.(++$this->made % 250 + 1)])
            ->post('/submissions/mine/'.$row->id, ['do' => $do] + $data);
    }

    /** @return array<string, mixed> */
    protected function draftFields(array $override = []): array
    {
        $data = $this->valid($override);
        unset($data['sub_email'], $data['sub_name']);

        return $data;
    }
}
