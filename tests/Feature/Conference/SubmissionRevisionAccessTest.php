<?php

namespace Tests\Feature\Conference;

use App\Conference\SubmissionLink;
use App\Enums\Role;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MakesRevisions;
use Tests\TestCase;

/**
 * R5-12: who can revise what. The private link is the only key; every refusal changes nothing and sends nothing. Invented data only.
 */
class SubmissionRevisionAccessTest extends TestCase
{
    use MakesRevisions;
    use RefreshDatabase;

    private const WORDS = ['revise', 'revision-edit', 'revision-preview', 'revision-submit'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRevisions();
        Mail::fake();
    }

    private function assertUnchanged(Submission $row, array $before): void
    {
        $this->assertSame($before, $row->fresh()->getAttributes());
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_an_unknown_a_renewed_and_a_deleted_token_give_the_404_page(): void
    {
        [$row, $token] = $this->makeRevising();
        [, $renewed] = $this->makeRevising();
        SubmissionLink::issue(Submission::query()->where('token_hash', hash('sha256', $renewed))->firstOrFail());
        [$gone, $deleted] = $this->makeRevising();
        $gone->delete();

        foreach ([str_repeat('b', 48), $renewed, $deleted] as $dead) {
            foreach (self::WORDS as $do) {
                $this->act($dead, $this->revisionFields(), $do)->assertNotFound()->assertSee('This link does not work anymore.');
            }
        }
        $this->assertSame(Submission::REVISING, $row->fresh()->status);
        Mail::assertNothingSent();
    }

    public function test_a_token_of_the_wrong_shape_gives_the_plain_404(): void
    {
        foreach ([str_repeat('b', 47), str_repeat('b', 49), str_repeat('b', 47).'!'] as $bad) {
            $this->post('/submissions/'.$bad, ['do' => 'revision-submit'] + $this->revisionFields())->assertNotFound()->assertDontSee('This link does not work anymore.');
        }
        Mail::assertNothingSent();
    }

    /** @return array<string, array{0: string}> */
    public static function closedStates(): array
    {
        return ['submitted' => [Submission::SUBMITTED], 'accepted' => [Submission::ACCEPTED], 'rejected' => [Submission::REJECTED]];
    }

    #[DataProvider('closedStates')]
    public function test_a_submission_that_is_not_waiting_for_a_revision_is_refused(string $status): void
    {
        [$row, $token] = $this->makeRevising(status: $status, decisionDue: null);
        $before = $row->fresh()->getAttributes();

        foreach (self::WORDS as $do) {
            $this->act($token, $this->revisionFields(), $do)->assertOk()->assertSee('This abstract cannot be revised. Nothing was changed.')
                ->assertDontSee('Preview the revision')->assertDontSee('Submit the revision');
        }
        $this->assertUnchanged($row, $before);
    }

    public function test_a_second_revision_is_refused_and_the_first_copy_is_kept(): void
    {
        [$row, $token] = $this->makeRevising();
        $this->act($token, $this->revisionFields(), 'revision-submit')->assertOk();
        Mail::fake();
        $before = $row->fresh()->getAttributes();

        foreach (['revise', 'revision-edit', 'revision-preview'] as $do) {
            $this->act($token, $this->revisionFields(['sub_title' => 'A second title']), $do)->assertOk()
                ->assertSee('Your revision was received already. Nothing was changed.')->assertSee('Revision received')->assertDontSee('Preview the revision');
        }
        // A second tab with other text is not stored; an identical double click gets the card again.
        $this->act($token, $this->revisionFields(['sub_title' => 'A second title']), 'revision-submit')->assertOk()->assertSee('Your revision was received already. Nothing was changed.');
        $this->act($token, $this->revisionFields(), 'revision-submit')->assertOk()->assertSee('Thank you, your revision is received');
        $this->assertUnchanged($row, $before);
        $this->assertSame('The first invented title 1', $row->fresh()->firstVersion()['title']);
    }

    public function test_a_draft_cannot_become_revised(): void
    {
        // The call is open again, so that the draft page is the form (it would show the closed notice after 10 March).
        $this->conference->forceFill(['submission_deadline_at' => '2027-05-01 04:59:00'])->save();
        [$draft, $token] = $this->makeDraft();
        $before = $draft->fresh()->getAttributes();

        foreach (self::WORDS as $do) {
            $this->act($token, $this->revisionFields(), $do)->assertOk()->assertSee('Save the draft')->assertDontSee('Submit the revision');
            $this->assertSame(Submission::DRAFT, $draft->fresh()->status);
        }
        $this->assertUnchanged($draft, $before);
        $this->assertNull($draft->fresh()->before_revision);
    }

    public function test_every_word_with_a_get_changes_nothing(): void
    {
        [$row, $token] = $this->makeRevising();
        $before = $row->fresh()->getAttributes();

        foreach (self::WORDS as $do) {
            $this->get('/submissions/'.$token.'?do='.$do)->assertOk()->assertSee('Revise the abstract')->assertDontSee('Preview the revision');
        }
        $this->assertUnchanged($row, $before);
    }

    public function test_a_post_from_another_site_without_csrf_gets_the_plain_419(): void
    {
        [$row, $token] = $this->makeRevising();
        $before = $row->fresh()->getAttributes();
        $this->app->instance('env', 'staging');

        $this->withSession(['_token' => 'token'])->post('/submissions/'.$token, ['do' => 'revision-submit', '_token' => 'old'] + $this->revisionFields(), ['Origin' => 'https://elsewhere.example.test'])
            ->assertStatus(419)->assertDontSee('Your text is still here')->assertDontSee('The revised invented title');
        $this->app->instance('env', 'testing');
        $this->assertUnchanged($row, $before);
    }

    public function test_the_61st_request_is_refused(): void
    {
        [$row, $token] = $this->makeRevising();
        $before = $row->fresh()->getAttributes();

        for ($i = 0; $i < 60; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.77'])->get('/submissions/'.$token)->assertOk();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.77'])->post('/submissions/'.$token, ['do' => 'revision-submit'] + $this->revisionFields())->assertStatus(429);
        $this->assertUnchanged($row, $before);
    }

