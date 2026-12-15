<?php

namespace Tests\Support;

use App\Conference\SubmissionContact;
use App\Enums\Role;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/**
 * R5-13: what the tests of the contact change, the new link and the delete share. The invented conference, submission, final
 * editor and admin of SendsDecisions, a conference team member, and an old private link that works until it is renewed.
 * Time is pinned to 1 December 2028. Invented people and addresses only.
 */
trait ChangesSubmissionContact
{
    use SendsDecisions;

    protected const OLD_TOKEN = 'OldTokenOldTokenOldTokenOldTokenOldTokenOldToken';

    protected User $team;

    protected function setUpContact(): void
    {
        $this->setUpSending();
        $this->team = User::factory()->withRoles(Role::ConferenceTeam)->create(['first_name' => 'Tamsin', 'last_name' => 'Teamwell']);
        $this->submission->forceFill(['token_hash' => hash('sha256', self::OLD_TOKEN)])->save();
    }

    protected function contactUrl(?Submission $submission = null): string
    {
        return $this->base($submission).'/contact';
    }

    protected function linkUrl(?Submission $submission = null): string
    {
        return $this->base($submission).'/link';
    }

    protected function deleteUrl(?Submission $submission = null): string
    {
        return $this->base($submission).'/delete';
    }

    /** The posted values of the contact form as the page sends them (the stored name and address, and the hash), with changes on top. @param  array<string, mixed>  $values @return array<string, mixed> */
    protected function contactBody(array $values = [], ?Submission $submission = null): array
    {
        $row = ($submission ?? $this->submission)->fresh();

        return $values + ['name' => $row->author_name, 'email' => $row->email, 'contact_hash' => SubmissionContact::contactHash($row->author_name, $row->email)];
    }

    /** @param  array<string, mixed>  $values */
    protected function change(array $values = [], ?User $by = null, ?Submission $submission = null): TestResponse
    {
        return $this->actingAs($by ?? $this->team)->put($this->contactUrl($submission), $this->contactBody($values, $submission));
    }

    protected function renew(?User $by = null, ?Submission $submission = null): TestResponse
    {
        return $this->actingAs($by ?? $this->team)->post($this->linkUrl($submission));
    }

    /** The admin with a fresh password check. */
    protected function sure(?User $admin = null): static
    {
        return $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs($admin ?? $this->admin);
    }
}
