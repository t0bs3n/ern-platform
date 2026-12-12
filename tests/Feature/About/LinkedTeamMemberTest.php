<?php

namespace Tests\Feature\About;

use App\Admin\LogLines;
use App\Enums\Role;
use App\Members\AnonymizeMember;
use App\Members\ProfilePhoto;
use App\Models\ContentLog;
use App\Models\TeamMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Support\TestImages;
use Tests\TestCase;

/** R8-18: About Us entries linked to member accounts. Invented people only. */
class LinkedTeamMemberTest extends TestCase
{
    use RefreshDatabase;

    private User $editor;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->editor = User::factory()->withRoles(Role::Editor)->create();
        $this->member = User::factory()->ordinary()->create([
            'first_name' => 'Rafael', 'last_name' => 'Monteiro', 'slug' => 'rafael-monteiro',
            'institution' => 'Porto Games Lab (example)', 'country' => 'Portugal', 'career_stage' => 'Postdoc',
            'orcid' => '0000-0002-1825-0097', 'email' => 'rafael@example.test', 'interests' => 'Esports and wellbeing',
            'listed_in_directory' => true,
        ]);
    }

    private function entry(array $override = []): TeamMember
    {
        return TeamMember::create($override + ['group' => 'board', 'name' => 'Typed Name', 'affiliation' => 'Typed Institute (example)', 'role_title' => 'Treasurer']);
    }

    private function linked(?User $member = null): TeamMember
    {
        $entry = $this->entry();
        $entry->forceFill(['user_id' => ($member ?? $this->member)->id, 'name' => 'Rafael Monteiro', 'affiliation' => null])->save();

        return $entry->fresh();
    }

    private function savePhoto(User $member, bool $switch = true): void
    {
        app(ProfilePhoto::class)->save($member, TestImages::upload(TestImages::jpegBytes(TestImages::draw(300, 300))));
        $member->forceFill(['show_photo_on_about' => $switch])->save();
    }

    public function test_migration_adds_nullable_user_id_and_rolls_back(): void
    {
        $this->assertTrue(Schema::hasColumn('team_members', 'user_id'));
        $this->assertNull($this->entry()->user_id);

        // The migration file itself, so a newer migration (R8-19 adds columns to the same table) does not change what this test undoes.
        $migration = require base_path('database/migrations/2026_12_29_100000_add_user_id_to_team_members.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('team_members', 'user_id'));
        $migration->up();
        $this->assertTrue(Schema::hasColumn('team_members', 'user_id'));
    }

    public function test_user_id_is_not_fillable_from_the_person_form(): void
    {
        $this->actingAs($this->editor)->post('/admin/content/people', [
            'group' => 'board', 'name' => 'Forger', 'role_title' => 'Chair', 'user_id' => $this->member->id,
        ])->assertRedirect();

        $this->assertNull(TeamMember::where('name', 'Forger')->firstOrFail()->user_id);

        $entry = $this->entry();
        $this->actingAs($this->editor)->put('/admin/content/people/'.$entry->id, [
            'group' => 'board', 'name' => 'Typed Name', 'role_title' => 'Treasurer', 'user_id' => $this->member->id,
        ])->assertRedirect();
        $this->assertNull($entry->fresh()->user_id);
    }

    public function test_editor_links_entry_writes_content_log_linked_with_ids_only(): void
    {
        $entry = $this->entry();

        $this->actingAs($this->editor)->put('/admin/content/people/'.$entry->id.'/account', ['user_id' => $this->member->id])
            ->assertRedirect('/admin/content/people/'.$entry->id)
            ->assertSessionHas('status', "Linked. Name and institution now come from the member's profile.");

        $this->assertSame($this->member->id, $entry->fresh()->user_id);
        $line = ContentLog::where('action', 'linked')->firstOrFail();
        $this->assertSame([ContentLog::KIND_PERSON, $this->editor->id, $entry->id], [$line->kind, $line->actor_id, $line->item_id]);
        $this->assertSame(['id', 'actor_id', 'kind', 'item_id', 'action', 'created_at'], array_keys($line->getAttributes()));
        $this->assertSame('Linked a member account to person '.$entry->id, LogLines::describe('content', $line));
    }

    public function test_editor_unlinks_entry_writes_content_log_unlinked_and_keeps_name(): void
    {
        $entry = $this->linked();
        $this->member->forceFill(['first_name' => 'Rafaela'])->save();

        $this->actingAs($this->editor)->delete('/admin/content/people/'.$entry->id.'/account')
            ->assertRedirect('/admin/content/people/'.$entry->id)
            ->assertSessionHas('status', 'Unlinked. The name stays as it is now; add the institution if it should show.');

        $fresh = $entry->fresh();
        $this->assertNull($fresh->user_id);
        $this->assertSame('Rafaela Monteiro', $fresh->name);
        $this->assertNull($fresh->affiliation);
        $line = ContentLog::where('action', 'unlinked')->firstOrFail();
        $this->assertSame([$this->editor->id, $entry->id], [$line->actor_id, $line->item_id]);
        $this->assertSame('Unlinked the member account of person '.$entry->id, LogLines::describe('content', $line));
    }

    public function test_link_refuses_ended_unapproved_end_requested_and_unknown_member(): void
    {
        $entry = $this->entry();
        $ended = User::factory()->create(['membership_ended_at' => now()]);
        $unapproved = User::factory()->unapproved()->create();
        $leaving = User::factory()->create(['membership_end_requested_at' => now()]);

        foreach ([$ended->id, $unapproved->id, $leaving->id, 999999, 'abc', ''] as $id) {
            $this->actingAs($this->editor)->from('/admin/content/people/'.$entry->id)->put('/admin/content/people/'.$entry->id.'/account', ['user_id' => $id])
                ->assertRedirect('/admin/content/people/'.$entry->id)
                ->assertSessionHasErrors(['user_id' => 'Choose a current member.']);
        }

        $this->assertNull($entry->fresh()->user_id);
        $this->assertSame(0, ContentLog::where('action', 'linked')->count());
    }

    public function test_linking_empties_typed_affiliation(): void
    {
        $entry = $this->entry();

        $this->actingAs($this->editor)->put('/admin/content/people/'.$entry->id.'/account', ['user_id' => $this->member->id]);

        $fresh = $entry->fresh();
        $this->assertNull($fresh->affiliation);
        $this->assertSame('Rafael Monteiro', $fresh->name);
        $this->get('/about')->assertSee('Porto Games Lab (example)')->assertDontSee('Typed Institute (example)');
    }

    public function test_save_while_linked_ignores_posted_name_and_affiliation_and_refreshes_copy(): void
    {
        $entry = $this->linked();
        $this->member->forceFill(['last_name' => 'Monteiro-Silva'])->save();

        $this->actingAs($this->editor)->put('/admin/content/people/'.$entry->id, [
            'group' => 'board', 'name' => 'Posted Name', 'affiliation' => 'Posted Place (example)', 'role_title' => 'Chair',
        ])->assertRedirect('/admin/content');

        $fresh = $entry->fresh();
        $this->assertSame('Rafael Monteiro-Silva', $fresh->name);
        $this->assertNull($fresh->affiliation);
        $this->assertSame('Chair', $fresh->role_title);

        // The name is not even needed in the post while linked.
        $this->actingAs($this->editor)->put('/admin/content/people/'.$entry->id, ['group' => 'board', 'role_title' => 'Chair'])->assertRedirect('/admin/content');
    }

    public function test_save_without_a_link_still_needs_a_name(): void
    {
        $entry = $this->entry();

        $this->actingAs($this->editor)->put('/admin/content/people/'.$entry->id, ['group' => 'board', 'role_title' => 'Chair'])
            ->assertSessionHasErrors('name');
    }

    public function test_search_finds_current_members_by_name_only(): void
    {
        $entry = $this->entry();
        User::factory()->create(['first_name' => 'Rafaela', 'last_name' => 'Costa', 'email' => 'raf-costa@example.test']);
        User::factory()->create(['first_name' => 'Ended', 'last_name' => 'Rafa', 'membership_ended_at' => now()]);

        $page = $this->actingAs($this->editor)->get('/admin/content/people/'.$entry->id.'?q=rafa+mont')->assertOk();
        $page->assertSee('Rafael Monteiro')->assertDontSee('Rafaela Costa')->assertDontSee('Ended Rafa');

        $this->actingAs($this->editor)->get('/admin/content/people/'.$entry->id.'?q=rafael%40example.test')->assertOk()
            ->assertSee('No member found.')->assertDontSee('Rafael Monteiro');
        $this->actingAs($this->editor)->get('/admin/content/people/'.$entry->id.'?q=Games+Lab')->assertDontSee('Porto Games Lab (example)');
        $this->actingAs($this->editor)->get('/admin/content/people/'.$entry->id.'?q='.str_repeat('a', 500))->assertOk();
    }

    public function test_form_shows_the_card_and_the_read_only_values_while_linked(): void
    {
        $this->actingAs($this->editor)->get('/admin/content/people/new')->assertOk()
            ->assertSee('Linked member account')->assertSee('Save the person first, then link a member account.');
        $this->actingAs($this->editor)->get('/admin/content/people/'.$this->entry()->id)->assertOk()
            ->assertSee('No account: type the name.')->assertSee('Search for a member');

        $entry = $this->linked();
        $this->actingAs($this->editor)->get('/admin/content/people/'.$entry->id)->assertOk()
            ->assertSee('Rafael Monteiro')->assertSee('(linked)', false)->assertSee('Porto Games Lab (example)')
            ->assertSee('Unlink')->assertDontSee('name="name"', false);
        $this->actingAs($this->editor)->get('/admin/content')->assertSee('Linked');
    }

    public function test_about_shows_profile_name_and_institution_while_linked(): void
    {
        $this->linked();

        $this->get('/about')->assertOk()->assertSee('Rafael Monteiro')->assertSee('Porto Games Lab (example)')->assertSee('Treasurer');
    }

    public function test_about_follows_a_profile_name_change(): void
    {
        $this->linked();
        $this->member->forceFill(['first_name' => 'Rafa', 'institution' => 'Lisbon Esports Institute (example)'])->save();

        $this->get('/about')->assertSee('Rafa Monteiro')->assertSee('Lisbon Esports Institute (example)')
            ->assertDontSee('Porto Games Lab (example)');
    }

    public function test_about_shows_no_other_profile_field(): void
    {
        $this->linked();

        $this->get('/about')->assertOk()
            ->assertDontSee('Portugal')->assertDontSee('Postdoc')->assertDontSee('0000-0002-1825-0097')
            ->assertDontSee('rafael@example.test')->assertDontSee('Esports and wellbeing')->assertDontSee('rafael-monteiro');
    }

    public function test_photo_shows_only_with_switch(): void
    {
        $entry = $this->linked();
        $this->savePhoto($this->member, false);

        $this->get('/about')->assertDontSee('/about/people/'.$entry->id.'/photo')->assertSee('RM');

        $this->member->forceFill(['show_photo_on_about' => true])->save();
        $this->get('/about')->assertSee('/about/people/'.$entry->id.'/photo')->assertSee('alt=""', false);
    }

    public function test_researcher_link_only_for_signed_in_member_and_listed_account(): void
    {
        $this->linked();
        $viewer = User::factory()->create();

        $this->get('/about')->assertDontSee('/members/rafael-monteiro');
        $this->actingAs($viewer)->get('/about')->assertSee('href="'.url('/members/rafael-monteiro').'"', false);

        $this->member->forceFill(['listed_in_directory' => false])->save();
        $this->actingAs($viewer)->get('/about')->assertDontSee('/members/rafael-monteiro')->assertSee('Rafael Monteiro');

        $this->member->forceFill(['listed_in_directory' => true, 'approved_at' => null])->save();
        $this->actingAs($viewer)->get('/about')->assertDontSee('/members/rafael-monteiro');
    }

    public function test_unlinking_turns_the_switch_off_when_no_other_entry_is_linked(): void
    {
        $first = $this->linked();
        $second = $this->entry(['name' => 'Second']);
        $second->forceFill(['user_id' => $this->member->id])->save();
        $this->savePhoto($this->member);

        $this->actingAs($this->editor)->delete('/admin/content/people/'.$first->id.'/account');
        $this->assertTrue((bool) $this->member->fresh()->show_photo_on_about);

        $this->actingAs($this->editor)->delete('/admin/content/people/'.$second->id.'/account');
        $this->assertFalse((bool) $this->member->fresh()->show_photo_on_about);
    }

    public function test_put_on_a_linked_entry_changes_nothing_and_asks_to_unlink_first(): void
    {
        $entry = $this->linked();
        $other = User::factory()->ordinary()->create(['first_name' => 'Ana', 'last_name' => 'Silva']);
        $logs = ContentLog::count();

        $this->actingAs($this->editor)->put('/admin/content/people/'.$entry->id.'/account', ['user_id' => $other->id])
            ->assertRedirect('/admin/content/people/'.$entry->id)
            ->assertSessionHasErrors(['user_id' => 'Unlink the current member account first.']);

        $fresh = $entry->fresh();
        $this->assertSame($this->member->id, $fresh->user_id);
        $this->assertSame('Rafael Monteiro', $fresh->name);
        $this->assertSame($logs, ContentLog::count());

        $this->actingAs($this->editor)->followingRedirects()
            ->put('/admin/content/people/'.$entry->id.'/account', ['user_id' => $other->id])
            ->assertOk()
            ->assertSee('Unlink the current member account first.');
    }

    public function test_deleting_a_linked_entry_unlinks_first_and_logs_both(): void
    {
        $entry = $this->linked();
        $this->savePhoto($this->member);

        $this->actingAs($this->editor)->delete('/admin/content/people/'.$entry->id)->assertRedirect();

        $this->assertNull(TeamMember::find($entry->id));
        $this->assertFalse((bool) $this->member->fresh()->show_photo_on_about);
        $this->assertSame(['unlinked', 'deleted'], ContentLog::where('item_id', $entry->id)->orderBy('id')->pluck('action')->all());
    }

    public function test_deleting_a_linked_entry_keeps_the_switch_while_another_entry_links_the_member(): void
    {
        $entry = $this->linked();
        $second = $this->entry(['name' => 'Second']);
        $second->forceFill(['user_id' => $this->member->id])->save();
        $this->savePhoto($this->member);

        $this->actingAs($this->editor)->delete('/admin/content/people/'.$entry->id)->assertRedirect();

        $this->assertTrue((bool) $this->member->fresh()->show_photo_on_about);
    }

    public function test_unlink_by_editor_turns_switch_off_when_no_other_link(): void
    {
        $entry = $this->linked();
        $this->savePhoto($this->member);

        $this->actingAs($this->editor)->delete('/admin/content/people/'.$entry->id.'/account');

        $this->assertFalse((bool) $this->member->fresh()->show_photo_on_about);
        $this->get('/about/people/'.$entry->id.'/photo')->assertNotFound();
    }

    public function test_ending_membership_unlinks_the_board_entry_and_deletes_the_volunteer_entry(): void
    {
        $entry = $this->linked();
        $volunteer = $this->entry(['group' => 'governance', 'name' => 'Old Copy']);
        $volunteer->forceFill(['user_id' => $this->member->id])->save();
        $this->savePhoto($this->member);
        $this->member->forceFill(['first_name' => 'Rafaela'])->save();

        app(AnonymizeMember::class)($this->member->fresh(), now());

        $fresh = $entry->fresh();
        $this->assertNull($fresh->user_id);
        $this->assertSame('Rafaela Monteiro', $fresh->name);
        $this->assertNull($fresh->affiliation);
        $this->assertNull($volunteer->fresh());
        $this->assertSame(1, ContentLog::where('action', 'unlinked')->whereNull('actor_id')->count());
        $this->assertSame(1, ContentLog::where('action', 'deleted')->whereNull('actor_id')->count());
        $this->get('/about')->assertSee('Rafaela Monteiro')->assertDontSee('Porto Games Lab (example)')->assertDontSee('/about/people/');
        $this->get('/about/people/'.$entry->id.'/photo')->assertNotFound();
    }

    public function test_ending_deletes_a_linked_volunteer_entry_and_logs_deleted_with_ids_only(): void
    {
        $volunteer = $this->endingTerm(null, null, 'governance');
        $id = $volunteer->id;

        app(AnonymizeMember::class)($this->member->fresh(), now());

        $this->assertNull(TeamMember::find($id));
        $lines = ContentLog::all();
        $this->assertCount(1, $lines);
        $this->assertSame('person', $lines[0]->kind);
        $this->assertSame('deleted', $lines[0]->action);
        $this->assertNull($lines[0]->actor_id);
        $this->assertSame($id, (int) $lines[0]->item_id);
        $this->assertStringNotContainsString('Rafael', json_encode($lines[0]->getAttributes()));
        $this->assertStringNotContainsString('Treasurer', json_encode($lines[0]->getAttributes()));
    }

    public function test_the_volunteer_disappears_from_about_us_at_once_and_its_photo_answers_404(): void
    {
        $volunteer = $this->endingTerm(null, null, 'governance');
        $volunteer->forceFill(['role_title' => 'Volunteer Lead (example)'])->save();
        $this->savePhoto($this->member);
        $this->get('/about')->assertSee('Rafael Monteiro')->assertSee('Volunteer Lead (example)');
        $this->get('/about/people/'.$volunteer->id.'/photo')->assertOk();

        app(AnonymizeMember::class)($this->member->fresh(), now());

        $this->get('/about')->assertDontSee('Rafael Monteiro')->assertDontSee('Volunteer Lead (example)');
        $this->get('/about/people/'.$volunteer->id.'/photo')->assertNotFound();
    }

    public function test_a_board_entry_of_the_same_member_stays_with_name_and_years(): void
    {
        $board = $this->endingTerm('2024-01-01', null);
        $volunteer = $this->entry(['group' => 'governance']);
        $volunteer->forceFill(['user_id' => $this->member->id])->save();
        $day = Carbon::parse('2026-12-10 12:00:00', 'UTC');
        Carbon::setTestNow($day);

        app(AnonymizeMember::class)($this->member->fresh(), $day);

        $row = $board->fresh();
        $this->assertSame('Rafael Monteiro', $row->name);
        $this->assertNull($row->affiliation);
        $this->assertNull($row->user_id);
        $this->assertSame('2026-12-10', $row->term_until->toDateString());
        $this->assertNull($volunteer->fresh());
        Carbon::setTestNow('2026-12-11 12:00:00');
        preg_match('#<section id="sec-history".*?</section>#s', $this->get('/about')->getContent(), $m);
        $this->assertStringContainsString('Rafael Monteiro', $m[0] ?? '');
        $this->assertStringContainsString('2024 to 2026', $m[0] ?? '');
        Carbon::setTestNow();
    }

    public function test_an_unlinked_volunteer_entry_with_the_same_name_is_untouched(): void
    {
        $typed = $this->entry(['group' => 'governance', 'name' => 'Rafael Monteiro', 'affiliation' => 'Typed Institute (example)']);

        app(AnonymizeMember::class)($this->member->fresh(), now());

        $row = $typed->fresh();
        $this->assertNotNull($row);
        $this->assertSame('Rafael Monteiro', $row->name);
        $this->assertSame('Typed Institute (example)', $row->affiliation);
        $this->assertSame(0, ContentLog::count());
    }

    public function test_a_volunteer_entry_linked_to_another_member_is_untouched(): void
    {
        $other = User::factory()->ordinary()->create();
        $theirs = $this->entry(['group' => 'governance']);
        $theirs->forceFill(['user_id' => $other->id])->save();

        app(AnonymizeMember::class)($this->member->fresh(), now());

        $this->assertSame($other->id, $theirs->fresh()->user_id);
        $this->assertSame(0, ContentLog::count());
    }

    public function test_ending_twice_deletes_once_and_logs_once(): void
    {
        $this->endingTerm(null, null, 'governance');

        app(AnonymizeMember::class)($this->member->fresh(), now());
        app(AnonymizeMember::class)($this->member->fresh(), now());

        $this->assertSame(1, ContentLog::where('action', 'deleted')->count());
    }

    public function test_a_failed_ending_keeps_the_volunteer_entry(): void
    {
        $volunteer = $this->endingTerm(null, null, 'governance');
        User::updating(fn () => throw new \RuntimeException('The database refused.'));

        try {
            app(AnonymizeMember::class)($this->member->fresh(), now());
            $this->fail('The ending should have failed.');
        } catch (\RuntimeException) {
        }

        $this->assertSame($this->member->id, $volunteer->fresh()->user_id);
        $this->assertSame(0, ContentLog::where('action', 'deleted')->count());
    }

    public function test_ending_membership_twice_after_restore_is_harmless(): void
    {
        $entry = $this->linked();

        app(AnonymizeMember::class)($this->member->fresh(), now());
        app(AnonymizeMember::class)($this->member->fresh(), now());

        $this->assertSame('Rafael Monteiro', $entry->fresh()->name);
        $this->assertSame(1, ContentLog::where('action', 'unlinked')->count());

        // A restore brings the link back: it is undone again, and the name is the restored member's.
        $entry->forceFill(['user_id' => $this->member->id])->save();
        $this->member->forceFill(['first_name' => 'Rafael', 'last_name' => 'Monteiro'])->save();
        app(AnonymizeMember::class)($this->member->fresh(), now());
        $this->assertNull($entry->fresh()->user_id);
        $this->assertSame('Rafael Monteiro', $entry->fresh()->name);
    }

    public function test_references_list_names_team_members_user_id(): void
    {
        $this->assertSame('unlink', AnonymizeMember::REFERENCES['team_members.user_id']);
    }

    public function test_text_is_escaped_on_about_and_form(): void
    {
        $entry = $this->entry(['name' => '<b>Bold</b> Person', 'affiliation' => '<script>alert(1)</script>']);
        $this->member->forceFill(['institution' => '<i>Evil</i> Lab'])->save();
        $linked = $this->linked();

        $this->get('/about')->assertDontSee('<b>Bold</b>', false)->assertSee('&lt;b&gt;Bold&lt;/b&gt; Person', false)
            ->assertDontSee('<script>alert(1)</script>', false)->assertDontSee('<i>Evil</i>', false)->assertSee('&lt;i&gt;Evil&lt;/i&gt; Lab', false);
        $this->actingAs($this->editor)->get('/admin/content/people/'.$entry->id)->assertDontSee('<script>alert(1)</script>', false);
        $this->actingAs($this->editor)->get('/admin/content/people/'.$linked->id)->assertDontSee('<i>Evil</i>', false);
    }

    public function test_about_answers_200_with_one_h1(): void
    {
        $this->linked();

        $html = $this->get('/about')->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, '<h1'));
    }

    private function endingTerm(?string $from, ?string $until, string $group = 'board'): TeamMember
    {
        $entry = $this->linked();
        $entry->forceFill(['group' => $group, 'term_from' => $from, 'term_until' => $until])->save();

        return $entry->fresh();
    }

    public function test_ending_a_membership_ends_an_open_board_term_that_day(): void
    {
        $open = $this->endingTerm('2024-01-01', null);
        $volunteer = $this->endingTerm(null, null, 'governance');

        // 23:30 UTC on 10 December is 00:30 on 11 December in Berlin.
        app(AnonymizeMember::class)($this->member->fresh(), Carbon::parse('2026-12-10 23:30:00', 'UTC'));

        $this->assertSame('2026-12-11', $open->fresh()->term_until->toDateString());
        $this->assertSame('2024-01-01', $open->fresh()->term_from->toDateString());
        $this->assertNull($volunteer->fresh());
    }

    public function test_ending_keeps_an_earlier_term_end(): void
    {
        $entry = $this->endingTerm('2024-01-01', '2026-03-31');

        app(AnonymizeMember::class)($this->member->fresh(), Carbon::parse('2026-12-10 12:00:00', 'UTC'));

        $this->assertSame('2026-03-31', $entry->fresh()->term_until->toDateString());
    }

    public function test_ending_shortens_a_future_term_end(): void
    {
        $entry = $this->endingTerm('2024-01-01', '2027-06-30');

        app(AnonymizeMember::class)($this->member->fresh(), Carbon::parse('2026-12-10 12:00:00', 'UTC'));

        $this->assertSame('2026-12-10', $entry->fresh()->term_until->toDateString());
    }

    public function test_reapply_after_restore_uses_the_original_day(): void
    {
        $entry = $this->endingTerm('2024-01-01', null);
        $day = Carbon::parse('2026-12-10 12:00:00', 'UTC');
        app(AnonymizeMember::class)($this->member->fresh(), $day);
        $this->assertSame('2026-12-10', $entry->fresh()->term_until->toDateString());

        // A restore brings the link and an open term back; the reapply passes the original day, so the day is the same.
        $entry->forceFill(['user_id' => $this->member->id, 'term_until' => null])->save();
        Carbon::setTestNow('2027-02-01 09:00:00');
        app(AnonymizeMember::class)($this->member->fresh(), $day);
        $this->assertSame('2026-12-10', $entry->fresh()->term_until->toDateString());
        Carbon::setTestNow();
    }

    public function test_ended_member_shows_as_former_from_the_next_day(): void
    {
        $this->endingTerm('2024-01-01', null);
        $day = Carbon::parse('2026-12-10 12:00:00', 'UTC');
        Carbon::setTestNow($day);
        app(AnonymizeMember::class)($this->member->fresh(), $day);

        $board = fn () => preg_match('#<section id="sec-board".*?</section>#s', $this->get('/about')->getContent(), $m) ? $m[0] : '';
        $history = fn () => preg_match('#<section id="sec-history".*?</section>#s', $this->get('/about')->getContent(), $m) ? $m[0] : '';

        // On the day itself: still under "Board Members", without institution or photo.
        $this->assertStringContainsString('Rafael Monteiro', $board());
        $this->assertStringNotContainsString('Porto Games Lab', $board());
        $this->assertStringNotContainsString('Rafael Monteiro', $history());

        Carbon::setTestNow('2026-12-11 12:00:00');
        $this->assertStringNotContainsString('Rafael Monteiro', $board());
        $this->assertStringContainsString('Rafael Monteiro, Board member 2024 to 2026', $history());
        Carbon::setTestNow();
    }
}
