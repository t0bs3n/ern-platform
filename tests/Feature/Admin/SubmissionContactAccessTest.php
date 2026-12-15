<?php

namespace Tests\Feature\Admin;

use App\Conference\SubmissionContact;
use App\Conference\SubmissionContactRefused;
use App\Enums\Role;
use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\ChangesSubmissionContact;
use Tests\TestCase;

/** R5-13: who may change the contact of a submission and make a new private link. Time is pinned. */
class SubmissionContactAccessTest extends TestCase
{
    use ChangesSubmissionContact;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpContact();
    }

    private function nothingChanged(): void
    {
        $this->assertSame([], $this->transport->messages);
        $this->assertSame(0, ContentLog::count());
        $fresh = $this->submission->fresh();
        $this->assertSame('gwendolyn.secret@example.org', $fresh->email);
        $this->assertSame(hash('sha256', self::OLD_TOKEN), $fresh->token_hash);
    }

    /** @return list<array{string, string}> */
    private function requests(?Submission $submission = null): array
    {
        return [['put', $this->contactUrl($submission)], ['post', $this->linkUrl($submission)]];
    }

    private function send(User $user, string $method, string $url, ?Submission $submission = null)
    {
        return $this->actingAs($user)->{$method}($url, $method === 'put' ? $this->contactBody(['email' => 'moved@example.org'], $submission) : []);
    }

    public function test_a_guest_is_sent_to_sign_in_on_both(): void
    {
        foreach ($this->requests() as [$method, $url]) {
            $this->{$method}($url)->assertRedirect('/members/sign-in');
        }
        $this->nothingChanged();
    }

    public function test_every_other_role_gets_403_on_both_even_the_final_editor_without_the_team_role(): void
    {
        $others = [
            User::factory()->create(),
            User::factory()->withRoles(Role::Reviewer)->create(),
            User::factory()->withRoles(Role::Editor)->create(),
            User::factory()->withRoles(Role::LectureTeam)->create(),
            User::factory()->withRoles(Role::DatabaseLead)->create(),
            $this->editor,
            User::factory()->unapproved()->withRoles(Role::ConferenceTeam)->create(),
        ];
        foreach ($others as $user) {
            foreach ($this->requests() as [$method, $url]) {
                $this->send($user, $method, $url)->assertForbidden();
            }
        }
        $this->nothingChanged();
    }

    public function test_the_conference_team_and_an_admin_pass_on_both(): void
    {
        foreach ([$this->team, $this->admin] as $user) {
            $this->actingAs($user)->put($this->contactUrl(), $this->contactBody())->assertRedirect($this->base().'#contact')->assertSessionHasNoErrors();
            $this->actingAs($user)->post($this->linkUrl())->assertRedirect($this->base().'#contact')->assertSessionHasNoErrors();
        }
        $this->assertCount(2, $this->transport->messages);
    }

    public function test_the_own_submission_by_account_is_refused_for_the_team_and_an_admin(): void
    {
        foreach ([$this->team, $this->admin] as $user) {
            $own = Submission::factory()->forUser($user)->create(['conference_id' => $this->conference->id]);
            foreach ($this->requests($own) as [$method, $url]) {
                $this->send($user, $method, $url, $own)->assertForbidden();
            }
            $this->assertNotSame('moved@example.org', $own->fresh()->email);
        }
        $this->assertSame([], $this->transport->messages);
        $this->assertSame(0, ContentLog::count());
    }

    public function test_the_own_submission_by_address_in_any_case_is_refused(): void
    {
        $own = Submission::factory()->create(['conference_id' => $this->conference->id, 'email' => 'other@example.org']);
        DB::table('submissions')->where('id', $own->id)->update(['email' => strtoupper($this->team->email)]);

        foreach ($this->requests($own) as [$method, $url]) {
            $this->send($this->team, $method, $url, $own)->assertForbidden();
        }
        $this->assertSame([], $this->transport->messages);
        $this->assertSame(0, ContentLog::count());
    }

    public function test_a_draft_another_conference_an_unknown_id_and_a_word_answer_404(): void
    {
        $draft = Submission::factory()->draft()->create(['conference_id' => $this->conference->id]);
        $other = Submission::factory()->create();
        foreach ([$this->team, $this->admin] as $user) {
            foreach ([$draft, $other] as $row) {
                foreach ($this->requests($row) as [$method, $url]) {
                    $this->actingAs($user)->{$method}($url, $this->contactBody([], $row))->assertNotFound();
                }
            }
            foreach (['999999', 'abc'] as $id) {
                $this->actingAs($user)->put('/admin/conference/ernc28/submissions/'.$id.'/contact', [])->assertNotFound();
                $this->actingAs($user)->post('/admin/conference/ernc28/submissions/'.$id.'/link')->assertNotFound();
            }
        }
        $this->assertSame([], $this->transport->messages);
        $this->assertSame(0, ContentLog::count());
    }

    public function test_a_post_without_a_token_answers_419(): void
    {
        $this->app->instance('env', 'staging');

        foreach ($this->requests() as [$method, $url]) {
            $this->actingAs($this->team)->withSession(['_token' => 'token'])->{$method}($url, ['_token' => 'old'])->assertStatus(419);
        }
        $this->nothingChanged();
    }

    public function test_a_get_on_the_contact_and_link_addresses_answers_405(): void
    {
        foreach ($this->requests() as [, $url]) {
            $this->actingAs($this->team)->get($url)->assertStatus(405);
        }
    }

    public function test_the_final_editor_sees_no_contact_box_and_no_address_and_the_team_does(): void
    {
        $page = $this->actingAs($this->editor)->get($this->base())->assertOk();
        $page->assertDontSee('Make a new private link')->assertDontSee('Change name or e-mail address')->assertDontSee('gwendolyn.secret@example.org')
            ->assertDontSee('contact_hash')->assertDontSee('Delete this submission');

        $this->actingAs($this->team)->get($this->base())->assertOk()
            ->assertSee('Make a new private link')->assertSee('Change name or e-mail address')->assertSee('gwendolyn.secret@example.org')
            ->assertDontSee('Delete this submission');
    }

    public function test_the_address_is_never_in_the_list_and_never_found_by_the_search(): void
    {
        $this->actingAs($this->team)->get('/admin/conference/ernc28/submissions')->assertOk()->assertDontSee('gwendolyn.secret@example.org');
        $this->actingAs($this->team)->get('/admin/conference/ernc28/submissions?q=gwendolyn.secret')->assertOk()->assertDontSee('gwendolyn.secret@example.org')
            ->assertDontSee($this->submission->reference);
    }

    public function test_a_role_lost_after_the_page_was_shown_is_refused_inside_the_lock(): void
    {
        $this->team->load('roles');
        $this->assertTrue($this->team->hasRole(Role::ConferenceTeam));
        $this->team->roles()->delete();

        foreach ([fn () => SubmissionContact::renewLink($this->submission, $this->team), fn () => SubmissionContact::changeContact($this->submission, 'A Name', 'moved@example.org', SubmissionContact::contactHash($this->submission->author_name, $this->submission->email), $this->team)] as $act) {
            try {
                $act();
                $this->fail('A person without the role must be refused.');
            } catch (SubmissionContactRefused $refused) {
                $this->assertSame(403, $refused->abort);
            }
        }
        $this->nothingChanged();
    }

    public function test_the_31st_post_in_an_hour_is_refused_with_429(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            $this->change()->assertRedirect($this->base().'#contact');
        }

        $this->change()->assertStatus(429);
        $this->renew()->assertStatus(429);
        $this->actingAs($this->admin)->post($this->linkUrl())->assertRedirect($this->base().'#contact');
    }
}
