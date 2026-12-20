<?php

namespace Tests\Feature\Conference;

use App\Enums\Role;
use App\Members\AnonymizeMember;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\MakesMemberSubmissions;
use Tests\TestCase;

/** R5-16: who reaches `/submissions/mine/{id}`. Only the account whose `user_id` it is; every other case is the same 404. Invented data only. */
class MySubmissionAccessTest extends TestCase
{
    use MakesMemberSubmissions;
    use RefreshDatabase;

    private const WORDS = ['draft', 'preview', 'edit', 'submit', 'delete', 'delete-now', 'revise', 'revision-edit', 'revision-preview', 'revision-submit'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRevisions();
        $this->beforeDeadline();
        Mail::fake();
    }

    public function test_a_guest_is_sent_to_sign_in_on_get_and_post(): void
    {
        [$row] = $this->makeDraft(user: $this->member());

        $this->get('/submissions/mine/'.$row->id)->assertRedirect(route('login'));
        $this->post('/submissions/mine/'.$row->id, ['do' => 'delete-now'])->assertRedirect(route('login'));
        $this->assertNotNull(Submission::find($row->id));
    }

    public function test_an_account_without_the_member_role_gets_403(): void
    {
        $owner = $this->member();
        [$row] = $this->makeDraft(user: $owner);
        // An applicant (no role yet) and a member whose membership ended (the roles are taken away).
        $applicant = User::factory()->unapproved()->create();
        $applicant->roles()->delete();
        $owner->roles()->delete();

        foreach ([$owner->fresh(), $applicant->fresh()] as $user) {
            $this->actingAs($user)->get('/submissions/mine/'.$row->id)->assertForbidden();
            $this->actingAs($user)->post('/submissions/mine/'.$row->id, ['do' => 'delete-now'])->assertForbidden();
        }
        $this->assertNotNull(Submission::find($row->id));
    }

    public function test_another_members_submission_answers_404_for_every_do_word_and_changes_nothing(): void
    {
        [$row] = $this->makeDraft(['title' => 'The secret invented title'], $this->member());
        [$revising] = $this->makeRevising(user: $this->member());
        $other = $this->member();
        $before = [$row->fresh()->getAttributes(), $revising->fresh()->getAttributes()];

        $this->actingAs($other)->get('/submissions/mine/'.$row->id)->assertNotFound()->assertDontSee('The secret invented title');
        foreach ([$row, $revising] as $target) {
            foreach (self::WORDS as $do) {
                $this->postMine($other, $target, $this->draftFields(), $do)->assertNotFound()->assertDontSee('The secret invented title');
            }
        }
        $this->assertSame($before, [$row->fresh()->getAttributes(), $revising->fresh()->getAttributes()]);
        Mail::assertNothingSent();
    }

    public function test_admin_team_final_editor_and_reviewer_get_404_on_anothers_submission(): void
    {
        [$row] = $this->makeDraft(['title' => 'The secret invented title'], $this->member());

        foreach ([Role::Admin, Role::ConferenceTeam, Role::FinalEditor, Role::Reviewer] as $role) {
            $user = User::factory()->withRoles($role)->create();
            $this->actingAs($user)->get('/submissions/mine/'.$row->id)->assertNotFound()->assertDontSee('The secret invented title');
            $this->postMine($user, $row, [], 'delete-now')->assertNotFound();
        }
        $this->assertNotNull(Submission::find($row->id));
    }

    public function test_a_guest_submission_with_the_members_address_answers_404(): void
    {
        $member = $this->member(['email' => 'mira.same@example.test']);
        [$row] = $this->makeDraft(['email' => 'mira.same@example.test', 'title' => 'A guest typed this address']);

        $this->actingAs($member)->get('/submissions/mine/'.$row->id)->assertNotFound()->assertDontSee('A guest typed this address');
        $this->postMine($member, $row, [], 'delete-now')->assertNotFound();
        $this->assertNotNull(Submission::find($row->id));
    }

    public function test_an_unknown_and_a_non_numeric_id_answer_404(): void
    {
        $member = $this->member();
        $this->actingAs($member)->get('/submissions/mine/999999')->assertNotFound();
        $this->actingAs($member)->post('/submissions/mine/999999', ['do' => 'draft'])->assertNotFound();
        $this->actingAs($member)->get('/submissions/mine/99999999999999999999999')->assertNotFound();
        $this->actingAs($member)->post('/submissions/mine/99999999999999999999999', ['do' => 'draft'])->assertNotFound();
        foreach (['abc', '1x', '-1', '1.5'] as $bad) {
            $this->actingAs($member)->get('/submissions/mine/'.$bad)->assertNotFound();
        }
    }

    public function test_the_owner_gets_200_and_the_page_is_not_stored(): void
    {
        $member = $this->member();
        [$row] = $this->makeDraft(['title' => 'My own invented draft'], $member);

        $response = $this->actingAs($member)->get('/submissions/mine/'.$row->id)->assertOk()->assertSee('My own invented draft');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_after_the_membership_ended_the_submission_stays_unlinked_and_its_private_link_works(): void
    {
        $member = $this->member();
        [$row, $token] = $this->makeDraft(['title' => 'Stays with its author'], $member);

        $stranger = $this->member();
        app(AnonymizeMember::class)($member, now());

        $this->assertNull($row->fresh()->user_id);
        $this->actingAs($stranger)->get('/submissions/mine/'.$row->id)->assertNotFound();
        $this->actingAs($member->fresh())->get('/submissions/mine/'.$row->id)->assertRedirect();
        $this->get('/submissions/'.$token)->assertOk()->assertSee('Stays with its author');
    }

    public function test_the_routes_have_the_sign_in_the_gate_the_limit_and_the_number_pattern(): void
    {
        foreach (['submissions.mine', 'submissions.mine.act'] as $name) {
            $route = app('router')->getRoutes()->getByName($name);
            $this->assertContains('auth', $route->gatherMiddleware(), $name);
            $this->assertContains('can:use-member-area', $route->gatherMiddleware(), $name);
            $this->assertContains('throttle:submission-mine', $route->gatherMiddleware(), $name);
            $this->assertSame('[0-9]{1,18}', $route->wheres['id'], $name);
        }
        $this->assertStringStartsWith('submissions/mine/', app('router')->getRoutes()->getByName('submissions.mine')->uri());
    }

    public function test_the_sixty_first_request_in_a_minute_is_refused_and_another_member_is_not(): void
    {
        RateLimiter::clear('x');
        $member = $this->member();
        $other = $this->member();
        [$row] = $this->makeDraft(user: $member);
        [$otherRow] = $this->makeDraft(user: $other);

        for ($i = 0; $i < 60; $i++) {
            $this->actingAs($member)->get('/submissions/mine/'.$row->id)->assertOk();
        }
        $this->actingAs($member)->get('/submissions/mine/'.$row->id)->assertStatus(429);
        $this->actingAs($other)->get('/submissions/mine/'.$otherRow->id)->assertOk();
    }
}
