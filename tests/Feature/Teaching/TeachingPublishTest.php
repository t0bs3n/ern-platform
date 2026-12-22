<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\Publication;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use App\Models\User;
use App\Teaching\UnitDraft;
use App\Teaching\WithheldTalks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** R3-03: publishing a version, taking a unit offline, and the list of versions. */
class TeachingPublishTest extends TestCase
{
    use RefreshDatabase;

    private User $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->team = User::factory()->withRoles(Role::LectureTeam)->create();
    }

    /**
     * A unit with a saved draft that is complete for "The whole teaching unit".
     *
     * @param  array<string, mixed>  $draft
     * @param  array<string, mixed>  $columns
     */
    private function drafted(array $draft = [], array $columns = []): TeachingUnit
    {
        $unit = TeachingUnit::factory()->create($columns + ['title' => 'An invented lecture', 'permission_recording' => true]);
        $unit->forceFill([
            'draft' => array_replace(UnitDraft::merge($unit, []), [
                'outcomes' => "Explain one thing\nCompare two things", 'questions_before' => 'What do you expect?', 'questions_seminar' => 'What did you find?',
                'activity' => 'Discuss in pairs.', 'recording_id' => 'abcDEF12345', 'recording_provider' => 'youtube', 'recording_minutes' => 45,
            ], $draft),
            'draft_saved_at' => now()->subMinute(), 'draft_saved_by' => $this->team->id,
        ])->save();

        return $unit->fresh();
    }

    private function publish(TeachingUnit $unit, string $status = 'ready', ?string $stamp = null, array $over = []): TestResponse
    {
        $stamp ??= (string) UnitDraft::stamp($unit->fresh());

        return $this->actingAs($this->team)->from('/admin/teaching/units/'.$unit->id)
            ->post('/admin/teaching/units/'.$unit->id.'/publish', $over + ['status' => $status, 'draft_saved_at' => $stamp]);
    }

    private function assertUnchanged(TeachingUnit $before): void
    {
        $after = $before->fresh();
        $this->assertSame($before->status, $after->status);
        $this->assertSame($before->version_minor, $after->version_minor);
        $this->assertEquals($before->draft, $after->draft);
        $this->assertSame($before->draft_saved_at?->getTimestamp(), $after->draft_saved_at?->getTimestamp());
        $this->assertSame(0, TeachingLog::where('action', TeachingLog::PUBLISHED)->count());
    }

    /** R3-35: after publishing there is no draft again, and a page from before must still be found out. */
    public function test_a_page_from_before_saved_and_published_is_refused(): void
    {
        $unit = $this->drafted();
        $this->publish($unit)->assertSessionHasNoErrors();
        $url = '/admin/teaching/units/'.$unit->id;
        $page = $this->actingAs($this->team)->get($url)->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="draft_saved_at" value="([^"]+)"/', $page, $m));

        $this->put($url, ['title' => 'Corrected by a colleague', 'draft_saved_at' => $m[1]])->assertSessionHasNoErrors();
        $this->publish($unit)->assertSessionHasNoErrors();
        $this->assertNull($unit->fresh()->draft_saved_at);

        $this->put($url, ['title' => 'The old text', 'draft_saved_at' => $m[1]])->assertSessionHasErrors('draft_saved_at');
        $this->assertNull($unit->fresh()->draft_saved_at);
        $this->assertSame('Corrected by a colleague', $unit->fresh()->title);
    }

    public function test_publish_1_0_then_1_1(): void
    {
        $unit = $this->drafted();

        $this->publish($unit)->assertSessionHas('status', 'Version 1.0 is published. Teachers see it on the unit page and in the package.');
        $this->assertSame(0, $unit->fresh()->version_minor);

        $this->actingAs($this->team)->put('/admin/teaching/units/'.$unit->id, ['title' => 'A better title', 'draft_saved_at' => (string) UnitDraft::stamp($unit->fresh())])->assertSessionHasNoErrors();
        $this->publish($unit)->assertSessionHas('status', 'Version 1.1 is published. Teachers see it on the unit page and in the package.');

        $unit->refresh();
        $this->assertSame(1, $unit->version_minor);
        $this->assertSame('A better title', $unit->title);
        $this->assertSame(['1.0', '1.1'], TeachingLog::where('action', TeachingLog::PUBLISHED)->orderBy('id')->pluck('detail')->all());
    }

    public function test_publish_copies_only_present_draft_keys(): void
    {
        $unit = TeachingUnit::factory()->create(['title' => 'Old title', 'activity' => 'Column activity', 'permission_recording' => true]);
        $unit->forceFill([
            'draft' => ['title' => 'New title', 'speaker_line' => 'New speakers (example)', 'topic' => 'New topic', 'level' => 'Doctoral'],
            'draft_saved_at' => now()->subMinute(),
        ])->save();

        $this->publish($unit, 'draft')->assertSessionHasNoErrors();

        $unit->refresh();
        $this->assertSame('New title', $unit->title);
        $this->assertSame('New topic', $unit->topic);
        $this->assertSame('Column activity', $unit->activity);
    }

    public function test_publish_syncs_readings_with_positions(): void
    {
        [$a, $b, $c, $old] = Publication::factory()->count(4)->create();
        $unit = $this->drafted(['publication_ids' => [$c->id, $a->id, $b->id]]);
        $unit->publications()->sync([$old->id => ['position' => 1]]);

        $this->publish($unit)->assertSessionHasNoErrors();

        $this->assertSame([$c->id, $a->id, $b->id], $unit->fresh()->publications()->pluck('publications.id')->all());
        $this->assertSame([1, 2, 3], DB::table('teaching_unit_publication')->where('teaching_unit_id', $unit->id)->orderBy('position')->pluck('position')->map(fn ($p) => (int) $p)->all());
    }

    public function test_a_draft_without_readings_leaves_the_published_readings_alone(): void
    {
        $p = Publication::factory()->create();
        $unit = $this->drafted();
        $draft = $unit->draft;
        unset($draft['publication_ids']);
        $unit->forceFill(['draft' => $draft])->save();
        $unit->publications()->sync([$p->id => ['position' => 1]]);

        $this->publish($unit)->assertSessionHasNoErrors();

        $this->assertSame([$p->id], $unit->fresh()->publications()->pluck('publications.id')->all());
    }

    public function test_publish_clears_draft_stamp_and_saver_together(): void
    {
        $unit = $this->drafted();

        $this->publish($unit)->assertSessionHasNoErrors();

        $unit->refresh();
        $this->assertNull($unit->draft);
        $this->assertNull($unit->draft_saved_at);
        $this->assertNull($unit->draft_saved_by);
        $this->assertNotNull($unit->published_at);
        $this->assertSame(TeachingUnit::READY, $unit->status);
    }

    public function test_publish_leaves_permissions_slug_and_slides_untouched(): void
    {
        $unit = $this->drafted(
            ['slug' => 'hacked', 'status' => 'draft', 'permission_recording' => false, 'permission_slides_adapt' => true, 'slides_path' => 'evil.pdf', 'version_minor' => 99, 'permissions_source' => 'paper'],
            ['slug' => 'a-fixed-address', 'slides_path' => 'slides/real.pdf', 'slides_ext' => 'pdf', 'permission_slides_share' => true, 'permissions_source' => 'online'],
        );

        $this->publish($unit)->assertSessionHasNoErrors();

        $unit->refresh();
        $this->assertSame('a-fixed-address', $unit->slug);
        $this->assertSame('slides/real.pdf', $unit->slides_path);
        $this->assertTrue($unit->permission_recording);
        $this->assertTrue($unit->permission_slides_share);
        $this->assertFalse($unit->permission_slides_adapt);
        $this->assertSame('online', $unit->permissions_source);
        $this->assertSame(0, $unit->version_minor);
        $this->assertSame(TeachingUnit::READY, $unit->status);
    }

    public function test_publish_without_a_draft_is_refused(): void
    {
        $unit = TeachingUnit::factory()->create();

        $this->publish($unit, 'draft')->assertSessionHasErrors(['draft' => 'Save a draft first.']);

        $this->assertNull($unit->fresh()->version_minor);
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_publish_refuses_a_stale_stamp(): void
    {
        $unit = $this->drafted();

        $this->publish($unit, 'ready', '1')->assertSessionHasErrors(['draft_saved_at' => 'Someone else saved this draft in the meantime. Reload the page.']);
        $this->publish($unit, 'ready', '')->assertSessionHasErrors('draft_saved_at');

        $this->assertUnchanged($unit);
    }

    public function test_a_second_press_does_not_publish_twice(): void
    {
        $unit = $this->drafted();
        $stamp = (string) $unit->draft_saved_at->getTimestamp();

        $this->publish($unit, 'ready', $stamp)->assertSessionHasNoErrors();
        $this->publish($unit, 'ready', $stamp)->assertSessionHasErrors(['draft' => 'Save a draft first.']);

        $this->assertSame(0, $unit->fresh()->version_minor);
        $this->assertSame(1, TeachingLog::where('action', TeachingLog::PUBLISHED)->count());
    }

    public function test_publish_requires_speaker_line_topic_and_level(): void
    {
        $unit = $this->drafted(['speaker_line' => null, 'topic' => '', 'level' => null]);

        $this->publish($unit, 'draft')->assertSessionHasErrors([
            'speaker_line' => 'Enter the speakers and institutions.', 'topic' => 'Enter a topic.', 'level' => 'Please choose one.',
        ]);

        $this->assertUnchanged($unit);
    }

    public function test_recording_level_requires_recording_length_and_permission(): void
    {
        $unit = $this->drafted(['recording_id' => null, 'recording_provider' => null, 'recording_minutes' => 0], ['permission_recording' => false]);

        $this->publish($unit, 'recording')->assertSessionHasErrors([
            'recording_id' => 'Add the link to the recording.', 'recording_minutes' => 'Enter the length in minutes.',
            'permission_recording' => 'The speaker has not allowed the recording to be shown yet.',
        ]);
        $this->assertUnchanged($unit);

        $this->publish($unit, 'draft')->assertSessionHasNoErrors();
        $this->assertSame(TeachingUnit::DRAFT, $unit->fresh()->status);
    }

    public function test_the_length_of_the_recording_has_limits(): void
    {
        foreach ([181, 'abc', -3] as $minutes) {
            $unit = $this->drafted(['recording_minutes' => $minutes]);
            $this->publish($unit, 'recording')->assertSessionHasErrors(['recording_minutes' => 'Enter the length in minutes.']);
        }
        $unit = $this->drafted(['recording_minutes' => 180]);
        $this->publish($unit, 'recording')->assertSessionHasNoErrors();
    }

    public function test_the_permission_is_read_from_the_stored_row_not_the_form(): void
    {
        $unit = $this->drafted([], ['permission_recording' => false]);

        $this->publish($unit, 'ready', null, ['permission_recording' => '1'])->assertSessionHasErrors('permission_recording');

        $this->assertSame(TeachingUnit::DRAFT, $unit->fresh()->status);
        $this->assertCount(0, TeachingUnit::public()->get());
    }

    public function test_whole_unit_requires_outcomes_questions_and_activity(): void
    {
        $unit = $this->drafted(['outcomes' => null, 'questions_before' => "\n", 'questions_seminar' => null, 'activity' => '']);

        $this->publish($unit, 'ready')->assertSessionHasErrors([
            'outcomes' => 'Enter at least one learning outcome.', 'questions_before' => 'Enter at least one question.',
            'questions_seminar' => 'Enter at least one question.', 'activity' => 'Describe the activity.',
        ]);
        $this->assertUnchanged($unit);

        // The same draft is fine for the recording level, which does not ask for these.
        $this->publish($unit, 'recording')->assertSessionHasNoErrors();
        $this->assertSame(TeachingUnit::RECORDING, $unit->fresh()->status);
    }

    public function test_errors_show_on_their_fields_and_in_the_publish_card(): void
    {
        $unit = $this->drafted(['outcomes' => null, 'recording_id' => null], ['permission_recording' => false]);

        $this->actingAs($this->team)->followingRedirects()->from('/admin/teaching/units/'.$unit->id)
            ->post('/admin/teaching/units/'.$unit->id.'/publish', ['status' => 'ready', 'draft_saved_at' => (string) $unit->draft_saved_at->getTimestamp()])
            ->assertOk()
            ->assertSee('Enter at least one learning outcome.')->assertSee('Add the link to the recording.')
            ->assertSee('The speaker has not allowed the recording to be shown yet.')
            ->assertSee('<option value="ready" selected>', false);
    }

    public function test_a_hand_edited_draft_that_is_too_long_is_refused(): void
    {
        $unit = $this->drafted(['topic' => str_repeat('t', 61), 'activity' => str_repeat('a', 1501), 'outcomes' => str_repeat("x\n", 11)]);

        $this->publish($unit, 'ready')->assertSessionHasErrors(['topic' => 'This is too long.', 'activity' => 'This is too long.', 'outcomes' => 'At most 10 lines of 300 characters each.']);

        $this->assertUnchanged($unit);
    }

    public function test_publish_refuses_a_reading_that_is_hidden_now(): void
    {
        $p = Publication::factory()->create();
        $unit = $this->drafted(['publication_ids' => [$p->id]]);
        $p->forceFill(['status' => Publication::HIDDEN])->save();

        $this->publish($unit)->assertSessionHasErrors(['publication_ids' => 'A reading is no longer in the research database. Remove it before publishing.']);
        $this->assertUnchanged($unit);

        $merged = Publication::factory()->create();
        DB::table('publications')->where('id', $merged->id)->update(['status' => Publication::MERGED]);
        $unit = $this->drafted(['publication_ids' => [$merged->id]]);
        $this->publish($unit)->assertSessionHasErrors('publication_ids');
        $this->assertUnchanged($unit);
        $this->assertSame(0, DB::table('teaching_unit_publication')->count());
    }

    public function test_publish_refuses_a_forged_status(): void
    {
        $unit = $this->drafted();

        foreach (['live', '', ['ready']] as $status) {
            $this->publish($unit, 'x', null, ['status' => $status])->assertSessionHasErrors(['status' => 'Please choose one.']);
        }
        $this->actingAs($this->team)->post('/admin/teaching/units/'.$unit->id.'/publish', ['draft_saved_at' => ['x'], 'status' => 'ready'])->assertSessionHasErrors('draft_saved_at');

        $this->assertUnchanged($unit);
    }

    public function test_a_withheld_title_is_refused_on_publish(): void
    {
        $rawRow = DB::table('teaching_units')->insertGetId([
            'slug' => 'raw-withheld', 'title' => 'Equality Work in Esports', 'speaker_line' => 'X (example)', 'topic' => 'T', 'level' => 'Master',
            'prerequisites' => 'None', 'status' => 'draft', 'draft' => json_encode(['title' => 'Fine title']), 'draft_saved_at' => now()->subMinute(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($this->team)->post('/admin/teaching/units/'.$rawRow.'/publish', ['status' => 'draft', 'draft_saved_at' => (string) now()->subMinute()->getTimestamp()])
            ->assertSessionHasErrors(['title' => WithheldTalks::MESSAGE]);
        $this->assertNull(DB::table('teaching_units')->where('id', $rawRow)->value('version_minor'));

        $unit = $this->drafted();
        DB::table('teaching_units')->where('id', $unit->id)->update(['draft' => json_encode(['title' => 'Being an Esports Fan Across Borders: a talk'] + $unit->draft)]);
        $this->publish($unit, 'draft')->assertSessionHasErrors(['title' => WithheldTalks::MESSAGE]);

        $this->assertNull($unit->fresh()->version_minor);
        $this->assertSame('An invented lecture', $unit->fresh()->title);
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_publish_logs_published_with_version_and_actor(): void
    {
        $unit = $this->drafted(['title' => 'A title that must not be logged']);

        $this->publish($unit)->assertSessionHasNoErrors();

        $line = TeachingLog::where('action', TeachingLog::PUBLISHED)->sole();
        $this->assertSame($this->team->id, $line->actor_id);
        $this->assertSame($unit->id, $line->teaching_unit_id);
        $this->assertSame('1.0', $line->detail);
    }

    public function test_publish_ready_makes_the_unit_public(): void
    {
        $unit = $this->drafted();

        $this->publish($unit, 'ready');

        $this->assertTrue($unit->fresh()->isPublic());
        $this->assertSame([$unit->id], TeachingUnit::public()->pluck('id')->all());
    }

    public function test_nothing_yet_keeps_the_unit_out_of_public(): void
    {
        $unit = $this->drafted();

        $this->publish($unit, 'draft')->assertSessionHasNoErrors();

        $this->assertSame(0, $unit->fresh()->version_minor);
        $this->assertCount(0, TeachingUnit::public()->get());
    }

    public function test_take_offline_removes_the_unit_from_public_and_keeps_version_draft_and_readings(): void
    {
        $p = Publication::factory()->create();
        $unit = TeachingUnit::factory()->ready()->create();
        $unit->publications()->sync([$p->id => ['position' => 1]]);
        $unit->forceFill(['draft' => ['title' => 'Draft title'], 'draft_saved_at' => now()->subMinute()])->save();
        $this->assertCount(1, TeachingUnit::public()->get());

        $this->actingAs($this->team)->post('/admin/teaching/units/'.$unit->id.'/offline')->assertSessionHas('status', 'The unit is offline. Nothing is deleted.');

        $unit->refresh();
        $this->assertSame(TeachingUnit::DRAFT, $unit->status);
        $this->assertSame(0, $unit->version_minor);
        $this->assertSame(['title' => 'Draft title'], $unit->draft);
        $this->assertSame([$p->id], $unit->publications()->pluck('publications.id')->all());
        $this->assertCount(0, TeachingUnit::public()->get());
    }

    public function test_take_offline_logs_offline_with_actor(): void
    {
        $unit = TeachingUnit::factory()->recordingOnly()->create(['version_minor' => 3]);

        $this->actingAs($this->team)->post('/admin/teaching/units/'.$unit->id.'/offline');

        $line = TeachingLog::sole();
        $this->assertSame(TeachingLog::OFFLINE, $line->action);
        $this->assertSame($this->team->id, $line->actor_id);
        $this->assertSame($unit->id, $line->teaching_unit_id);
        $this->assertSame('1.3', $line->detail);
    }

    public function test_take_offline_twice_is_harmless(): void
    {
        $unit = TeachingUnit::factory()->ready()->create();
        $this->actingAs($this->team)->post('/admin/teaching/units/'.$unit->id.'/offline');

        $this->actingAs($this->team)->post('/admin/teaching/units/'.$unit->id.'/offline')->assertSessionHas('status', 'The unit is offline already.');

        $this->assertSame(1, TeachingLog::count());
        $this->assertSame(TeachingUnit::DRAFT, $unit->fresh()->status);
    }

    public function test_take_offline_of_a_withheld_row_changes_nothing(): void
    {
        $id = DB::table('teaching_units')->insertGetId([
            'slug' => 'raw-withheld', 'title' => 'Equality Work in Esports', 'speaker_line' => 'X (example)', 'topic' => 'T', 'level' => 'Master',
            'prerequisites' => 'None', 'status' => 'ready', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($this->team)->post('/admin/teaching/units/'.$id.'/offline')->assertSessionHasErrors(['draft' => WithheldTalks::MESSAGE]);

        $this->assertSame('ready', DB::table('teaching_units')->where('id', $id)->value('status'));
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_the_offline_button_shows_only_for_a_published_unit(): void
    {
        $live = TeachingUnit::factory()->ready()->create();
        $off = TeachingUnit::factory()->create();

        $this->actingAs($this->team)->get('/admin/teaching/units/'.$live->id)->assertSee('Take offline')
            ->assertSee('The unit disappears from the library at once. Nothing is deleted.');
        $this->actingAs($this->team)->get('/admin/teaching/units/'.$off->id)->assertDontSee('Take offline');
    }

    private function logLine(TeachingUnit $unit, string $version, string $when): void
    {
        Carbon::setTestNow($when);
        TeachingLog::write(TeachingLog::PUBLISHED, $this->team->id, $unit->id, null, $version);
        Carbon::setTestNow();
    }

    public function test_versions_list_newest_first(): void
    {
        $unit = TeachingUnit::factory()->ready()->create(['version_minor' => 3, 'published_at' => '2026-04-01 10:00:00']);
        $this->logLine($unit, '1.0', '2026-01-10 10:00:00');
        $this->logLine($unit, '1.2', '2026-03-15 10:00:00');
        $this->logLine($unit, '1.1', '2026-02-12 10:00:00');
        $this->logLine($unit, '1.3', '2026-04-01 10:00:00');

        $this->actingAs($this->team)->get('/admin/teaching/units/'.$unit->id)->assertOk()
            ->assertSeeInOrder(['Versions', '1.3 published on 1 April 2026', '1.2 published on 15 March 2026', '1.1 published on 12 February 2026', '1.0 published on 10 January 2026'])
            ->assertDontSee('Older versions are not listed.');
    }

    public function test_versions_list_says_older_versions_are_not_listed_after_old_lines_are_deleted(): void
    {
        $unit = TeachingUnit::factory()->ready()->create(['version_minor' => 2, 'published_at' => now()->subDay()]);
        $this->logLine($unit, '1.0', now()->subYears(3)->toDateTimeString());
        $this->logLine($unit, '1.1', now()->subMonths(2)->toDateTimeString());
        $this->logLine($unit, '1.2', now()->subDay()->toDateTimeString());
        $page = fn () => $this->actingAs($this->team)->get('/admin/teaching/units/'.$unit->id);

        $page()->assertDontSee('Older versions are not listed.');

        Artisan::call('ern:delete-old-logs');

        $page()->assertSee('1.2 published on')->assertSee('1.1 published on')->assertDontSee('1.0 published on')
            ->assertSeeInOrder(['1.1 published on', 'Older versions are not listed.']);
    }

    public function test_the_first_version_has_no_older_ones(): void
    {
        $unit = TeachingUnit::factory()->ready()->create(['version_minor' => 0, 'published_at' => now()]);

        $this->actingAs($this->team)->get('/admin/teaching/units/'.$unit->id)->assertSee('>Versions</p>', false)->assertDontSee('Older versions are not listed.');
    }

    public function test_versions_list_is_absent_for_a_never_published_unit(): void
    {
        $unit = TeachingUnit::factory()->create();

        $this->actingAs($this->team)->get('/admin/teaching/units/'.$unit->id)->assertOk()->assertDontSee('>Versions</p>', false);
    }

    public function test_versions_of_other_units_are_not_mixed_in(): void
    {
        $unit = TeachingUnit::factory()->ready()->create(['version_minor' => 1, 'published_at' => now()]);
        $other = TeachingUnit::factory()->ready()->create(['version_minor' => 5, 'published_at' => now()]);
        $this->logLine($other, '1.4', '2026-01-01 10:00:00');

        $this->actingAs($this->team)->get('/admin/teaching/units/'.$unit->id)->assertDontSee('1.4 published on');
    }

    public function test_publish_button_disabled_without_a_draft_with_save_a_draft_first(): void
    {
        $unit = TeachingUnit::factory()->create();

        $html = $this->actingAs($this->team)->get('/admin/teaching/units/'.$unit->id)->assertSee('Save a draft first.')->assertSee('Publishing uses the saved draft. Save your changes first.')->getContent();

        $this->assertMatchesRegularExpression('/<button[^>]*type="submit"[^>]*disabled[^>]*>\s*Publish version 1\.0\s*<\/button>/', $html);
        $this->assertStringContainsString('Publishing changes the unit page, the class plans and the package. Nobody is notified. Teachers see the new version number.', $html);

        $drafted = $this->drafted();
        $html = $this->actingAs($this->team)->get('/admin/teaching/units/'.$drafted->id)->assertDontSee('Save a draft first.')->getContent();
        $this->assertDoesNotMatchRegularExpression('/<button[^>]*disabled[^>]*>\s*Publish version/', $html);
        $this->assertMatchesRegularExpression('/btn btn-primary x-btn-sm"[^>]*>\s*Publish version 1\.0/', $html);
    }

    public function test_the_publish_card_offers_the_three_choices(): void
    {
        $unit = TeachingUnit::factory()->recordingOnly()->create();

        $this->actingAs($this->team)->get('/admin/teaching/units/'.$unit->id)
            ->assertSee('What is public after publishing')->assertSee('Nothing yet')
            ->assertSee('The recording, the transcript and the reading list')->assertSee('The whole teaching unit')
            ->assertSee('<option value="recording" selected>', false);
    }

    public function test_save_the_draft_is_an_outline_button(): void
    {
        $unit = TeachingUnit::factory()->create();

        $html = $this->actingAs($this->team)->get('/admin/teaching/units/'.$unit->id)->getContent();

        $this->assertMatchesRegularExpression('/class="btn btn-outline x-btn-sm" type="submit">Save the draft</', $html);
    }

    public function test_a_deleted_reading_can_be_removed_and_then_the_unit_publishes(): void
    {
        $p = Publication::factory()->create();
        $unit = $this->drafted(['publication_ids' => [$p->id]]);
        DB::table('publications')->where('id', $p->id)->delete();
        $this->publish($unit)->assertSessionHasErrors('publication_ids');

        $this->actingAs($this->team)->delete('/admin/teaching/units/'.$unit->id.'/readings/'.$p->id, ['draft_saved_at' => (string) $unit->fresh()->draft_saved_at->getTimestamp()])
            ->assertSessionHasNoErrors();
        $this->publish($unit)->assertSessionHasNoErrors();

        $this->assertSame(0, $unit->fresh()->version_minor);
    }

    public function test_a_draft_with_more_than_ten_readings_is_refused(): void
    {
        $ids = Publication::factory()->count(11)->create()->pluck('id')->all();
        $unit = $this->drafted(['publication_ids' => $ids]);

        $this->publish($unit)->assertSessionHasErrors(['publication_ids' => 'At most 10 essential readings.']);

        $this->assertUnchanged($unit);
    }

    public function test_nothing_yet_on_a_live_unit_takes_it_out_of_public_with_a_new_version(): void
    {
        $unit = TeachingUnit::factory()->ready()->create();
        $unit->forceFill(['draft' => UnitDraft::merge($unit, []), 'draft_saved_at' => now()->subMinute()])->save();
        $this->assertCount(1, TeachingUnit::public()->get());

        $this->publish($unit, 'draft')->assertSessionHas('status', 'Version 1.1 is saved. Nothing is public.');

        $this->assertCount(0, TeachingUnit::public()->get());
        $this->assertSame(1, $unit->fresh()->version_minor);
        $this->assertSame('1.1', TeachingLog::where('action', TeachingLog::PUBLISHED)->sole()->detail);
    }

    public function test_take_offline_works_when_the_draft_holds_a_withheld_title(): void
    {
        $unit = TeachingUnit::factory()->ready()->create();
        DB::table('teaching_units')->where('id', $unit->id)->update(['draft' => json_encode(['title' => 'Equality Work in Esports']), 'draft_saved_at' => now()]);

        $this->actingAs($this->team)->post('/admin/teaching/units/'.$unit->id.'/offline')->assertSessionHasNoErrors();

        $unit->refresh();
        $this->assertSame(TeachingUnit::DRAFT, $unit->status);
        $this->assertNull($unit->draft);
        $this->assertSame(1, TeachingLog::where('action', TeachingLog::OFFLINE)->count());
    }
}
