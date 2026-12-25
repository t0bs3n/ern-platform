<?php

namespace Tests\Feature\Admin;

use App\Conference\SubmissionConflicts;
use App\Enums\Role;
use App\Models\Conference;
use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R5-07: who opens the submissions of a conference, and the own-submission rule for every role that passes the gate. */
class ConferenceSubmissionAccessTest extends TestCase
{
    use RefreshDatabase;

    private Conference $conference;

    private Submission $submission;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2028-12-01 12:00:00');
        $this->conference = Conference::factory()->upcoming()->create(['slug' => 'ernc28', 'name' => 'ERNC28', 'submissions_on_platform' => true]);
        $this->submission = Submission::factory()->create(['conference_id' => $this->conference->id]);
    }

    /** @return array<string, array{string}> */
    public static function addresses(): array
    {
        return ['the list' => ['/admin/conference/ernc28/submissions'], 'a page' => ['/admin/conference/ernc28/submissions/{s}']];
    }

    private function address(string $address): string
    {
        return str_replace('{s}', (string) $this->submission->id, $address);
    }

    /** @return array<string, array{Role}> */
    public static function passingRoles(): array
    {
        return ['conference team' => [Role::ConferenceTeam], 'final editor' => [Role::FinalEditor], 'admin' => [Role::Admin]];
    }

    #[DataProvider('addresses')]
    public function test_the_conference_team_the_final_editor_and_an_admin_pass(string $address): void
    {
        foreach (self::passingRoles() as [$role]) {
            $this->actingAs(User::factory()->withRoles($role)->create())->get($this->address($address))->assertOk();
        }
    }

    #[DataProvider('addresses')]
    public function test_a_guest_is_sent_to_sign_in(string $address): void
    {
        $this->get($this->address($address))->assertRedirect('/members/sign-in');
    }

    #[DataProvider('addresses')]
    public function test_other_roles_get_403(string $address): void
    {
        $others = [
            User::factory()->create(),
            User::factory()->withRoles(Role::Editor)->create(),
            User::factory()->withRoles(Role::LectureTeam)->create(),
            User::factory()->withRoles(Role::DatabaseLead)->create(),
            User::factory()->withRoles(Role::Reviewer)->create(),
            User::factory()->withRoles(Role::Reviewer, Role::Editor)->create(),
        ];
        foreach ($others as $user) {
            $this->actingAs($user)->get($this->address($address))->assertForbidden();
        }
    }

    #[DataProvider('addresses')]
    public function test_an_unapproved_conference_team_member_gets_403(string $address): void
    {
        $user = User::factory()->unapproved()->withRoles(Role::ConferenceTeam)->create();
        $this->actingAs($user)->get($this->address($address))->assertForbidden();
    }

    #[DataProvider('passingRoles')]
    public function test_own_submission_by_account_answers_403_for_team_final_editor_and_admin(Role $role): void
    {
        $user = User::factory()->withRoles($role)->create();
        $own = Submission::factory()->forUser($user)->create(['conference_id' => $this->conference->id]);

        $this->actingAs($user)->get('/admin/conference/ernc28/submissions/'.$own->id)->assertForbidden();
    }

    #[DataProvider('passingRoles')]
    public function test_own_submission_by_address_in_any_case_answers_403_for_team_final_editor_and_admin(Role $role): void
    {
        $user = User::factory()->withRoles($role)->create(['email' => 'Team.Person@Example.org']);
        // The address is stored in lower case and spaces are trimmed by the model; the account's address may have capitals.
        $own = Submission::factory()->create(['conference_id' => $this->conference->id, 'email' => ' team.PERSON@example.ORG ']);

        $this->actingAs($user)->get('/admin/conference/ernc28/submissions/'.$own->id)->assertForbidden();
    }

    public function test_a_mixed_case_address_set_directly_in_the_database_answers_403(): void
    {
        $user = User::factory()->withRoles(Role::ConferenceTeam)->create(['email' => 'mixed.case@example.org']);
        $own = Submission::factory()->create(['conference_id' => $this->conference->id]);
        // Written past the model, as an old row or an import could be.
        DB::table('submissions')->where('id', $own->id)->update(['email' => ' Mixed.CASE@Example.org ']);

        $this->actingAs($user)->get('/admin/conference/ernc28/submissions/'.$own->id)->assertForbidden();
    }

    #[DataProvider('passingRoles')]
    public function test_someone_elses_submission_opens_for_the_same_roles(Role $role): void
    {
        $user = User::factory()->withRoles($role)->create();
        Submission::factory()->forUser($user)->create(['conference_id' => $this->conference->id]);

        $this->actingAs($user)->get('/admin/conference/ernc28/submissions/'.$this->submission->id)->assertOk();
    }

    public function test_a_submission_of_another_conference_answers_404(): void
    {
        $other = Submission::factory()->create();
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();

        $this->actingAs($team)->get('/admin/conference/ernc28/submissions/'.$other->id)->assertNotFound();
    }

    public function test_a_draft_answers_404_and_an_own_draft_403(): void
    {
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();
        $draft = Submission::factory()->draft()->create(['conference_id' => $this->conference->id]);
        $ownDraft = Submission::factory()->draft()->forUser($team)->create(['conference_id' => $this->conference->id]);

        $this->actingAs($team)->get('/admin/conference/ernc28/submissions/'.$draft->id)->assertNotFound();
        $this->actingAs($team)->get('/admin/conference/ernc28/submissions/'.$ownDraft->id)->assertForbidden();
    }

    public function test_an_id_that_is_not_a_number_and_an_unknown_id_and_an_unknown_conference_answer_404(): void
    {
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();

        $this->actingAs($team)->get('/admin/conference/ernc28/submissions/abc')->assertNotFound();
        $this->actingAs($team)->get('/admin/conference/ernc28/submissions/999999')->assertNotFound();
        $this->actingAs($team)->get('/admin/conference/nope/submissions')->assertNotFound();
        $this->actingAs($team)->get('/admin/conference/nope/submissions/'.$this->submission->id)->assertNotFound();
    }

    public function test_a_get_writes_no_log_line_and_changes_nothing(): void
    {
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();
        $before = json_encode([Submission::orderBy('id')->get()->makeVisible(['email', 'token_hash'])->toArray(), ContentLog::count()]);

        $this->actingAs($team)->get('/admin/conference/ernc28/submissions')->assertOk();
        $this->actingAs($team)->get('/admin/conference/ernc28/submissions/'.$this->submission->id)->assertOk();

        $this->assertSame($before, json_encode([Submission::orderBy('id')->get()->makeVisible(['email', 'token_hash'])->toArray(), ContentLog::count()]));
    }

    /** R1-83: MariaDB takes "ü" for "u". On SQLite this passes also without the exact comparison; the run on MariaDB proves it. */
    public function test_an_address_that_differs_in_one_accent_is_another_person(): void
    {
        $other = Submission::factory()->create(['conference_id' => $this->submission->conference_id, 'user_id' => null, 'email' => 'jörg@example.test']);
        $own = Submission::factory()->create(['conference_id' => $this->submission->conference_id, 'user_id' => null, 'email' => 'jorg@example.test']);
        $person = User::factory()->withRoles(Role::ConferenceTeam)->create(['email' => 'jorg@example.test']);

        $this->assertSame([$own->id], SubmissionConflicts::ownedBy($person)->pluck('id')->all());
        SubmissionConflicts::linkByAddress($person);

        $this->assertSame($person->id, $own->fresh()->user_id);
        $this->assertNull($other->fresh()->user_id);
        $other->forceFill(['user_id' => User::factory()->create()->id])->save();
        $this->assertFalse(SubmissionConflicts::heldByAnotherAccount($person));
    }
}
