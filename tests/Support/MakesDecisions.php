<?php

namespace Tests\Support;

use App\Enums\Role;
use App\Models\Conference;
use App\Models\Submission;
use App\Models\SubmissionReview;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;

/** R5-10: an invented conference, one submitted submission, the final editor and an admin, and the four addresses. Time is pinned. */
trait MakesDecisions
{
    protected Conference $conference;

    protected Submission $submission;

    protected User $editor;

    protected User $admin;

    protected function setUpDecisions(bool $fakeMail = true): void
    {
        $this->travelTo('2028-12-01 12:00:00');
        if ($fakeMail) {
            Mail::fake();
        }
        $this->conference = Conference::factory()->upcoming()->create([
            'slug' => 'ernc28', 'name' => 'ERNC28', 'submissions_on_platform' => true, 'revisions_due_on' => '2029-01-15',
        ]);
        $this->submission = Submission::factory()->create([
            'conference_id' => $this->conference->id, 'title' => 'Zebrafish Title <script>alert(1)</script>', 'author_name' => 'Gwendolyn Marsh-Quill',
            'email' => 'gwendolyn.secret@example.org',
        ]);
        $this->editor = User::factory()->withRoles(Role::FinalEditor)->create(['first_name' => 'Edda', 'last_name' => 'Editorial']);
        $this->admin = User::factory()->withRoles(Role::Admin)->create();
    }

    protected function base(?Submission $submission = null, string $slug = 'ernc28'): string
    {
        return '/admin/conference/'.$slug.'/submissions/'.($submission ?? $this->submission)->id;
    }

    /** A finished review of the submission by a new reviewer. */
    protected function finished(?Submission $submission = null, string $recommendation = 'accept', string $comments = 'An invented comment.'): SubmissionReview
    {
        return SubmissionReview::factory()->done($recommendation)->create([
            'submission_id' => ($submission ?? $this->submission)->id,
            'reviewer_id' => User::factory()->withRoles(Role::Reviewer)->create()->id,
            'comments' => $comments,
        ]);
    }

    protected function openReview(?Submission $submission = null): SubmissionReview
    {
        return SubmissionReview::factory()->create([
            'submission_id' => ($submission ?? $this->submission)->id,
            'reviewer_id' => User::factory()->withRoles(Role::Reviewer)->create()->id,
        ]);
    }

    /** @param  array<string, mixed>  $data */
    protected function save(?User $by = null, array $data = [], ?Submission $submission = null): TestResponse
    {
        return $this->actingAs($by ?? $this->editor)->put($this->base($submission).'/decision', $data + ['do' => 'save', 'result' => 'accept', 'feedback' => 'A kind invented note.']);
    }

    protected function page(?User $by = null, ?Submission $submission = null): string
    {
        return $this->actingAs($by ?? $this->editor)->get($this->base($submission))->assertOk()->getContent();
    }
}
