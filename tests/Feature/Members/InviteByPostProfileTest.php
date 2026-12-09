<?php

namespace Tests\Feature\Members;

use App\Enums\Role;
use App\Models\MemberAdminLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R8-04: a member excludes e-mail for assembly invitations (statutes § 13 (4)) in the profile. */
class InviteByPostProfileTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->member = User::factory()->create(['first_name' => 'Maja', 'last_name' => 'Lindqvist', 'slug' => 'maja-lindqvist', 'institution' => 'Nordic University (example)', 'listed_in_directory' => true]);
    }

    private function details(array $override = []): array
    {
        return $override + [
            'first_name' => 'Maja', 'last_name' => 'Lindqvist', 'institution' => 'Nordic University (example)',
            'country' => 'Sweden', 'career_stage' => 'PhD student', 'interests' => 'Esports psychology',
        ];
    }

    private function save(array $override = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->member)->put('/members/profile', $this->details($override));
    }

    public function test_the_profile_shows_the_general_assembly_section_with_the_wording(): void
    {
        $this->actingAs($this->member)->get('/members/profile')->assertOk()
            ->assertSee('General Assembly')
            ->assertSee('Send assembly invitations by post, not by e-mail')
            ->assertSee('Under the statutes (§ 13 (4)) an e-mail is enough unless you exclude it. If you switch this on, the board invites you by letter to the address it has for you. The platform does not store postal addresses: if the board may not have yours, write to board@esportsresearch.net.', false)
            ->assertSee('name="invite_by_post" value="1"', false)
            ->assertSee('aria-describedby="f-invite_by_post-help"', false);
    }

    public function test_the_box_is_ticked_when_the_switch_is_on(): void
    {
        $this->member->forceFill(['invite_by_post' => true, 'invite_by_post_at' => now()])->save();

        $html = $this->actingAs($this->member)->get('/members/profile')->getContent();

        $this->assertMatchesRegularExpression('/name="invite_by_post"[^>]*checked/', $html);
    }

    public function test_a_member_switches_it_on_and_the_time_is_stored(): void
    {
        $this->freezeTime();

        $this->save(['invite_by_post' => '1'])->assertRedirect('/members/profile')->assertSessionHas('status', 'Your details are saved.');

        $member = $this->member->fresh();
        $this->assertTrue($member->invite_by_post);
        $this->assertSame(now()->toDateTimeString(), $member->invite_by_post_at->toDateTimeString());
        $line = MemberAdminLog::where('action', MemberAdminLog::BY_POST_ON)->sole();
        $this->assertSame([null, $this->member->id, null], [$line->actor_id, $line->member_id, $line->detail]);
    }

    public function test_saving_again_with_the_switch_on_keeps_the_first_time_and_logs_nothing(): void
    {
        $this->freezeTime();
        $this->save(['invite_by_post' => '1']);
        $first = $this->member->fresh()->invite_by_post_at;

        $this->travel(5)->days();
        $this->save(['invite_by_post' => '1', 'city' => 'Malmö'])->assertSessionHas('status', 'Your details are saved.');

        $this->assertTrue($this->member->fresh()->invite_by_post_at->equalTo($first));
        $this->assertSame(1, MemberAdminLog::count());
    }

    public function test_a_member_switches_it_off_and_the_time_is_cleared(): void
    {
        $this->member->forceFill(['invite_by_post' => true, 'invite_by_post_at' => now()->subDay()])->save();

        $this->save()->assertSessionHas('status', 'Your details are saved.');

        $member = $this->member->fresh();
        $this->assertFalse($member->invite_by_post);
        $this->assertNull($member->invite_by_post_at);
        $line = MemberAdminLog::where('action', MemberAdminLog::BY_POST_OFF)->sole();
        $this->assertSame([null, $this->member->id], [$line->actor_id, $line->member_id]);
    }

    public function test_saving_other_details_without_the_box_turns_it_off_only_when_it_was_on(): void
    {
        $this->save(['country' => 'Norway']);

        $this->assertFalse($this->member->fresh()->invite_by_post);
        $this->assertSame('Norway', $this->member->fresh()->country);
        $this->assertDatabaseCount('member_admin_log', 0);
    }

    public function test_another_members_switch_cannot_be_changed(): void
    {
        $other = User::factory()->byPost()->create();
        $before = $other->fresh()->invite_by_post_at;

        $this->save(['invite_by_post' => '1', 'id' => $other->id, 'user_id' => $other->id, 'member_id' => $other->id, 'invite_by_post_at' => '2020-01-01 00:00:00'])->assertRedirect();

        $other = $other->fresh();
        $this->assertTrue($other->invite_by_post);
        $this->assertTrue($other->invite_by_post_at->equalTo($before));
        $this->assertNotSame('2020-01-01', $this->member->fresh()->invite_by_post_at->toDateString());
        $this->assertSame($this->member->id, MemberAdminLog::sole()->member_id);
    }

    public function test_a_form_with_errors_saves_nothing_and_keeps_the_box(): void
    {
        $this->member->forceFill(['invite_by_post' => true, 'invite_by_post_at' => now()->subDay()])->save();

        $this->from('/members/profile')->actingAs($this->member)->put('/members/profile', $this->details(['first_name' => '']))
            ->assertRedirect('/members/profile')->assertSessionHasErrors('first_name');

        $this->assertTrue($this->member->fresh()->invite_by_post);
        $this->assertDatabaseCount('member_admin_log', 0);

        // Typed on, with an error elsewhere: the page keeps the box as typed.
        $this->member->forceFill(['invite_by_post' => false, 'invite_by_post_at' => null])->save();
        $this->from('/members/profile')->actingAs($this->member)->put('/members/profile', $this->details(['first_name' => '', 'invite_by_post' => '1']));
        $html = $this->actingAs($this->member)->get('/members/profile')->getContent();
        $this->assertMatchesRegularExpression('/name="invite_by_post"[^>]*checked/', $html);
        $this->assertFalse($this->member->fresh()->invite_by_post);
    }

    public function test_after_an_error_in_the_details_form_unticked_boxes_stay_empty(): void
    {
        $this->member->forceFill(['invite_by_post' => true, 'invite_by_post_at' => now()->subDay(), 'listed_in_directory' => true])->save();

        // Both boxes are left out (unticked) and first_name is empty: the form is refused.
        $this->from('/members/profile')->actingAs($this->member)->put('/members/profile', $this->details(['first_name' => '']))
            ->assertRedirect('/members/profile')->assertSessionHasErrors('first_name');
        $html = $this->actingAs($this->member)->get('/members/profile')->getContent();

        // The page shows what was sent, not the saved values.
        $this->assertDoesNotMatchRegularExpression('/name="listed_in_directory"[^>]*checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/name="invite_by_post"[^>]*checked/', $html);
        $this->assertTrue($this->member->fresh()->invite_by_post);
        $this->assertTrue($this->member->fresh()->listed_in_directory);
    }

    public function test_an_error_in_another_form_keeps_the_box_ticked_and_saving_keeps_the_time(): void
    {
        $this->member->forceFill(['invite_by_post' => true, 'invite_by_post_at' => '2026-12-01 10:00:00', 'listed_in_directory' => true])->save();

        $html = $this->from('/members/profile')->actingAs($this->member)->followingRedirects()
            ->post('/members/profile/email', ['new_email' => 'not-an-address', 'current_password' => 'wrong'])->assertOk()->getContent();
        $this->assertStringContainsString('Enter an e-mail address', $html);
        $this->assertMatchesRegularExpression('/name="invite_by_post"[^>]*checked/', $html);
        $this->assertMatchesRegularExpression('/name="listed_in_directory"[^>]*checked/', $html);

        // Pressing "Save changes" as the page shows it keeps the switch and its time.
        $this->save(['invite_by_post' => '1', 'listed_in_directory' => '1'])->assertRedirect('/members/profile');
        $member = $this->member->fresh();
        $this->assertTrue($member->invite_by_post);
        $this->assertSame('2026-12-01 10:00:00', $member->invite_by_post_at->format('Y-m-d H:i:s'));
        $this->assertDatabaseCount('member_admin_log', 0);
    }

    public function test_a_guest_posting_the_profile_is_sent_to_sign_in(): void
    {
        $this->put('/members/profile', $this->details(['invite_by_post' => '1']))->assertRedirect('/members/sign-in');

        $this->assertFalse($this->member->fresh()->invite_by_post);
    }

    public function test_an_ended_account_cannot_change_it(): void
    {
        $this->member->forceFill(['membership_ended_at' => now(), 'approved_at' => null])->save();

        $response = $this->save(['invite_by_post' => '1']);

        $response->assertForbidden();
        $this->assertFalse($this->member->fresh()->invite_by_post);
        $this->assertDatabaseCount('member_admin_log', 0);
    }

    public function test_an_unapproved_account_cannot_change_it(): void
    {
        $this->member->forceFill(['approved_at' => null])->save();

        $this->save(['invite_by_post' => '1'])->assertForbidden();

        $this->assertFalse($this->member->fresh()->invite_by_post);
    }

    public function test_the_download_holds_the_switch_and_its_time_not_another_members(): void
    {
        $other = User::factory()->byPost()->create();
        $this->member->forceFill(['invite_by_post' => true, 'invite_by_post_at' => '2026-12-01 10:00:00'])->save();

        $data = $this->actingAs($this->member)->get('/members/profile/data')->assertOk()->json();
        $this->assertTrue($data['assembly_invitations_by_post']);
        $this->assertStringStartsWith('2026-12-01T10:00:00', $data['assembly_invitations_by_post_since']);

        $theirs = $this->actingAs($other)->get('/members/profile/data')->assertOk()->json();
        $this->assertTrue($theirs['assembly_invitations_by_post']);
        $this->assertNotSame($data['assembly_invitations_by_post_since'], $theirs['assembly_invitations_by_post_since']);
        $this->assertStringNotContainsString('2026-12-01T10:00:00', json_encode($theirs));
        $this->member->forceFill(['invite_by_post' => false, 'invite_by_post_at' => null])->save();
        $data = $this->actingAs($this->member)->get('/members/profile/data')->json();
        $this->assertFalse($data['assembly_invitations_by_post']);
        $this->assertNull($data['assembly_invitations_by_post_since']);
    }

    public function test_the_switch_is_never_shown_in_the_directory_or_on_a_researcher_page(): void
    {
        $this->member->forceFill(['invite_by_post' => true, 'invite_by_post_at' => now()])->save();
        $viewer = User::factory()->create(['listed_in_directory' => true]);

        $this->actingAs($viewer)->get('/members/directory')->assertOk()->assertSee('Lindqvist')
            ->assertDontSee('by post')->assertDontSee('General Assembly');
        $this->actingAs($viewer)->get('/members/maja-lindqvist')->assertOk()
            ->assertDontSee('by post')->assertDontSee('General Assembly');
        $this->assertNotContains('invite_by_post', User::DIRECTORY_COLUMNS);
        $this->assertNotContains('invite_by_post_at', User::DIRECTORY_COLUMNS);
    }

    public function test_the_member_role_alone_is_enough(): void
    {
        $editor = User::factory()->withRoles(Role::Editor)->create();

        $this->save(['invite_by_post' => '1'], $editor)->assertRedirect('/members/profile');

        $this->assertTrue($editor->fresh()->invite_by_post);
    }
}
