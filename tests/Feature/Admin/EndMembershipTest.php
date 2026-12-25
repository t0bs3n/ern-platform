<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Members\EndMembership;
use App\Members\ErasureList;
use App\Members\ErasureListException;
use App\Models\ContentLog;
use App\Models\MemberAdminLog;
use App\Models\MembershipDecision;
use App\Models\Publication;
use App\Models\TeamMember;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/** R1-31: an admin ends a membership. The row is anonymized, the member is signed out everywhere. */
class EndMembershipTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->withRoles(Role::Admin)->create(['first_name' => 'Ann', 'last_name' => 'Admin']);
        $this->member = User::factory()->create([
            'first_name' => 'Lukas', 'last_name' => 'Brandt', 'slug' => 'lukas-brandt', 'email' => 'lukas.brandt@uni-example.test',
            'institution' => 'Nordfjord University (example)', 'country' => 'Norway', 'city' => 'Bergen',
            'career_stage' => 'PhD student', 'interests' => 'streaming, esports economics', 'orcid' => '0000-0002-1825-0097',
            'discord_name' => 'lukas.b', 'listed_in_directory' => true, 'open_to_collaboration' => true,
            'show_discord_in_directory' => true, 'pending_email' => 'lukas.new@uni-example.test',
            'pending_email_requested_at' => now(), 'membership_end_requested_at' => now()->subDays(3),
            'remember_token' => 'old-remember-token',
        ]);
        $this->member->forceFill(['two_factor_secret' => 'secret-value', 'two_factor_recovery_codes' => 'codes-value', 'two_factor_confirmed_at' => now()])->save();
    }

    private function url(?User $member = null, string $suffix = '/end'): string
    {
        return '/admin/members/'.($member ?? $this->member)->id.$suffix;
    }

    private function fresh(): static
    {
        return $this->withSession(['auth.password_confirmed_at' => now()->unix()]);
    }

    private function end(): void
    {
        $this->fresh()->actingAs($this->admin)->post($this->url())->assertRedirect('/admin/members');
        $this->app['auth']->forgetGuards();
        session()->flush();
    }

    public function test_the_confirmation_page_shows_the_wording_and_the_member(): void
    {
        $this->fresh()->actingAs($this->admin)->get($this->url())->assertOk()
            ->assertSee('<title>End membership | Admin area', false)
            ->assertSee('Lukas Brandt')
            ->assertSee('Member since')
            ->assertSee('Left on '.now()->subDays(3)->setTimezone(config('ern.event_timezone'))->format('j F Y'))
            ->assertSee('End this membership? The name and contact details are removed and the account can no longer sign in. The name stays in the records of General Assemblies, submissions and lectures. This cannot be undone.')
            ->assertSee('Cancel')
            ->assertSee('name="_token"', false);
    }

    public function test_an_admin_ends_a_membership_and_the_row_holds_no_personal_data(): void
    {
        $original = (array) DB::table('users')->find($this->member->id);

        $this->fresh()->actingAs($this->admin)->post($this->url())
            ->assertRedirect('/admin/members')
            ->assertSessionHas('status', 'The membership has ended. The account is anonymized and signed out everywhere.');

        $row = (array) DB::table('users')->find($this->member->id);
        $id = $this->member->id;

        $this->assertSame('', $row['first_name']);
        $this->assertSame('', $row['last_name']);
        $this->assertSame('ended-'.$id, $row['slug']);
        $this->assertSame('ended-'.$id.'@members.invalid', $row['email']);
        foreach (['email_verified_at', 'institution', 'country', 'city', 'career_stage', 'interests', 'orcid', 'discord_name', 'pending_email', 'pending_email_requested_at',
            'membership_end_requested_at', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at', 'approved_at'] as $column) {
            $this->assertNull($row[$column], $column);
        }
        foreach (['listed_in_directory', 'open_to_collaboration', 'members_may_write', 'show_discord_in_directory'] as $flag) {
            $this->assertEquals(0, $row[$flag], $flag);
        }
        $this->assertNotNull($row['membership_ended_at']);
        $this->assertSame($original['created_at'], $row['created_at']);
        $this->assertNotSame($original['password'], $row['password']);
        $this->assertNotNull($row['password']);
        $this->assertNotSame('old-remember-token', $row['remember_token']);

        // No original value is left anywhere in the row.
        $all = json_encode($row);
        foreach (['Lukas', 'Brandt', 'lukas', 'uni-example', 'Nordfjord', 'Norway', 'Bergen', 'PhD student', 'streaming', '0000-0002', 'secret-value', 'codes-value', $original['password']] as $value) {
            $this->assertStringNotContainsString($value, $all, $value);
        }

        $this->assertTrue($this->member->fresh()->isEnded());
        $this->assertFalse($this->member->fresh()->isApproved());
    }

    public function test_roles_saved_items_pending_email_change_and_reset_links_are_deleted(): void
    {
        $this->member->giveRole(Role::Editor);
        $this->member->savedPublications()->attach(Publication::factory()->create()->id);
        Password::broker()->createToken($this->member);
        $other = User::factory()->create();
        $other->savedPublications()->attach(Publication::factory()->create()->id);
        $this->assertSame(1, DB::table('password_reset_tokens')->count());

        $this->end();

        $this->assertSame(0, DB::table('user_roles')->where('user_id', $this->member->id)->count());
        $this->assertSame(0, DB::table('saved_publications')->where('user_id', $this->member->id)->count());
        $this->assertSame(1, DB::table('saved_publications')->where('user_id', $other->id)->count());
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
        $this->assertNull($this->member->fresh()->pending_email);
        $this->assertSame(1, $other->roles()->count());
    }

    public function test_two_factor_is_removed(): void
    {
        $this->end();

        $member = $this->member->fresh();
        $this->assertNull($member->two_factor_secret);
        $this->assertNull($member->two_factor_recovery_codes);
        $this->assertNull($member->two_factor_confirmed_at);
        $this->assertFalse($member->hasEnabledTwoFactorAuthentication());
    }

    public function test_every_session_row_of_the_member_is_deleted_and_others_stay(): void
    {
        config(['session.driver' => 'database']);
        $row = fn (string $id, ?int $userId) => ['id' => $id, 'user_id' => $userId, 'payload' => '', 'last_activity' => now()->getTimestamp()];
        DB::table('sessions')->insert([$row('m-1', $this->member->id), $row('m-2', $this->member->id), $row('a-1', $this->admin->id), $row('guest', null)]);

        app(EndMembership::class)($this->admin, $this->member);

        $this->assertEqualsCanonicalizing(['a-1', 'guest'], DB::table('sessions')->pluck('id')->all());
    }

    public function test_an_open_session_becomes_a_guest_at_the_next_click(): void
    {
        $member = User::factory()->create(['password' => 'the-password-2026']);
        $this->post('/members/sign-in', ['email' => $member->email, 'password' => 'the-password-2026'])->assertRedirect();
        $this->get('/members')->assertOk();
        $deviceB = session()->all();

        app(EndMembership::class)($this->admin, $member);

        $this->app['auth']->forgetGuards();
        session()->flush();
        session()->put($deviceB);
        $this->get('/members')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_a_remember_me_cookie_no_longer_works(): void
    {
        $member = User::factory()->create(['remember_token' => 'known-remember-token']);
        $cookie = Auth::guard()->getRecallerName();
        $value = $member->id.'|known-remember-token|'.$member->password;

        $this->withCookie($cookie, $value)->get('/members')->assertOk();

        $this->app['auth']->forgetGuards();
        app(EndMembership::class)($this->admin, $member);
        $this->app['auth']->forgetGuards();
        session()->flush();

        $this->withCookie($cookie, $value)->get('/members')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_the_ended_member_cannot_sign_in_with_the_old_password(): void
    {
        $this->end();

        $this->post('/members/sign-in', ['email' => 'lukas.brandt@uni-example.test', 'password' => 'password'])->assertSessionHasErrors();
        $this->post('/members/sign-in', ['email' => 'ended-'.$this->member->id.'@members.invalid', 'password' => 'password'])->assertSessionHasErrors();
        $this->assertGuest();
    }

    public function test_the_ended_member_cannot_reset_the_password(): void
    {
        $token = Password::broker()->createToken($this->member);
        $this->end();
        Mail::fake();

        $this->post('/members/forgot-password', ['email' => 'lukas.brandt@uni-example.test'])->assertRedirect();
        $this->post('/members/reset-password', [
            'token' => $token, 'email' => 'lukas.brandt@uni-example.test',
            'password' => 'A-new-password-2026', 'password_confirmation' => 'A-new-password-2026',
        ])->assertSessionHasErrors();
        $this->post('/members/reset-password', [
            'token' => $token, 'email' => 'ended-'.$this->member->id.'@members.invalid',
            'password' => 'A-new-password-2026', 'password_confirmation' => 'A-new-password-2026',
        ])->assertSessionHasErrors();

        Mail::assertNothingSent();
        $this->assertNull(DB::table('password_reset_tokens')->first());
    }

    public function test_the_ended_member_is_gone_from_the_directory_and_their_page_answers_404(): void
    {
        $viewer = User::factory()->create(['slug' => 'viewer-one']);
        $this->member->forceFill(['membership_end_requested_at' => null])->save();
        $this->actingAs($viewer)->get('/members/directory')->assertOk()->assertSee('Lukas Brandt');
        $this->actingAs($viewer)->get('/members/lukas-brandt')->assertOk();

        // R1-72: gone as soon as the member asked for it, before an admin confirms the ending.
        $this->member->forceFill(['membership_end_requested_at' => now()])->save();
        $this->actingAs($viewer)->get('/members/directory')->assertOk()->assertDontSee('Lukas')->assertDontSee('Brandt');
        $this->actingAs($viewer)->get('/members/lukas-brandt')->assertNotFound();

        $this->end();

        $this->actingAs($viewer)->get('/members/directory')->assertOk()->assertDontSee('Lukas')->assertDontSee('Brandt');
        $this->actingAs($viewer)->get('/members/lukas-brandt')->assertNotFound();
        $this->actingAs($viewer)->get('/members/ended-'.$this->member->id)->assertNotFound();
    }

    public function test_the_ended_member_is_gone_from_the_member_export(): void
    {
        $this->end();

        $csv = $this->fresh()->actingAs($this->admin)->post('/admin/members/export')->assertOk()->streamedContent();

        $this->assertStringContainsString('Admin', $csv);
        $this->assertStringNotContainsString('Brandt', $csv);
        $this->assertStringNotContainsString('Nordfjord', $csv);
        $this->assertStringNotContainsString('members.invalid', $csv);
        $this->assertSame(2, count(array_filter(explode("\n", trim($csv)))));
    }

    public function test_the_ended_member_cannot_be_written_to_and_cannot_write(): void
    {
        Mail::fake();
        $viewer = User::factory()->create(['slug' => 'viewer-one']);
        $this->end();

        $this->actingAs($viewer)->post('/members/lukas-brandt/contact', ['contact_message' => 'Hello'])->assertNotFound();
        $this->app['auth']->forgetGuards();
        session()->flush();
        $this->actingAs($this->member->fresh())->post('/members/viewer-one/contact', ['contact_message' => 'Hello'])->assertForbidden();
        $viewer->forceFill(['listed_in_directory' => true])->save();
        $this->actingAs($this->member->fresh())->post('/members/viewer-one/contact', ['contact_message' => 'Hello'])->assertForbidden();

        Mail::assertNothingSent();
    }

    public function test_the_ended_member_is_left_out_of_every_count(): void
    {
        $this->end();

        $this->actingAs($this->admin)->get('/admin')->assertOk()
            ->assertSee('<b>1</b><span>Members</span>', false)
            ->assertDontSee('end a membership');
        $this->actingAs($this->admin)->get('/admin/members')->assertOk()->assertSee('<span>1 members</span>', false);
    }

    public function test_the_ended_members_admin_page_answers_404(): void
    {
        $this->end();

        $this->fresh()->actingAs($this->admin)->get('/admin/members/'.$this->member->id)->assertNotFound();
        $this->fresh()->actingAs($this->admin)->get($this->url())->assertNotFound();
        $this->fresh()->actingAs($this->admin)->delete($this->url(null, '/end-request'))->assertNotFound();
    }

    public function test_the_decided_list_shows_a_member_who_has_since_left(): void
    {
        (new MembershipDecision)->forceFill([
            'application_id' => 1, 'decision' => MembershipDecision::APPROVED, 'decided_by' => $this->admin->id,
            'member_id' => $this->member->id, 'applied_at' => now()->subDays(2)->toDateString(), 'agreed_at' => now()->subDays(2),
        ])->save();
        $this->actingAs($this->admin)->get('/admin/members')->assertSee('Lukas Brandt');

        $this->end();

        $this->actingAs($this->admin)->get('/admin/members')->assertSee('A member who has since left')->assertDontSee('Lukas');
        $decision = MembershipDecision::sole();
        $this->assertSame($this->member->id, $decision->member_id);
        $this->assertSame($this->admin->id, $decision->decided_by);
        $this->assertNotNull($decision->applied_at);
        $this->assertNotNull($decision->agreed_at);
    }

    public function test_the_log_line_holds_ids_only(): void
    {
        $this->end();

        $log = MemberAdminLog::sole();
        $this->assertSame('membership_ended', $log->action);
        $this->assertSame($this->admin->id, $log->actor_id);
        $this->assertSame($this->member->id, $log->member_id);
        $this->assertNull($log->role);
        $this->assertNull($log->detail);
    }

    public function test_no_e_mail_is_sent_when_ending(): void
    {
        Mail::fake();

        $this->end();

        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_a_member_holding_admin_cannot_be_ended(): void
    {
        $other = User::factory()->withRoles(Role::Admin)->create(['first_name' => 'Otto']);

        $this->fresh()->actingAs($this->admin)->post($this->url($other))
            ->assertRedirect('/admin/members/'.$other->id)
            ->assertSessionHasErrors(['end' => 'Give the role to someone else first.']);

        $this->assertTrue($other->fresh()->isApproved());
        $this->assertSame('Otto', $other->fresh()->first_name);
        $this->assertTrue($other->fresh()->hasRole(Role::Admin));
        $this->assertSame(0, MemberAdminLog::count());
    }

    public function test_the_final_editor_cannot_be_ended(): void
    {
        $editor = User::factory()->withRoles(Role::FinalEditor)->create(['first_name' => 'Fiona']);

        $this->fresh()->actingAs($this->admin)->post($this->url($editor))->assertSessionHasErrors(['end' => 'Give the role to someone else first.']);

        $this->assertTrue($editor->fresh()->isApproved());
        $this->assertSame('Fiona', $editor->fresh()->first_name);
        $this->assertTrue($editor->fresh()->hasRole(Role::FinalEditor));
        $this->assertSame(0, MemberAdminLog::count());
    }

    public function test_the_last_admin_cannot_end_their_own_membership(): void
    {
        $this->fresh()->actingAs($this->admin)->post($this->url($this->admin))->assertSessionHasErrors(['end' => 'Give the role to someone else first.']);

        $this->assertTrue($this->admin->fresh()->isApproved());
        $this->assertTrue($this->admin->fresh()->hasRole(Role::Admin));
        $this->assertSame('Ann', $this->admin->fresh()->first_name);
        $this->assertSame(0, MemberAdminLog::count());
    }

    public function test_the_page_shows_the_role_message_instead_of_the_button_for_an_admin_or_final_editor(): void
    {
        $editor = User::factory()->withRoles(Role::FinalEditor)->create();
        $other = User::factory()->withRoles(Role::Admin)->create();

        foreach ([$this->admin, $editor, $other] as $person) {
            $this->fresh()->actingAs($this->admin)->get('/admin/members/'.$person->id)->assertOk()
                ->assertSee('Give the role to someone else first.')
                ->assertDontSee('For a member who has left: by the request on the platform, or by letter or e-mail to the board.')
                ->assertDontSee('/end"', false);
            $this->fresh()->actingAs($this->admin)->get($this->url($person))->assertOk()
                ->assertSee('Give the role to someone else first.')
                ->assertDontSee('End this membership?');
        }
    }

    public function test_the_member_page_shows_the_card_and_the_link_for_a_plain_member(): void
    {
        $this->actingAs($this->admin)->get('/admin/members/'.$this->member->id)->assertOk()
            ->assertSee('End of membership')
            ->assertSee('For a member who has left: by the request on the platform, or by letter or e-mail to the board.')
            ->assertSee('href="'.url($this->url()).'"', false)
            ->assertSee('Mark as handled')
            ->assertSee('Only if the request was sent by mistake and the member withdrew it at once. The membership continues.');
    }

    public function test_ending_twice_answers_404_and_logs_once(): void
    {
        $this->end();

        $this->fresh()->actingAs($this->admin)->post($this->url())->assertNotFound();
        $this->assertSame(1, MemberAdminLog::count());

        $this->expectExceptionMessage('This membership has already ended.');
        app(EndMembership::class)($this->admin, $this->member->fresh());
    }

    public function test_a_failure_halfway_changes_nothing(): void
    {
        $this->member->giveRole(Role::Editor);
        $before = (array) DB::table('users')->find($this->member->id);
        Event::listen('eloquent.creating: '.MemberAdminLog::class, fn () => throw new \RuntimeException('log failed'));

        try {
            app(EndMembership::class)($this->admin, $this->member);
            $this->fail('The failure should have been thrown.');
        } catch (\RuntimeException $e) {
            $this->assertSame('log failed', $e->getMessage());
        }

        $this->assertSame($before, (array) DB::table('users')->find($this->member->id));
        $this->assertSame(2, DB::table('user_roles')->where('user_id', $this->member->id)->count());
        $this->assertSame(0, MemberAdminLog::count());
    }

    public function test_without_a_fresh_password_check_the_page_asks_for_the_password_first(): void
    {
        $stale = $this->withSession(['auth.password_confirmed_at' => now()->subMinutes(16)->unix()]);

        $stale->actingAs($this->admin)->get($this->url())->assertRedirect('/members/confirm-password');
        $this->withSession(['auth.password_confirmed_at' => now()->subMinutes(16)->unix()])->actingAs($this->admin)->post($this->url())->assertRedirect('/members/confirm-password');

        $this->assertTrue($this->member->fresh()->isApproved());
        $this->assertSame('Lukas', $this->member->fresh()->first_name);
        $this->assertSame(0, MemberAdminLog::count());
    }

    public function test_a_plain_member_is_refused_with_403_on_both_addresses(): void
    {
        $this->fresh()->actingAs(User::factory()->create())->get($this->url())->assertForbidden();
        $this->fresh()->actingAs(User::factory()->create())->post($this->url())->assertForbidden();
        $this->assertTrue($this->member->fresh()->isApproved());
    }

    public function test_an_editor_is_refused_with_403_on_both_addresses(): void
    {
        $editor = User::factory()->withRoles(Role::Editor)->create();

        $this->fresh()->actingAs($editor)->get($this->url())->assertForbidden();
        $this->fresh()->actingAs($editor)->post($this->url())->assertForbidden();
        $this->assertTrue($this->member->fresh()->isApproved());
    }

    public function test_an_editor_cannot_remove_a_volunteer_entry_through_the_end_address(): void
    {
        $editor = User::factory()->withRoles(Role::Editor)->create();
        $entry = TeamMember::create(['group' => 'governance', 'name' => 'Lukas Brandt', 'role_title' => 'Volunteer (example)']);
        $entry->forceFill(['user_id' => $this->member->id])->save();

        $this->fresh()->actingAs($editor)->post($this->url())->assertForbidden();

        $this->assertSame($this->member->id, $entry->fresh()->user_id);
        $this->assertSame(0, ContentLog::count());
    }

    public function test_every_role_without_admin_is_refused_with_403_on_both_addresses(): void
    {
        foreach (Role::cases() as $role) {
            if ($role === Role::Admin) {
                continue;
            }
            // Team roles open the admin area but do not manage members.
            $user = User::factory()->withRoles($role)->create();
            $this->fresh()->actingAs($user)->get($this->url())->assertForbidden();
            $this->fresh()->actingAs($user)->post($this->url())->assertForbidden();
        }

        $this->assertTrue($this->member->fresh()->isApproved());
        $this->assertSame(0, MemberAdminLog::count());
    }

    public function test_a_guest_is_sent_to_sign_in_from_both_addresses(): void
    {
        $this->get($this->url())->assertRedirect('/members/sign-in');
        $this->post($this->url())->assertRedirect('/members/sign-in');
        $this->assertTrue($this->member->fresh()->isApproved());
    }

    public function test_an_admin_without_two_factor_is_sent_to_setup(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->withoutTwoFactor()->create();

        $this->fresh()->actingAs($admin)->get($this->url())->assertRedirect('/members/two-factor');
        $this->fresh()->actingAs($admin)->post($this->url())->assertRedirect('/members/two-factor');
        $this->assertTrue($this->member->fresh()->isApproved());
    }

    public function test_an_unknown_or_unapproved_member_answers_404(): void
    {
        $applicant = User::factory()->unapproved()->create();

        foreach ([$this->url($applicant), '/admin/members/999999/end'] as $url) {
            $this->fresh()->actingAs($this->admin)->get($url)->assertNotFound();
            $this->fresh()->actingAs($this->admin)->post($url)->assertNotFound();
        }
        $this->assertSame(0, MemberAdminLog::count());
    }

    private function listFile(): string
    {
        return is_file(config('ern.erasure_list')) ? (string) file_get_contents(config('ern.erasure_list')) : '';
    }

    private function assertNotEnded(): void
    {
        $this->assertNull($this->member->fresh()->membership_ended_at);
        $this->assertSame('Lukas', $this->member->fresh()->first_name);
        $this->assertSame(0, MemberAdminLog::where('action', MemberAdminLog::MEMBERSHIP_ENDED)->count());
    }

    public function test_ending_a_membership_writes_one_line_to_the_list(): void
    {
        $this->travelTo(now('UTC')->addDay()->setTime(12, 0));
        $hash = (new ErasureList)->hash($this->member);

        $this->end();

        $lines = explode("\n", rtrim($this->listFile()));
        $this->assertCount(2, $lines);
        $this->assertSame($hash.' '.now(config('ern.event_timezone'))->format('Y-m-d'), $lines[1]);
    }

    public function test_the_list_day_and_the_board_term_day_agree_near_midnight(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-13 23:30:00', 'UTC'));
        $board = TeamMember::create(['group' => 'board', 'name' => 'Lukas Brandt', 'role_title' => 'Treasurer', 'term_from' => '2024-01-01']);
        $board->forceFill(['user_id' => $this->member->id])->save();
        $hash = (new ErasureList)->hash($this->member);

        $this->end();

        $lines = explode("\n", rtrim($this->listFile()));
        $this->assertSame($hash.' 2026-12-14', $lines[1]);
        $this->assertSame('2026-12-14', $board->fresh()->term_until->toDateString());
    }

    public function test_a_wrong_erasure_key_refuses_the_ending_and_changes_nothing(): void
    {
        (new ErasureList)->append(User::factory()->create(), now());
        $before = $this->listFile();
        config(['ern.erasure_key' => str_repeat('z', 40)]);

        $this->fresh()->actingAs($this->admin)->post($this->url())->assertSessionHasErrors();

        $this->assertStringContainsString("The erasure key does not match the list. Put back ERN_ERASURE_KEY from the key holders' copy first.", collect(session('errors')?->all())->implode(' '));
        $this->assertNotEnded();
        $this->assertSame($before, $this->listFile());
    }

    public function test_a_missing_erasure_key_refuses_the_ending_and_changes_nothing(): void
    {
        config(['ern.erasure_key' => '']);

        $this->fresh()->actingAs($this->admin)->post($this->url())->assertSessionHasErrors();

        $this->assertStringContainsString('The erasure key is missing.', collect(session('errors')?->all())->implode(' '));
        $this->assertNotEnded();
        $this->assertSame('', $this->listFile());
    }

    public function test_a_list_that_cannot_be_written_rolls_the_ending_back(): void
    {
        $this->app->instance(ErasureList::class, new class extends ErasureList
        {
            public function append(User $member, CarbonInterface $at, array $applications = []): void
            {
                throw new ErasureListException('The list of ended memberships could not be written. Nothing was changed.');
            }
        });

        $this->fresh()->actingAs($this->admin)->post($this->url())->assertSessionHasErrors();

        $this->assertNotEnded();
        // A withdrawal of a line that was never written may be on the list. It removes nothing.
        $this->assertSame([], (new ErasureList)->entries());
    }

    public function test_a_failure_after_the_line_was_written_withdraws_it(): void
    {
        $this->app->instance(ErasureList::class, new class extends ErasureList
        {
            public function append(User $member, CarbonInterface $at, array $applications = []): void
            {
                parent::append($member, $at, $applications);
                throw new \RuntimeException('the commit failed');
            }
        });

        // Approved from an application: its line is withdrawn too (R1-65).
        (new MembershipDecision)->forceFill(['application_id' => 7, 'decision' => MembershipDecision::APPROVED, 'decided_by' => $this->admin->id,
            'member_id' => $this->member->id, 'applied_at' => '2027-01-05', 'agreed_at' => '2027-01-05 08:09:10'])->save();

        try {
            app(EndMembership::class)($this->admin, $this->member);
            $this->fail('The failure must reach the caller.');
        } catch (\RuntimeException $e) {
            $this->assertSame('the commit failed', $e->getMessage());
        }

        $this->assertNotEnded();
        $lines = explode("\n", rtrim($this->listFile()));
        $this->assertCount(5, $lines);
        $this->assertStringEndsWith(' withdrawn', $lines[3]);
        $this->assertStringEndsWith(' withdrawn', $lines[4]);
        $this->assertSame([], (new ErasureList)->entries());
    }

    public function test_an_ending_that_reached_the_database_keeps_its_line_when_the_commit_reports_an_error(): void
    {
        $this->app->instance(ErasureList::class, new class extends ErasureList
        {
            public function append(User $member, CarbonInterface $at, array $applications = []): void
            {
                parent::append($member, $at, $applications);
                // The ending is written to the row inside the transaction. The error comes after the commit.
                DB::afterCommit(fn () => throw new \RuntimeException('error after the commit'));
            }
        });

        try {
            app(EndMembership::class)($this->admin, $this->member);
        } catch (\RuntimeException) {
        }

        // Whether or not the test's own transaction lets the callback run, the list must agree with the row.
        $ended = $this->member->fresh()->membership_ended_at !== null;
        $entries = (new ErasureList)->entries();
        $this->assertSame($ended, $entries !== []);
        $this->assertStringNotContainsString('withdrawn', $this->listFile());
    }

    public function test_a_line_is_only_withdrawn_when_the_row_is_not_ended(): void
    {
        $check = new \ReflectionMethod(EndMembership::class, 'notEnded');
        $service = app(EndMembership::class);

        $this->assertTrue($check->invoke($service, $this->member->id));

        $this->member->forceFill(['membership_ended_at' => now()])->save();
        $this->assertFalse($check->invoke($service, $this->member->id));
    }
}
