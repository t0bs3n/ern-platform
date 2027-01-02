<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Members\ChangeRoles;
use App\Members\MemberListCsv;
use App\Members\MembershipKind;
use App\Models\MemberAdminLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class MemberListAndRightsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        // A fresh password check (R1-28); its own tests are in PasswordConfirmationTest.
        $this->withSession(['auth.password_confirmed_at' => now()->unix()]);
        $this->admin = User::factory()->withRoles(Role::Admin)->create(['first_name' => 'Ann', 'last_name' => 'Admin']);
        $this->member = User::factory()->create([
            'first_name' => 'Lukas', 'last_name' => 'Brandt', 'email' => 'lukas@example.test', 'country' => 'Germany',
            'institution' => 'Rhein University (example)', 'career_stage' => 'Professor',
        ]);
    }

    private function roles(User $user): array
    {
        return $user->fresh()->roles->map(fn ($r) => $r->role->value)->sort()->values()->all();
    }

    /** @return array<string, array{string, string}> */
    public static function addresses(): array
    {
        return [
            'list' => ['get', '/admin/members'],
            'member' => ['get', '/admin/members/{id}'],
            'roles' => ['put', '/admin/members/{id}/roles'],
            'export' => ['post', '/admin/members/export'],
        ];
    }

    #[DataProvider('addresses')]
    public function test_only_admins_get_in(string $method, string $url): void
    {
        $url = str_replace('{id}', (string) $this->member->id, $url);
        $payload = ['roles' => ['admin']];

        $this->{$method}($url, $payload)->assertRedirect('/members/sign-in');
        foreach ([User::factory()->create(), User::factory()->withRoles(Role::Editor)->create(), User::factory()->withRoles(Role::ConferenceTeam)->create()] as $user) {
            $this->actingAs($user)->{$method}($url, $payload)->assertForbidden();
        }
        $unapprovedAdmin = User::factory()->withRoles(Role::Admin)->create();
        $unapprovedAdmin->forceFill(['approved_at' => null])->save();
        $this->actingAs($unapprovedAdmin)->{$method}($url, $payload)->assertForbidden();

        $this->assertSame(['member'], $this->roles($this->member));
        $this->assertDatabaseCount('member_admin_log', 0);
    }

    public function test_the_list_shows_the_mockup_columns_and_no_e_mail(): void
    {
        $this->actingAs($this->admin)->get('/admin/members')->assertOk()
            ->assertSee('Member list')
            ->assertSee('Export the list')
            ->assertSee('<th>Name</th><th>Status</th><th>Country</th><th>Kind</th><th>Role on the platform</th>', false)
            ->assertSee('Lukas Brandt')
            ->assertSee('Professor')
            ->assertSee('Edit rights')
            ->assertSee('2 members')
            ->assertDontSee('lukas@example.test')
            ->assertDontSee('Write to all members');
    }

    public function test_search_finds_by_name_country_and_institution_and_escapes_wildcards(): void
    {
        $see = fn (string $q) => $this->actingAs($this->admin)->get('/admin/members?q='.urlencode($q));

        $see('brandt')->assertSee('Lukas Brandt')->assertSee('1 of 2 members')->assertDontSee('<td>Ann Admin', false);
        $see('germany')->assertSee('Lukas Brandt');
        $see('rhein')->assertSee('Lukas Brandt');
        $see('lukas@example.test')->assertSee('No member found.');
        $see('%')->assertSee('No member found.');
    }

    public function test_the_search_is_kept_when_paging(): void
    {
        User::factory()->count(55)->create(['country' => 'Norway']);

        $page = $this->actingAs($this->admin)->get('/admin/members?q=norway')->assertSee('Next')->getContent();
        $this->assertStringContainsString('q=norway', $page);
    }

    public function test_unapproved_users_are_not_listed_and_answer_404(): void
    {
        $applicant = User::factory()->unapproved()->create(['first_name' => 'Pending']);

        $this->actingAs($this->admin)->get('/admin/members')->assertDontSee('Pending');
        $this->actingAs($this->admin)->get('/admin/members/'.$applicant->id)->assertNotFound();
        $this->actingAs($this->admin)->put('/admin/members/'.$applicant->id.'/roles', ['shown' => $this->roles($applicant), 'roles' => ['admin']])->assertNotFound();
        $this->assertFalse($applicant->fresh()->roles->contains(fn ($r) => $r->role === Role::Admin));
    }

    public function test_an_admin_sees_the_city_on_the_member_page(): void
    {
        $this->member->forceFill(['city' => 'Hamburg'])->save();

        $this->actingAs($this->admin)->get('/admin/members/'.$this->member->id)->assertOk()->assertSeeInOrder(['City', 'Hamburg']);
    }

    public function test_a_request_to_end_the_membership_is_shown(): void
    {
        $this->member->forceFill(['membership_end_requested_at' => '2026-11-20 10:00:00'])->save();

        $this->actingAs($this->admin)->get('/admin/members')->assertSee('Left on 20 November 2026');
        $this->actingAs($this->admin)->get('/admin/members/'.$this->member->id)->assertSee('Left on 20 November 2026');
    }

    public function test_an_admin_gives_and_removes_roles_and_each_change_is_logged(): void
    {
        $this->actingAs($this->admin)->get('/admin/members/'.$this->member->id)->assertOk()
            ->assertSee('Rights of Lukas Brandt')
            ->assertSee('Save the rights')
            ->assertSee('Gives the final result on every submission. One person holds this role.');

        $this->actingAs($this->admin)->put('/admin/members/'.$this->member->id.'/roles', ['shown' => $this->roles($this->member), 'roles' => ['conference_team', 'reviewer']])
            ->assertRedirect('/admin/members/'.$this->member->id)
            ->assertSessionHas('status', 'Rights saved for Lukas Brandt: Member, Reviewer, Conference team.');
        $this->assertSame(['conference_team', 'member', 'reviewer'], $this->roles($this->member));
        $this->assertSame(2, MemberAdminLog::where('action', MemberAdminLog::ROLE_GIVEN)->count());

        $this->actingAs($this->admin)->put('/admin/members/'.$this->member->id.'/roles', ['shown' => $this->roles($this->member), 'roles' => ['reviewer']]);
        $this->assertSame(['member', 'reviewer'], $this->roles($this->member));
        $log = MemberAdminLog::where('action', MemberAdminLog::ROLE_REMOVED)->sole();
        $this->assertSame([$this->admin->id, $this->member->id, 'conference_team'], [$log->actor_id, $log->member_id, $log->role]);
        $this->assertNotNull($log->created_at);

        // Saving the same set again changes and logs nothing.
        $this->actingAs($this->admin)->put('/admin/members/'.$this->member->id.'/roles', ['shown' => $this->roles($this->member), 'roles' => ['reviewer']]);
        $this->assertSame(3, MemberAdminLog::count());
    }

    public function test_the_member_role_always_stays_and_unknown_roles_are_refused(): void
    {
        $this->actingAs($this->admin)->put('/admin/members/'.$this->member->id.'/roles', ['shown' => $this->roles($this->member), 'roles' => []]);
        $this->assertSame(['member'], $this->roles($this->member));

        $this->actingAs($this->admin)->put('/admin/members/'.$this->member->id.'/roles', ['shown' => $this->roles($this->member), 'roles' => ['member', 'member']]);
        $this->assertSame(['member'], $this->roles($this->member));

        $this->actingAs($this->admin)->put('/admin/members/'.$this->member->id.'/roles', ['shown' => $this->roles($this->member), 'roles' => ['emperor']])
            ->assertSessionHasErrors(['roles.0' => 'Choose roles from the list.']);
        $this->assertSame(['member'], $this->roles($this->member));
    }

    public function test_a_role_list_that_is_not_a_list_is_refused(): void
    {
        $this->actingAs($this->admin)->put('/admin/members/'.$this->member->id.'/roles', ['shown' => $this->roles($this->member), 'roles' => 'admin'])
            ->assertSessionHasErrors(['roles' => 'Choose roles from the list.']);
        $this->assertSame(['member'], $this->roles($this->member));
    }

    public function test_giving_the_final_editor_role_when_nobody_holds_it(): void
    {
        $this->actingAs($this->admin)->put('/admin/members/'.$this->member->id.'/roles', ['shown' => $this->roles($this->member), 'roles' => ['final_editor']])
            ->assertSessionHas('status', 'Rights saved for Lukas Brandt: Member, Final editor.');
        $this->assertSame(['final_editor', 'member'], $this->roles($this->member));
    }

    public function test_an_admin_cannot_remove_their_own_admin_role(): void
    {
        User::factory()->withRoles(Role::Admin)->create();

        $this->actingAs($this->admin)->put('/admin/members/'.$this->admin->id.'/roles', ['shown' => $this->roles($this->admin), 'roles' => []])
            ->assertSessionHasErrors(['roles' => 'You cannot remove your own admin role. Ask another admin to do it.']);
        $this->assertContains('admin', $this->roles($this->admin));
    }

    public function test_the_last_admin_cannot_be_removed_but_another_can_while_one_remains(): void
    {
        $second = User::factory()->withRoles(Role::Admin)->create();

        $this->actingAs($this->admin)->put('/admin/members/'.$second->id.'/roles', ['shown' => $this->roles($second), 'roles' => []])->assertSessionHasNoErrors();
        $this->assertNotContains('admin', $this->roles($second));

        // Through the action: the only admin left cannot lose the role. Nobody else is an admin, and only an admin may ask (R1-44).
        try {
            app(ChangeRoles::class)($second->fresh(), $this->admin, []);
            $this->fail('Expected a refusal.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertContains('admin', $this->roles($this->admin));
    }

    public function test_two_admins_cannot_remove_each_other_one_after_the_other(): void
    {
        $second = User::factory()->withRoles(Role::Admin)->create();

        $this->actingAs($this->admin)->put('/admin/members/'.$second->id.'/roles', ['shown' => $this->roles($second), 'roles' => []]);
        $this->actingAs($second->fresh())->put('/admin/members/'.$this->admin->id.'/roles', ['shown' => $this->roles($this->admin), 'roles' => []])->assertForbidden();

        $this->assertContains('admin', $this->roles($this->admin));
    }

    public function test_the_final_editor_role_moves_to_the_new_holder(): void
    {
        $current = User::factory()->withRoles(Role::FinalEditor)->create(['first_name' => 'Fiona', 'last_name' => 'Final']);

        $this->actingAs($this->admin)->put('/admin/members/'.$this->member->id.'/roles', ['shown' => $this->roles($this->member), 'roles' => ['final_editor', 'admin']])
            ->assertSessionHas('status', 'Rights saved for Lukas Brandt: Member, Final editor, Admin. Final editor was taken from Fiona Final, because one person holds this role.');

        $this->assertSame(['admin', 'final_editor', 'member'], $this->roles($this->member));
        $this->assertSame(['member'], $this->roles($current));
        $this->assertTrue(MemberAdminLog::where(['member_id' => $current->id, 'action' => MemberAdminLog::ROLE_REMOVED, 'role' => 'final_editor'])->exists());
        $this->assertTrue(MemberAdminLog::where(['member_id' => $this->member->id, 'action' => MemberAdminLog::ROLE_GIVEN, 'role' => 'final_editor'])->exists());
    }

    public function test_the_log_holds_no_names_or_addresses_and_survives_deletions(): void
    {
        $this->actingAs($this->admin)->put('/admin/members/'.$this->member->id.'/roles', ['shown' => $this->roles($this->member), 'roles' => ['editor']]);

        $row = json_encode(MemberAdminLog::sole()->getAttributes());
        foreach (['Lukas', 'Brandt', 'lukas@example.test', 'Ann'] as $personal) {
            $this->assertStringNotContainsString($personal, $row);
        }

        $this->member->delete();
        $this->assertNull(MemberAdminLog::sole()->member_id);
        $this->assertSame($this->admin->id, MemberAdminLog::sole()->actor_id);
    }

    public function test_a_removed_role_takes_effect_on_the_next_request(): void
    {
        $editor = User::factory()->withRoles(Role::Editor)->create();
        $this->actingAs($editor)->get('/admin/content')->assertOk();

        $this->actingAs($this->admin)->put('/admin/members/'.$editor->id.'/roles', ['shown' => $this->roles($editor), 'roles' => []]);

        $this->actingAs($editor->fresh())->get('/admin/content')->assertForbidden();
        $this->assertFalse(Gate::forUser($editor->fresh())->allows('edit-content'));
    }

    public function test_the_formula_guard_also_catches_leading_spaces_and_full_width_signs(): void
    {
        foreach (['  =1+1', "\u{3000}+1", "\u{00A0}=1", '＝SUM(A1)', '＋1', '－1', '＠x', "\t=1", "\tabc", "\rabc", "=1\xff"] as $value) {
            $this->assertSame("'".$value, MemberListCsv::safe($value), json_encode($value));
        }
        foreach (['Anna', 'a=b', '', 'Universität (example)', 'No. 1 - first', 'Ålesund', 'Ñandú (example)', '東京大学'] as $value) {
            $this->assertSame($value, MemberListCsv::safe($value), $value);
        }
    }

    /** @return list<list<string|null>> the rows of the file, header first */
    private function exportRows(): array
    {
        $csv = $this->actingAs($this->admin)->post('/admin/members/export')->assertOk()->streamedContent();
        $rows = array_map(fn ($line) => str_getcsv($line, ',', '"', ''), array_filter(explode("\n", trim(substr($csv, 3)))));

        return array_values($rows);
    }

    private function rowOf(array $rows, string $firstName): array
    {
        foreach ($rows as $row) {
            if ($row[0] === $firstName) {
                return $row;
            }
        }
        $this->fail('No row for '.$firstName);
    }

    public function test_the_export_holds_the_e_mail_kind_and_honorary_mark_of_approved_members(): void
    {
        $this->member->forceFill(['membership_kind' => MembershipKind::Ordinary, 'honorary' => true, 'invite_by_post' => true])->save();
        User::factory()->extraordinary()->create(['first_name' => 'Extra', 'email' => 'extra@example.test']);
        User::factory()->create(['first_name' => 'Unset', 'email' => 'unset@example.test', 'membership_kind' => null]);

        $rows = $this->exportRows();

        $this->assertSame(MemberListCsv::COLUMNS, $rows[0]);
        $this->assertSame(['Lukas', 'Brandt', 'lukas@example.test', 'Professor', 'Rhein University (example)', 'Germany'], array_slice($this->rowOf($rows, 'Lukas'), 0, 6));
        $lukas = array_combine(MemberListCsv::COLUMNS, $this->rowOf($rows, 'Lukas'));
        $this->assertSame(['Ordinary', 'Yes', 'Yes'], [$lukas['Kind'], $lukas['Honorary'], $lukas['Invitation by post']]);
        $extra = array_combine(MemberListCsv::COLUMNS, $this->rowOf($rows, 'Extra'));
        $this->assertSame(['extra@example.test', 'Extraordinary', 'No', 'No'], [$extra['E-mail'], $extra['Kind'], $extra['Honorary'], $extra['Invitation by post']]);
        $unset = array_combine(MemberListCsv::COLUMNS, $this->rowOf($rows, 'Unset'));
        $this->assertSame(['unset@example.test', 'Not set'], [$unset['E-mail'], $unset['Kind']]);
    }

    public function test_the_export_never_holds_a_pending_e_mail_address(): void
    {
        $this->member->forceFill(['pending_email' => 'new-address@example.test'])->save();

        $csv = $this->actingAs($this->admin)->post('/admin/members/export')->assertOk()->streamedContent();

        $this->assertStringContainsString('lukas@example.test', $csv);
        $this->assertStringNotContainsString('new-address@example.test', $csv);
    }

    public function test_the_export_leaves_out_unapproved_ended_and_leaving_members(): void
    {
        User::factory()->unapproved()->create(['first_name' => 'Pending', 'email' => 'pending@example.test']);
        User::factory()->create(['first_name' => 'Restored', 'email' => 'restored@example.test', 'membership_ended_at' => now()]);
        User::factory()->create(['first_name' => 'Leaving', 'email' => 'leaving@example.test', 'membership_end_requested_at' => '2026-11-20 10:00:00']);
        User::factory()->create(['first_name' => '', 'last_name' => '', 'email' => 'ended-99@members.invalid', 'approved_at' => null, 'membership_ended_at' => now()]);

        $csv = $this->actingAs($this->admin)->post('/admin/members/export')->assertOk()->streamedContent();

        foreach (['Pending', 'Restored', 'Leaving', 'pending@', 'restored@', 'leaving@', 'members.invalid'] as $text) {
            $this->assertStringNotContainsString($text, $csv);
        }
        $this->assertCount(3, $this->exportRows());
        $this->assertSame('rows:2', MemberAdminLog::latest('id')->first()->detail);
    }

    public function test_the_formula_guard_covers_the_new_cells(): void
    {
        $this->member->forceFill(['email' => '-x@example.test'])->save();
        User::factory()->create(['first_name' => '=HYPERLINK("http://evil.example")', 'institution' => '@SUM(1)', 'country' => '-2+3', 'email' => '+y@example.test']);

        $csv = $this->actingAs($this->admin)->post('/admin/members/export')->assertOk()->streamedContent();

        foreach (["'=HYPERLINK", "'@SUM(1)", "'-2+3", "'-x@example.test", "'+y@example.test"] as $text) {
            $this->assertStringContainsString($text, $csv);
        }
    }

    public function test_the_export_is_logged_with_the_row_count_and_no_name_or_address(): void
    {
        $this->actingAs($this->admin)->post('/admin/members/export')->assertOk();

        $log = MemberAdminLog::sole();
        $this->assertSame([MemberAdminLog::LIST_EXPORTED, $this->admin->id, 'rows:2'], [$log->action, $log->actor_id, $log->detail]);
        $this->assertStringNotContainsString('@', json_encode($log->getAttributes()));
        $this->assertStringNotContainsString('Lukas', json_encode($log->getAttributes()));
    }

    public function test_the_export_is_never_cached_and_is_an_attachment(): void
    {
        $response = $this->actingAs($this->admin)->post('/admin/members/export')->assertOk();

        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('attachment; filename=ern-members-', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
    }

    public function test_the_members_page_shows_the_warning_above_the_export_button(): void
    {
        $html = $this->actingAs($this->admin)->get('/admin/members')->assertOk()->getContent();

        $note = 'The file holds e-mail addresses. Keep it on your own computer, do not forward it, and delete it when you are done, after 30 days at the latest.';
        $this->assertStringContainsString('id="export-note"', $html);
        $this->assertStringContainsString($note, $html);
        $this->assertStringContainsString('aria-describedby="export-note"', $html);
        $this->assertLessThan(strpos($html, 'Export the list'), strpos($html, $note));
    }

    public function test_the_member_list_page_still_shows_no_e_mail(): void
    {
        $this->actingAs($this->admin)->get('/admin/members')->assertOk()->assertDontSee('lukas@example.test');
    }

    public function test_a_lecture_team_member_and_a_database_lead_are_refused_the_export_with_403(): void
    {
        foreach ([Role::LectureTeam, Role::DatabaseLead] as $role) {
            $user = User::factory()->withRoles($role)->create();
            $this->actingAs($user)->post('/admin/members/export')->assertForbidden();
            $this->withSession(['auth.password_confirmed_at' => now()->subHour()->unix()]);
            $this->actingAs($user)->post('/admin/members/export')->assertForbidden();
        }

        $this->assertDatabaseCount('member_admin_log', 0);
    }

    public function test_the_export_needs_a_post(): void
    {
        $this->actingAs($this->admin)->get('/admin/members/export')->assertMethodNotAllowed();
        $this->assertDatabaseCount('member_admin_log', 0);
    }

    public function test_an_old_page_cannot_give_a_removed_role_back(): void
    {
        $this->member->giveRole(Role::Admin);
        $page = $this->actingAs($this->admin)->get('/admin/members/'.$this->member->id)->assertOk()->getContent();
        $this->assertStringContainsString('<input type="hidden" name="shown[]" value="admin">', $page);
        // Meanwhile another admin takes the role away.
        $this->member->roles()->where('role', 'admin')->delete();

        $this->actingAs($this->admin)->put('/admin/members/'.$this->member->id.'/roles', ['shown' => ['member', 'admin'], 'roles' => ['admin', 'reviewer']])
            ->assertRedirect('/admin/members/'.$this->member->id)->assertSessionHasErrors(['roles' => ChangeRoles::CHANGED]);

        $this->assertSame(['member'], $this->roles($this->member));
        $this->assertDatabaseCount('member_admin_log', 0);

        // A page that does not say what it showed is an old one: refused as well.
        $this->actingAs($this->admin)->put('/admin/members/'.$this->member->id.'/roles', array_filter(['roles' => ['admin']]))->assertSessionHasErrors(['roles' => ChangeRoles::CHANGED]);
        $this->assertSame(['member'], $this->roles($this->member));

        // With what the member has now, in any order, it is saved.
        $this->actingAs($this->admin)->put('/admin/members/'.$this->member->id.'/roles', ['shown' => ['member'], 'roles' => ['reviewer']])->assertSessionHasNoErrors();
        $this->assertSame(['member', 'reviewer'], $this->roles($this->member));
        $this->actingAs($this->admin)->put('/admin/members/'.$this->member->id.'/roles', ['shown' => ['reviewer', 'member'], 'roles' => []])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->put('/admin/members/'.$this->member->id.'/roles', ['shown' => ['nonsense'], 'roles' => ['admin']])->assertSessionHasErrors('shown.0');
        $this->assertSame(['member'], $this->roles($this->member));
    }

    public function test_an_admin_who_lost_the_role_meanwhile_changes_nothing(): void
    {
        $this->admin->roles()->where('role', 'admin')->delete();

        try {
            app(ChangeRoles::class)($this->admin, $this->member, [Role::Admin]);
            $this->fail('Expected a refusal.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertSame(['member'], $this->roles($this->member));
        $this->assertDatabaseCount('member_admin_log', 0);
    }

    public function test_an_admin_whose_membership_ended_changes_nothing_even_if_the_role_is_still_there(): void
    {
        $this->admin->forceFill(['membership_ended_at' => now()])->save();
        $this->assertContains('admin', $this->roles($this->admin));

        try {
            app(ChangeRoles::class)($this->admin, $this->member, [Role::Admin]);
            $this->fail('Expected a refusal.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertSame(['member'], $this->roles($this->member));
        $this->assertDatabaseCount('member_admin_log', 0);
    }

    public function test_a_membership_that_ended_meanwhile_gets_no_role(): void
    {
        $editor = User::factory()->withRoles(Role::FinalEditor)->create();
        $loaded = User::find($this->member->id);
        $this->member->forceFill(['approved_at' => null, 'membership_ended_at' => now()])->save();

        try {
            app(ChangeRoles::class)($this->admin, $loaded, [Role::FinalEditor]);
            $this->fail('Expected a refusal.');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }
        $this->assertTrue($editor->fresh()->hasRole(Role::FinalEditor));
        $this->assertSame(['member'], $this->roles($this->member));
    }

    public function test_a_member_who_lost_the_member_role_gets_it_back_with_the_next_change(): void
    {
        $this->member->roles()->delete();

        $this->actingAs($this->admin)->put('/admin/members/'.$this->member->id.'/roles', ['shown' => $this->roles($this->member->fresh()), 'roles' => ['reviewer']])->assertSessionHasNoErrors();

        $this->assertTrue($this->member->fresh()->hasRole(Role::Member));
        $this->assertTrue($this->member->fresh()->hasRole(Role::Reviewer));
    }

    /** R1-83: a German Excel splits a file with commas at the semicolons, so a formula can also start inside the text. */
    public function test_a_formula_after_a_semicolon_or_a_line_break_is_made_harmless(): void
    {
        foreach (['Uni;=1+1' => "Uni;'=1+1", "Uni\n=1+1" => "Uni\n'=1+1", "Uni\r@SUM(1)" => "Uni\r'@SUM(1)", 'Uni; "+1' => "Uni; \"'+1", 'Uni;＝1' => "Uni;'＝1", "\xFF;=1" => "\xFF;'=1"] as $value => $safe) {
            $this->assertSame($safe, MemberListCsv::safe($value), json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE));
            $this->assertSame($safe, MemberListCsv::safe($safe), 'Twice changes nothing.');
        }
        foreach (['Uni; Example', 'A-B', 'x = y', 'a@example.test'] as $value) {
            $this->assertSame($value, MemberListCsv::safe($value));
        }
    }
}