    public function test_the_route_has_no_gate_and_no_policy(): void
    {
        $route = app('router')->getRoutes()->getByName('submissions.private.act');

        $middleware = $route->gatherMiddleware();
        $this->assertContains('throttle:submission-link', $middleware);
        foreach ($middleware as $name) {
            $this->assertIsString($name);
            $this->assertStringStartsNotWith('can:', $name);
            $this->assertStringStartsNotWith('auth', $name);
            $this->assertStringStartsNotWith('verified', $name);
        }
    }

    public function test_a_guest_a_member_every_team_role_and_an_admin_with_the_link_get_the_same_body(): void
    {
        [$row, $token] = $this->makeRevising();
        // The page without the changing form token and without the menu (it shows a signed-in person's links).
        $plain = fn (string $html) => (string) preg_replace('/(name="_token" value=")[^"]*"/', '$1x"', preg_match('#<main.*</main>#s', $html, $m) === 1 ? $m[0] : $html);
        $guest = $plain($this->act($token, [], 'revise')->assertOk()->getContent());
        $guestPage = $plain($this->get('/submissions/'.$token)->assertOk()->getContent());

        $people = [User::factory()->create()];
        foreach ([Role::Admin, Role::FinalEditor, Role::Reviewer, Role::ConferenceTeam] as $role) {
            $people[] = User::factory()->withRoles($role)->create();
        }
        foreach ($people as $person) {
            $this->assertSame($guest, $plain($this->act($token, [], 'revise', $person)->assertOk()->getContent()));
            $this->assertSame($guestPage, $plain($this->actingAs($person)->get('/submissions/'.$token)->assertOk()->getContent()));
        }
        // An admin without the link finds nothing.
        $admin = User::factory()->withRoles(Role::Admin)->create();
        $this->actingAs($admin)->get('/submissions/'.str_repeat('d', 48))->assertNotFound();
        $this->assertSame(Submission::REVISING, $row->fresh()->status);
    }
}
