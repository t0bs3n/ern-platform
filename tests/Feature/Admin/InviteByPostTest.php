<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\Assembly;
use App\Models\MemberAdminLog;
use App\Models\MemberMailing;
use App\Models\MemberMailingFailure;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R8-04: the admin switch, the list "Invite in writing" and who may reach them. */
class InviteByPostTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        // The invitation tests use fixed dates around 10 December 2026; the clock is fixed before them so that
        // members created here count as approved before the invitation went out, whatever today is.
        $this->travelTo('2026-12-09 12:00:00');
        $this->admin = User::factory()->withRoles(Role::Admin)->create(['first_name' => 'Ann', 'last_name' => 'Admin']);
        $this->member = User::factory()->create(['first_name' => 'Lukas', 'last_name' => 'Brandt', 'email' => 'lukas.brandt@example.test', 'institution' => 'Nordfjord University (example)']);
    }

    private function url(?User $member = null): string
    {
        return '/admin/members/'.($member ?? $this->member)->id.'/by-post';
    }

    private function fresh(): static
    {
        return $this->withSession(['auth.password_confirmed_at' => now()->unix()]);
    }

    private function save(array $data, ?User $member = null): TestResponse
    {
        return $this->fresh()->actingAs($this->admin)->put($this->url($member), $data);
    }

    public function test_an_admin_switches_it_on_and_off_with_log_lines(): void
    {
        $this->freezeTime();

        $this->save(['invite_by_post' => '1'])->assertRedirect('/admin/members/'.$this->member->id)->assertSessionHas('status', 'Invitation choice saved.');

        $member = $this->member->fresh();
        $this->assertTrue($member->invite_by_post);
        $this->assertSame(now()->toDateTimeString(), $member->invite_by_post_at->toDateTimeString());
        $on = MemberAdminLog::where('action', MemberAdminLog::BY_POST_ON)->sole();
        $this->assertSame([$this->admin->id, $this->member->id], [$on->actor_id, $on->member_id]);

        $this->save([])->assertSessionHas('status', 'Invitation choice saved.');

        $member = $this->member->fresh();
        $this->assertFalse($member->invite_by_post);
        $this->assertNull($member->invite_by_post_at);
        $off = MemberAdminLog::where('action', MemberAdminLog::BY_POST_OFF)->sole();
        $this->assertSame([$this->admin->id, $this->member->id], [$off->actor_id, $off->member_id]);
    }

    public function test_the_admin_switch_writes_no_line_without_a_change_and_keeps_the_time(): void
    {
        $this->member->forceFill(['invite_by_post' => true, 'invite_by_post_at' => '2026-11-03 09:00:00'])->save();

        $this->save(['invite_by_post' => '1'])->assertSessionHas('status', 'Invitation choice saved.');
        $this->assertSame('2026-11-03', $this->member->fresh()->invite_by_post_at->toDateString());

        $other = User::factory()->create();
        $this->save([], $other)->assertSessionHas('status', 'Invitation choice saved.');

        $this->assertDatabaseCount('member_admin_log', 0);
    }

    public function test_the_member_page_shows_the_card_with_the_state(): void
    {
        $this->actingAs($this->admin)->get('/admin/members/'.$this->member->id)->assertOk()
            ->assertSee('General Assembly')
            ->assertSee('Send assembly invitations by post, not by e-mail')
            ->assertSee('Only for a member who excluded e-mail by letter or e-mail to the board, or whose address the mail server refuses.')
            ->assertSee('Save the invitation choice')
            ->assertSee('Off.');

        $this->member->forceFill(['invite_by_post' => true, 'invite_by_post_at' => '2026-11-03 09:00:00'])->save();
        $page = $this->actingAs($this->admin)->get('/admin/members/'.$this->member->id)->assertOk()->assertSee('On since 3 November 2026.');
        $this->assertMatchesRegularExpression('/name="invite_by_post"[^>]*checked/', $page->getContent());
    }

    public function test_saving_asks_for_the_password_after_15_minutes_and_changes_nothing(): void
    {
        $this->freezeTime();

        $this->withSession(['auth.password_confirmed_at' => now()->subMinutes(16)->unix()])->actingAs($this->admin)
            ->put($this->url(), ['invite_by_post' => '1'])->assertRedirect('/members/confirm-password');

        $this->assertFalse($this->member->fresh()->invite_by_post);
        $this->assertDatabaseCount('member_admin_log', 0);

        $this->withSession(['auth.password_confirmed_at' => now()->subMinutes(14)->unix()])->actingAs($this->admin)
            ->put($this->url(), ['invite_by_post' => '1'])->assertSessionHas('status', 'Invitation choice saved.');
        $this->assertTrue($this->member->fresh()->invite_by_post);
    }

    public function test_an_ended_unapproved_or_unknown_member_answers_404_and_changes_nothing(): void
    {
        $ended = User::factory()->create();
        $ended->forceFill(['membership_ended_at' => now(), 'approved_at' => null])->save();
        $unapproved = User::factory()->unapproved()->create();

        $this->save(['invite_by_post' => '1'], $ended)->assertNotFound();
        $this->save(['invite_by_post' => '1'], $unapproved)->assertNotFound();
        $this->fresh()->actingAs($this->admin)->put('/admin/members/999999/by-post', ['invite_by_post' => '1'])->assertNotFound();

        $this->assertFalse($ended->fresh()->invite_by_post);
        $this->assertFalse($unapproved->fresh()->invite_by_post);
        $this->assertDatabaseCount('member_admin_log', 0);
    }

    public function test_the_list_shows_exactly_the_members_with_the_switch(): void
    {
        User::factory()->byPost()->ordinary()->create(['first_name' => 'Emma', 'last_name' => 'Visser', 'approved_at' => '2025-03-04 10:00:00', 'invite_by_post_at' => '2026-11-03 09:00:00']);
        User::factory()->byPost()->extraordinary()->honorary()->create(['first_name' => 'Aiko', 'last_name' => 'Abe', 'invite_by_post_at' => '2026-12-01 09:00:00']);
        User::factory()->byPost()->create(['first_name' => 'Zed', 'last_name' => 'Zimmer', 'invite_by_post_at' => '2026-12-02 09:00:00']);
        // Not on the list: no switch, not approved, and an ended one with the flag still set.
        User::factory()->create(['first_name' => 'Nora', 'last_name' => 'Nope']);
        User::factory()->byPost()->unapproved()->create(['first_name' => 'Una', 'last_name' => 'Unapproved']);
        $ended = User::factory()->byPost()->create(['first_name' => 'Edda', 'last_name' => 'Ended']);
        $ended->forceFill(['membership_ended_at' => now(), 'approved_at' => null])->save();

        $page = $this->actingAs($this->admin)->get('/admin/members/by-post')->assertOk()
            ->assertSee('Invite in writing')
            ->assertSee('Abe')->assertSee('Visser')->assertSee('Zimmer')
            ->assertSee('4 March 2025')
            ->assertSee('since 3 November 2026')
            ->assertSee('Extraordinary, honorary')
            ->assertSee('Not set')
            ->assertDontSee('Nope')->assertDontSee('Unapproved')->assertDontSee('Ended')->assertDontSee('Brandt');

        $page->assertSeeInOrder(['Abe', 'Visser', 'Zimmer']);
        $this->assertStringContainsString('href="'.url('/admin/members/'.User::where('last_name', 'Visser')->value('id')).'"', $page->getContent());
    }

    public function test_the_list_shows_the_line_on_top_and_the_empty_state(): void
    {
        $this->actingAs($this->admin)->get('/admin/members/by-post')->assertOk()
            ->assertSee('These members get no invitation e-mail. Invite them by letter. 14 whole days must lie between the day you post the letters and the assembly.')
            ->assertSee('No member has asked for invitations by post.');
    }

    public function test_the_list_is_not_cut_off_after_fifty_members(): void
    {
        User::factory()->byPost()->count(55)->create();

        $html = $this->actingAs($this->admin)->get('/admin/members/by-post')->getContent();

        $this->assertSame(55, substr_count($html, '<td><a class="x-link" href="'.url('/admin/members/')));
    }

    public function test_the_members_tab_links_to_the_list_with_the_count(): void
    {
        $this->actingAs($this->admin)->get('/admin/members')->assertOk()
            ->assertSee('Invite in writing (0)')->assertSee('href="'.url('/admin/members/by-post').'"', false);

        User::factory()->byPost()->count(2)->create();
        User::factory()->byPost()->unapproved()->create();
        $ended = User::factory()->byPost()->create();
        $ended->forceFill(['membership_ended_at' => now(), 'approved_at' => null])->save();

        $this->actingAs($this->admin)->get('/admin/members')->assertOk()->assertSee('Invite in writing (2)');
    }

    public function test_the_list_shows_no_e_mail_address(): void
    {
        $this->member->forceFill(['invite_by_post' => true, 'invite_by_post_at' => now()])->save();

        $this->actingAs($this->admin)->get('/admin/members/by-post')->assertOk()->assertSee('Brandt')
            ->assertDontSee('lukas.brandt@example.test')->assertDontSee('@example.test')->assertDontSee('Nordfjord');
    }

    public function test_the_log_lines_hold_no_name_or_address(): void
    {
        $this->save(['invite_by_post' => '1']);
        $this->save([]);

        $raw = json_encode(MemberAdminLog::all()->map->getAttributes()->all());
        foreach (['Lukas', 'Brandt', 'lukas.brandt', 'Nordfjord', '@'] as $never) {
            $this->assertStringNotContainsString($never, $raw);
        }
    }

    public function test_the_log_list_describes_the_two_new_lines(): void
    {
        MemberAdminLog::write(MemberAdminLog::BY_POST_ON, $this->admin->id, $this->member->id);
        MemberAdminLog::write(MemberAdminLog::BY_POST_OFF, null, $this->member->id);

        $this->actingAs($this->admin)->get('/admin/system/logs/members')->assertOk()
            ->assertSee('Switched on assembly invitations by post for')
            ->assertSee('Switched off assembly invitations by post for');
    }

    /** @return array<string, array{string, string}> */
    public static function addresses(): array
    {
        return ['list' => ['get', '/admin/members/by-post'], 'switch' => ['put', '/admin/members/%d/by-post']];
    }

    #[DataProvider('addresses')]
    public function test_an_admin_passes(string $method, string $url): void
    {
        $this->fresh()->actingAs($this->admin)->{$method}(sprintf($url, $this->member->id), ['invite_by_post' => '1'])->assertStatus($method === 'get' ? 200 : 302);
    }

    #[DataProvider('addresses')]
    public function test_a_guest_is_sent_to_sign_in(string $method, string $url): void
    {
        $this->{$method}(sprintf($url, $this->member->id), ['invite_by_post' => '1'])->assertRedirect('/members/sign-in');

        $this->assertFalse($this->member->fresh()->invite_by_post);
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
    public function test_a_member_an_editor_a_lecture_team_member_a_database_lead_and_the_conference_team_are_refused_with_403(array $roles): void
    {
        $user = User::factory()->withRoles(...$roles)->create();

        $this->fresh()->actingAs($user)->get('/admin/members/by-post')->assertForbidden();
        $this->fresh()->actingAs($user)->put($this->url(), ['invite_by_post' => '1'])->assertForbidden();
        // An old password check: the gate answers first, never the password page.
        $this->freezeTime();
        $this->withSession(['auth.password_confirmed_at' => now()->subMinutes(60)->unix()])->actingAs($user)
            ->put($this->url(), ['invite_by_post' => '1'])->assertForbidden();

        $this->assertFalse($this->member->fresh()->invite_by_post);
        $this->assertDatabaseCount('member_admin_log', 0);
    }

    public function test_an_unapproved_admin_is_refused(): void
    {
        $this->admin->forceFill(['approved_at' => null])->save();

        $this->save(['invite_by_post' => '1'])->assertForbidden();
        $this->actingAs($this->admin)->get('/admin/members/by-post')->assertForbidden();

        $this->assertFalse($this->member->fresh()->invite_by_post);
    }

    public function test_the_card_is_not_shown_without_the_gate(): void
    {
        $user = User::factory()->withRoles(Role::Editor)->create();

        $this->actingAs($user)->get('/admin/members/'.$this->member->id)->assertForbidden();
    }

    /** An assembly with its invitation. @param  array<string, mixed>  $mailing @return array{Assembly, MemberMailing} */
    private function invitation(string $status = Assembly::INVITED, array $mailing = [], string $title = 'Invented assembly'): array
    {
        $assembly = (new Assembly)->forceFill(['title' => $title, 'format' => 'online', 'timezone' => 'Europe/Berlin', 'starts_at' => '2027-03-12 17:00:00',
            'video_link' => 'https://video.example.test/room', 'agenda' => 'One', 'status' => $status]);
        $assembly->save();
        $row = (new MemberMailing)->fill(['subject' => 'Invitation', 'body' => ''])->forceFill($mailing + ['kind' => 'invitation', 'assembly_id' => $assembly->id, 'status' => MemberMailing::SENT, 'finished_at' => '2026-12-10 10:00:00']);
        $row->save();
        $assembly->forceFill(['invitation_mailing_id' => $row->id])->save();

        return [$assembly, $row];
    }

    public function test_each_invited_assembly_has_a_section_with_names_by_post_and_unusable_and_joined_later_without_addresses(): void
    {
        [$assembly, $mailing] = $this->invitation();
        $post = User::factory()->create(['first_name' => 'Pia', 'last_name' => 'Postal', 'email' => 'pia.postal@example.test']);
        $bad = User::factory()->create(['first_name' => 'Ulla', 'last_name' => 'Unusable', 'email' => 'ulla.unusable@example.test']);
        $late = User::factory()->create(['first_name' => 'Lena', 'last_name' => 'Latecomer', 'email' => 'lena.late@example.test', 'approved_at' => '2026-12-11 08:00:00']);
        $early = User::factory()->create(['first_name' => 'Emil', 'last_name' => 'Early', 'approved_at' => '2026-12-01 08:00:00']);
        MemberMailingFailure::query()->insertOrIgnore(['mailing_id' => $mailing->id, 'user_id' => $post->id, 'reason' => 'by_post']);
        MemberMailingFailure::query()->insertOrIgnore(['mailing_id' => $mailing->id, 'user_id' => $bad->id, 'reason' => 'unusable']);

        $page = $this->actingAs($this->admin)->get('/admin/members/by-post')->assertOk()
            ->assertSee('Invented assembly, 12 March 2027')
            ->assertSee('Invite by letter (1):')
            ->assertSee('The e-mail could not be sent, or the mail server did not confirm it (1):')
            ->assertSee('Joined after the invitation went out (1):')
            ->assertSee('Pia Postal')->assertSee('Ulla Unusable')->assertSee('Lena Latecomer')
            ->assertDontSee('Emil Early')
            ->assertDontSee('The invitation is still going out.')
            ->assertSee('href="'.route('admin.members.show', $late).'"', false);
        $this->assertStringNotContainsString('@example.test', $page->getContent());
        $this->assertStringNotContainsString($early->email, $page->getContent());
    }

    public function test_empty_parts_say_nobody_and_a_sending_invitation_says_the_list_grows(): void
    {
        $this->invitation(Assembly::INVITED, ['status' => MemberMailing::SENDING, 'finished_at' => null]);

        $page = $this->actingAs($this->admin)->get('/admin/members/by-post')->assertOk()
            ->assertSee('Invite by letter (0):')
            ->assertSee('The invitation is still going out. This list grows until it is finished.')
            ->assertDontSee('Joined after the invitation went out');
        $this->assertSame(2, substr_count($page->getContent(), 'Nobody.'));
    }

    public function test_members_who_sent_end_my_membership_are_not_listed(): void
    {
        [, $mailing] = $this->invitation();
        $leaving = User::factory()->create(['first_name' => 'Lea', 'last_name' => 'Leaving', 'invite_by_post' => true, 'invite_by_post_at' => now(), 'membership_end_requested_at' => now()]);
        $stays = User::factory()->create(['first_name' => 'Sam', 'last_name' => 'Staying', 'invite_by_post' => true, 'invite_by_post_at' => now()]);
        MemberMailingFailure::query()->insertOrIgnore(['mailing_id' => $mailing->id, 'user_id' => $stays->id, 'reason' => 'by_post']);

        $this->actingAs($this->admin)->get('/admin/members/by-post')->assertOk()
            ->assertSee('Sam Staying')->assertDontSee('Lea Leaving');
        $this->actingAs($this->admin)->get('/admin/members')->assertSee('Invite in writing (1)');
    }

    public function test_draft_ended_and_canceled_assemblies_have_no_section(): void
    {
        $this->invitation(Assembly::ENDED, [], 'The ended one');
        $this->invitation(Assembly::CANCELED, [], 'The canceled one');
        $draft = (new Assembly)->forceFill(['title' => 'The draft one', 'format' => 'online', 'timezone' => 'Europe/Berlin', 'starts_at' => '2027-03-12 17:00:00',
            'video_link' => 'https://video.example.test/room', 'agenda' => 'One', 'status' => Assembly::DRAFT]);
        $draft->save();

        $this->actingAs($this->admin)->get('/admin/members/by-post')->assertOk()
            ->assertDontSee('The ended one')->assertDontSee('The canceled one')->assertDontSee('The draft one')
            ->assertDontSee('Invite by letter (');
    }

    public function test_the_last_day_for_the_letters_leaves_14_whole_days(): void
    {
        [$assembly] = $this->invitation();

        // The assembly is on 12 March 2027.
        $this->actingAs($this->admin)->get('/admin/members/by-post')->assertOk()->assertSee('Post the letters by 25 February 2027 at the latest.');
        $this->travelTo('2027-02-25 12:00');
        $this->assertTrue($assembly->fresh()->mayInviteToday());
        $this->travelTo('2027-02-26 12:00');
        $this->assertFalse($assembly->fresh()->mayInviteToday());
    }
}
