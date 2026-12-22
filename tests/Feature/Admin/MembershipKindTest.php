<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Mail\WelcomeMember;
use App\Members\MembershipKind;
use App\Members\SetMembershipKind;
use App\Models\MemberAdminLog;
use App\Models\MembershipApplication;
use App\Models\User;
use App\Support\SeenStamp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R8-01: an admin sets the kind of membership and the honorary mark; the list, the filter and the approval. */
class MembershipKindTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->admin = User::factory()->withRoles(Role::Admin)->create(['first_name' => 'Ann', 'last_name' => 'Admin']);
        $this->member = User::factory()->create(['first_name' => 'Lukas', 'last_name' => 'Brandt', 'slug' => 'lukas-brandt', 'institution' => 'Nordfjord University (example)', 'listed_in_directory' => true]);
    }

    private function url(?User $member = null): string
    {
        return '/admin/members/'.($member ?? $this->member)->id.'/kind';
    }

    private function fresh(): static
    {
        return $this->withSession(['auth.password_confirmed_at' => now()->unix()]);
    }

    private function save(array $data, ?User $member = null): TestResponse
    {
        return $this->fresh()->actingAs($this->admin)->put($this->url($member), $data);
    }

    public function test_the_member_page_shows_the_card_with_the_wording_and_the_current_kind(): void
    {
        $this->member->forceFill(['membership_kind' => MembershipKind::Extraordinary, 'honorary' => true])->save();

        $page = $this->actingAs($this->admin)->get('/admin/members/'.$this->member->id)->assertOk()
            ->assertSee('Kind of membership')
            ->assertSee('Ordinary member')
            ->assertSee('Extraordinary member')
            ->assertSee('Not set')
            ->assertSee('Honorary member')
            ->assertSee('Only ordinary members vote at the General Assembly and can be elected to the board (statutes § 15, § 9). Honorary members keep their kind.')
            ->assertSee('Save the kind of membership');
        $html = $page->getContent();
        $this->assertMatchesRegularExpression('/id="kind-extraordinary"[^>]*checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/id="kind-ordinary"[^>]*checked/', $html);
        $this->assertMatchesRegularExpression('/id="kind-honorary"[^>]*checked/', $html);
    }

    public function test_an_admin_sets_the_kind_and_the_honorary_mark_with_log_lines(): void
    {
        $this->save(['kind' => 'ordinary', 'honorary' => '1'])
            ->assertRedirect('/admin/members/'.$this->member->id)
            ->assertSessionHas('status', 'Kind of membership saved.');

        $member = $this->member->fresh();
        $this->assertSame(MembershipKind::Ordinary, $member->membership_kind);
        $this->assertTrue($member->honorary);
        $kind = MemberAdminLog::where('action', MemberAdminLog::KIND_SET)->sole();
        $this->assertSame([$this->admin->id, $this->member->id, 'ordinary'], [$kind->actor_id, $kind->member_id, $kind->detail]);
        $mark = MemberAdminLog::where('action', MemberAdminLog::HONORARY_SET)->sole();
        $this->assertSame([$this->admin->id, $this->member->id, null], [$mark->actor_id, $mark->member_id, $mark->detail]);
    }

    public function test_an_admin_changes_the_kind_and_back_to_not_set(): void
    {
        $this->save(['kind' => 'ordinary']);
        $this->save(['kind' => 'extraordinary']);
        $this->save(['kind' => '']);

        $this->assertNull($this->member->fresh()->membership_kind);
        $this->assertSame(['ordinary', 'extraordinary', 'not set'], MemberAdminLog::where('action', MemberAdminLog::KIND_SET)->orderBy('id')->pluck('detail')->all());
    }

    public function test_removing_the_honorary_mark_is_logged(): void
    {
        $this->member->forceFill(['membership_kind' => MembershipKind::Ordinary, 'honorary' => true])->save();

        $this->save(['kind' => 'ordinary']);

        $this->assertFalse($this->member->fresh()->honorary);
        $this->assertSame(1, MemberAdminLog::where('action', MemberAdminLog::HONORARY_REMOVED)->count());
        $this->assertSame(0, MemberAdminLog::where('action', MemberAdminLog::KIND_SET)->count());
    }

    public function test_saving_without_a_change_writes_no_log_line(): void
    {
        $this->member->forceFill(['membership_kind' => MembershipKind::Ordinary, 'honorary' => true])->save();

        $this->save(['kind' => 'ordinary', 'honorary' => '1'])->assertSessionHas('status', 'Kind of membership saved.');

        $this->assertDatabaseCount('member_admin_log', 0);
    }

    public function test_an_admin_may_set_their_own_kind(): void
    {
        $this->save(['kind' => 'ordinary'], $this->admin)->assertRedirect()->assertSessionHas('status', 'Kind of membership saved.');

        $this->assertSame(MembershipKind::Ordinary, $this->admin->fresh()->membership_kind);
        $this->assertSame(1, MemberAdminLog::where('action', MemberAdminLog::KIND_SET)->where('member_id', $this->admin->id)->count());
    }

    public function test_the_log_lines_hold_no_name_or_address(): void
    {
        $this->save(['kind' => 'ordinary', 'honorary' => '1']);

        $raw = json_encode(MemberAdminLog::all()->map->getAttributes()->all());
        foreach (['Lukas', 'Brandt', 'lukas-brandt', 'Nordfjord', '@', 'Ordinary member'] as $never) {
            $this->assertStringNotContainsString($never, $raw);
        }
    }

    public function test_an_unknown_kind_is_refused(): void
    {
        foreach (['chairperson', 'Ordinary', ['ordinary']] as $value) {
            $this->save(['kind' => $value])->assertSessionHasErrors('kind');
        }

        $this->assertNull($this->member->fresh()->membership_kind);
        $this->assertDatabaseCount('member_admin_log', 0);
        $this->assertSame('Choose the kind of membership.', session('errors')->first('kind'));
    }

    public function test_honorary_without_a_kind_is_refused(): void
    {
        $this->from('/admin/members/'.$this->member->id);
        foreach ([['honorary' => '1'], ['kind' => '', 'honorary' => '1']] as $data) {
            $this->save($data)->assertSessionHasErrors(['kind' => 'An honorary member is an ordinary or an extraordinary member. Choose the kind.']);
        }

        $member = $this->member->fresh();
        $this->assertFalse($member->honorary);
        $this->assertNull($member->membership_kind);
        $this->assertDatabaseCount('member_admin_log', 0);
    }

    public function test_the_errors_show_on_the_page_and_the_notice_links_to_the_field(): void
    {
        $page = '/admin/members/'.$this->member->id;
        $this->fresh()->actingAs($this->admin)->from($page)->put($this->url(), ['honorary' => '1'])->assertRedirect($page);

        $this->actingAs($this->admin)->get($page)->assertOk()
            ->assertSee('An honorary member is an ordinary or an extraordinary member. Choose the kind.')
            ->assertSee('Not saved.')
            ->assertSee('href="#f-kind"', false);
    }

    public function test_saving_asks_for_the_password_after_15_minutes_and_changes_nothing(): void
    {
        $this->freezeTime();

        $this->withSession(['auth.password_confirmed_at' => now()->subMinutes(16)->unix()])->actingAs($this->admin)
            ->put($this->url(), ['kind' => 'ordinary'])->assertRedirect('/members/confirm-password');

        $this->assertNull($this->member->fresh()->membership_kind);
        $this->assertDatabaseCount('member_admin_log', 0);
    }

    public function test_saving_goes_through_within_15_minutes(): void
    {
        $this->freezeTime();

        $this->withSession(['auth.password_confirmed_at' => now()->subMinutes(14)->unix()])->actingAs($this->admin)
            ->put($this->url(), ['kind' => 'ordinary'])->assertSessionHas('status', 'Kind of membership saved.');

        $this->assertSame(MembershipKind::Ordinary, $this->member->fresh()->membership_kind);
    }

    public function test_an_ended_member_answers_404_and_changes_nothing(): void
    {
        $this->member->forceFill(['membership_ended_at' => now()])->save();

        $this->save(['kind' => 'ordinary', 'honorary' => '1'])->assertNotFound();

        $this->assertNull($this->member->fresh()->membership_kind);
        $this->assertFalse($this->member->fresh()->honorary);
        $this->assertDatabaseCount('member_admin_log', 0);
        $this->fresh()->actingAs($this->admin)->get('/admin/members/'.$this->member->id)->assertNotFound();
    }

    public function test_an_unapproved_or_unknown_member_answers_404(): void
    {
        $unapproved = User::factory()->unapproved()->create();

        $this->save(['kind' => 'ordinary'], $unapproved)->assertNotFound();
        $this->fresh()->actingAs($this->admin)->put('/admin/members/999999/kind', ['kind' => 'ordinary'])->assertNotFound();

        $this->assertNull($unapproved->fresh()->membership_kind);
        $this->assertDatabaseCount('member_admin_log', 0);
    }

    public function test_a_guest_is_sent_to_sign_in_from_the_kind_address(): void
    {
        $this->put($this->url(), ['kind' => 'ordinary'])->assertRedirect('/members/sign-in');

        $this->assertNull($this->member->fresh()->membership_kind);
    }

    /** @return array<string, array{list<Role>}> */
    public static function otherRoles(): array
    {
        return [
            'member' => [[]],
            'editor' => [[Role::Editor]],
            'lecture team' => [[Role::LectureTeam]],
            'database lead' => [[Role::DatabaseLead]],
            'conference team' => [[Role::ConferenceTeam]],
        ];
    }

    /** @param list<Role> $roles */
    #[DataProvider('otherRoles')]
    public function test_a_member_an_editor_a_lecture_team_member_and_a_database_lead_are_refused_with_403(array $roles): void
    {
        $user = User::factory()->withRoles(...$roles)->create();

        $this->fresh()->actingAs($user)->put($this->url(), ['kind' => 'ordinary'])->assertForbidden();
        // An old password check: the gate answers first, never the password page.
        $this->freezeTime();
        $this->withSession(['auth.password_confirmed_at' => now()->subMinutes(60)->unix()])->actingAs($user)
            ->put($this->url(), ['kind' => 'ordinary'])->assertForbidden();

        $this->assertNull($this->member->fresh()->membership_kind);
        $this->assertDatabaseCount('member_admin_log', 0);
    }

    public function test_the_card_is_not_on_the_page_of_a_user_without_the_gate(): void
    {
        $user = User::factory()->withRoles(Role::Editor)->create();

        $this->actingAs($user)->get('/admin/members/'.$this->member->id)->assertForbidden();
    }

    public function test_an_unapproved_admin_is_refused(): void
    {
        $this->admin->forceFill(['approved_at' => null])->save();

        $this->save(['kind' => 'ordinary'])->assertForbidden();

        $this->assertNull($this->member->fresh()->membership_kind);
    }

    public function test_the_list_shows_the_kind_column_with_honorary(): void
    {
        $this->member->forceFill(['membership_kind' => MembershipKind::Extraordinary, 'honorary' => true])->save();
        User::factory()->ordinary()->create(['first_name' => 'Zed', 'last_name' => 'Zimmer']);

        $this->actingAs($this->admin)->get('/admin/members')->assertOk()
            ->assertSee('<th>Kind</th>', false)
            ->assertSeeInOrder(['Brandt', 'Extraordinary, honorary'], false)
            ->assertSeeInOrder(['Zimmer', 'Ordinary'], false)
            ->assertSee('Not set')
            ->assertSee('Kind not set');
    }

    public function test_the_filter_kind_not_set_lists_only_members_without_a_kind_and_is_kept_when_paging(): void
    {
        $this->member->forceFill(['membership_kind' => MembershipKind::Ordinary])->save();
        $this->admin->forceFill(['membership_kind' => MembershipKind::Ordinary])->save();
        User::factory()->create(['first_name' => 'Nora', 'last_name' => 'Notset']);

        $this->actingAs($this->admin)->get('/admin/members?kind=not-set')->assertOk()
            ->assertSee('Notset')
            ->assertDontSee('Brandt')
            ->assertSee('1 of 3 members')
            ->assertSee('Clear the search');

        User::factory()->count(55)->create(['last_name' => 'Fillername']);
        $this->actingAs($this->admin)->get('/admin/members?kind=not-set')->assertOk()
            ->assertSee('kind=not-set&amp;page=2', false);
    }

    public function test_an_unknown_filter_value_is_ignored(): void
    {
        $this->actingAs($this->admin)->get('/admin/members?kind=ordinary')->assertOk()
            ->assertSee('Brandt')
            ->assertSee('2 members');
    }

    public function test_approving_without_a_kind_is_refused_creates_nothing_and_sends_nothing(): void
    {
        $application = MembershipApplication::factory()->create(['email' => 'new@example.test']);

        foreach ([[], ['kind' => ''], ['kind' => 'honorary'], ['kind' => ['ordinary']]] as $data) {
            $this->actingAs($this->admin)->from('/admin/members')->post('/admin/members/applications/'.$application->id.'/approve', $data)
                ->assertRedirect('/admin/members')
                ->assertSessionHasErrors(['kind_'.$application->id => 'Choose the kind of membership.']);
        }

        $this->assertSame(MembershipApplication::OPEN, $application->fresh()->status);
        $this->assertSame(0, User::where('email', 'new@example.test')->count());
        $this->assertDatabaseCount('membership_decisions', 0);
        $this->assertDatabaseCount('member_admin_log', 0);
        Mail::assertNothingSent();
    }

    public function test_approving_with_an_unknown_kind_is_refused(): void
    {
        $application = MembershipApplication::factory()->create();

        $this->actingAs($this->admin)->post('/admin/members/applications/'.$application->id.'/approve', ['kind' => 'chairperson'])
            ->assertSessionHasErrors('kind_'.$application->id);

        $this->assertSame(MembershipApplication::OPEN, $application->fresh()->status);
    }

    public function test_approving_with_a_kind_sets_it_and_logs_kind_set(): void
    {
        $application = MembershipApplication::factory()->create(['email' => 'new@example.test']);

        $this->actingAs($this->admin)->post('/admin/members/applications/'.$application->id.'/approve', ['kind' => 'extraordinary'])
            ->assertSessionHas('status', 'Approved, welcome e-mail sent');

        $new = User::where('email', 'new@example.test')->sole();
        $this->assertSame(MembershipKind::Extraordinary, $new->membership_kind);
        $this->assertFalse($new->honorary);
        $line = MemberAdminLog::where('action', MemberAdminLog::KIND_SET)->sole();
        $this->assertSame([$this->admin->id, $new->id, 'extraordinary'], [$line->actor_id, $line->member_id, $line->detail]);
        Mail::assertSent(WelcomeMember::class, fn ($mail) => ! str_contains($mail->render(), 'xtraordinary') && ! str_contains($mail->render(), 'Ordinary member'));
    }

    public function test_an_error_from_another_form_keeps_the_stored_kind_on_the_card(): void
    {
        $this->member->forceFill(['membership_kind' => MembershipKind::Ordinary, 'honorary' => true])->save();
        $page = '/admin/members/'.$this->member->id;

        $this->fresh()->actingAs($this->admin)->from($page)->put($page.'/roles', ['shown' => ['member'], 'roles' => ['not-a-role']])
            ->assertRedirect($page)->assertSessionHasErrors('roles.0');

        $html = $this->actingAs($this->admin)->get($page)->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/id="kind-ordinary"[^>]*checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/id="kind-not-set"[^>]*checked/', $html);
        $this->assertMatchesRegularExpression('/id="kind-honorary"[^>]*checked/', $html);
    }

    public function test_the_welcome_email_after_approval_does_not_mention_the_kind(): void
    {
        $application = MembershipApplication::factory()->create(['email' => 'new@example.test']);

        $this->actingAs($this->admin)->post('/admin/members/applications/'.$application->id.'/approve', ['kind' => 'ordinary']);

        Mail::assertSent(WelcomeMember::class, function ($mail) {
            $text = strtolower($mail->render());

            return ! str_contains($text, 'kind of membership') && ! str_contains($text, 'ordinary') && ! str_contains($text, 'honorary');
        });
    }

    public function test_the_approve_form_has_radios_with_unique_ids_and_none_checked(): void
    {
        $one = MembershipApplication::factory()->create();
        $two = MembershipApplication::factory()->create();

        $html = $this->actingAs($this->admin)->get('/admin/members')->assertOk()->getContent();

        foreach ([$one, $two] as $application) {
            foreach (['ordinary', 'extraordinary'] as $kind) {
                $this->assertStringContainsString('id="kind-'.$application->id.'-'.$kind.'"', $html);
            }
        }
        $this->assertDoesNotMatchRegularExpression('/name="kind" value="(ordinary|extraordinary)" checked/', $html);
    }

    public function test_the_error_marks_only_the_refused_application(): void
    {
        $one = MembershipApplication::factory()->create();
        $two = MembershipApplication::factory()->create();

        $this->actingAs($this->admin)->from('/admin/members')->post('/admin/members/applications/'.$two->id.'/approve', [])->assertRedirect('/admin/members');
        $html = $this->actingAs($this->admin)->get('/admin/members')->assertOk()->getContent();

        $this->assertStringContainsString('id="f-kind-'.$two->id.'-err"', $html);
        $this->assertStringNotContainsString('id="f-kind-'.$one->id.'-err"', $html);
        $this->assertStringContainsString('href="#f-kind-'.$two->id.'"', $html);
    }

    public function test_approve_refuses_a_lecture_team_member_and_a_database_lead_with_403(): void
    {
        $application = MembershipApplication::factory()->create();

        foreach ([Role::LectureTeam, Role::DatabaseLead] as $role) {
            $this->actingAs(User::factory()->withRoles($role)->create())
                ->post('/admin/members/applications/'.$application->id.'/approve', ['kind' => 'ordinary'])->assertForbidden();
        }

        $this->assertSame(MembershipApplication::OPEN, $application->fresh()->status);
    }

    public function test_the_kind_is_never_shown_in_the_directory_or_on_a_researcher_page(): void
    {
        $this->member->forceFill(['membership_kind' => MembershipKind::Extraordinary, 'honorary' => true])->save();
        $viewer = User::factory()->create(['listed_in_directory' => true]);

        $this->actingAs($viewer)->get('/members/directory')->assertOk()->assertSee('Brandt')
            ->assertDontSee('xtraordinary')->assertDontSee('onorary');
        $this->actingAs($viewer)->get('/members/lukas-brandt')->assertOk()
            ->assertDontSee('xtraordinary')->assertDontSee('onorary')->assertDontSee('Kind of membership');
        $this->assertNotContains('membership_kind', User::DIRECTORY_COLUMNS);
        $this->assertNotContains('honorary', User::DIRECTORY_COLUMNS);
    }

    public function test_the_log_list_describes_the_three_new_lines(): void
    {
        MemberAdminLog::write(MemberAdminLog::KIND_SET, $this->admin->id, $this->member->id, null, 'ordinary');
        MemberAdminLog::write(MemberAdminLog::HONORARY_SET, $this->admin->id, $this->member->id);
        MemberAdminLog::write(MemberAdminLog::HONORARY_REMOVED, $this->admin->id, $this->member->id);

        $this->actingAs($this->admin)->get('/admin/system/logs/members')->assertOk()
            ->assertSee('Set the kind of membership of')
            ->assertSee('ordinary')
            ->assertSee('Marked')
            ->assertSee('as an honorary member')
            ->assertSee('Removed the honorary mark of')
            ->assertSee('Lukas Brandt');
    }

    /** R8-42 */
    public function test_an_old_member_page_does_not_write_back_a_kind_that_changed(): void
    {
        $page = $this->actingAs($this->admin)->get('/admin/members/'.$this->member->id)->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="seen" value="([0-9a-f]{64})"/', $page, $m));
        $this->member->forceFill(['membership_kind' => MembershipKind::Ordinary, 'honorary' => true])->save();

        $this->save(['kind' => 'extraordinary', 'seen' => $m[1]])->assertSessionHasErrors(['kind' => SeenStamp::STALE]);
        $this->assertSame(MembershipKind::Ordinary, $this->member->fresh()->membership_kind);
        $this->assertTrue((bool) $this->member->fresh()->honorary);

        $this->save(['kind' => 'extraordinary', 'seen' => SeenStamp::of($this->member->fresh(), SetMembershipKind::FORM_COLUMNS)])->assertSessionHasNoErrors();
        $this->assertSame(MembershipKind::Extraordinary, $this->member->fresh()->membership_kind);
    }
}
