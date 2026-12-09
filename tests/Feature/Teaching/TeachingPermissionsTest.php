<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Mail\ProposalNews as ProposalNewsMail;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use App\Models\User;
use App\Teaching\PermissionTexts;
use App\Teaching\ProposalNews as News;
use App\Teaching\UnitPermissions;
use App\Teaching\WithheldTalks;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** R3-05: the speaker's permissions in the editor. */
class TeachingPermissionsTest extends TestCase
{
    use MakesMyLectures;
    use RefreshDatabase;

    private User $team;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-08 12:00:00', 'UTC'));
        $this->team = User::factory()->withRoles(Role::LectureTeam)->create();
        $this->admin = User::factory()->withRoles(Role::Admin)->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * What the form sends: the three boxes that are ticked, an optional paper date, and the stamp of the stored row.
     *
     * @param  list<string>  $ticked  column names of the ticked boxes
     */
    private function save(User $user, TeachingUnit $unit, array $ticked, ?string $date = null, ?string $stamp = null, array $extra = []): TestResponse
    {
        $body = ['permissions_stamp' => $stamp ?? UnitPermissions::fingerprint($unit->fresh())] + $extra;
        foreach ($ticked as $column) {
            $body[$column] = '1';
        }
        if ($date !== null) {
            $body['permissions_paper_date'] = $date;
        }

        return $this->actingAs($user)->from('/admin/teaching/units/'.$unit->id)->put('/admin/teaching/units/'.$unit->id.'/permissions', $body);
    }

    private function unit(array $columns = []): TeachingUnit
    {
        return TeachingUnit::factory()->recordingOnly()->create($columns + ['permission_recording' => false]);
    }

    /** @return array<string, mixed> */
    private function row(TeachingUnit $unit): array
    {
        return (array) DB::table('teaching_units')->where('id', $unit->id)->first();
    }

    private function assertNothingChanged(TeachingUnit $unit, array $before): void
    {
        $this->assertSame($before, $this->row($unit));
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_permissions_are_saved_and_logged_with_the_text_version(): void
    {
        $unit = $this->unit();

        $this->save($this->team, $unit, ['permission_recording', 'permission_slides_share'], '2026-11-02')
            ->assertSessionHasNoErrors()
            ->assertRedirect('/admin/teaching/units/'.$unit->id.'#permissions')
            ->assertSessionHas('status', 'The permissions are saved. They apply at once.');

        $unit->refresh();
        $this->assertTrue($unit->permission_recording);
        $this->assertTrue($unit->permission_slides_share);
        $this->assertFalse($unit->permission_slides_adapt);
        $this->assertSame('paper', $unit->permissions_source);
        // Midnight in Oslo (UTC+1 in November), stored in UTC.
        $this->assertSame('2026-11-01 23:00:00', $unit->permissions_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(PermissionTexts::VERSION, $unit->permissions_text_version);
        $this->assertNull($unit->permission_withdrawn_at);

        $log = TeachingLog::sole();
        $this->assertSame('permissions', $log->action);
        $this->assertSame($this->team->id, $log->actor_id);
        $this->assertSame($unit->id, $log->teaching_unit_id);
        $this->assertSame('rec=1 share=1 adapt=0 paper 2026-11-02 q2-2026-12-07', $log->detail);
        $this->assertLessThanOrEqual(60, strlen($log->detail));
    }

    public function test_the_editor_shows_the_three_labels_and_the_source_line(): void
    {
        $unit = $this->unit();
        $page = $this->actingAs($this->team)->get('/admin/teaching/units/'.$unit->id);
        $page->assertSee('Permissions of the speaker')->assertSee('No permission recorded yet.')->assertSee('Save the permissions');
        foreach (PermissionTexts::LABELS as $label) {
            $page->assertSee($label);
        }

        $this->save($this->team, $unit, ['permission_recording'], '2026-11-02');
        $this->actingAs($this->team)->get('/admin/teaching/units/'.$unit->id)->assertSee('Given on paper, dated 2 November 2026.');

        $unit->forceFill(['permissions_source' => 'online', 'permissions_at' => Carbon::parse('2026-10-05 08:00:00', 'UTC')])->save();
        $this->actingAs($this->team)->get('/admin/teaching/units/'.$unit->id)->assertSee('Given by the speaker in My lectures on 5 October 2026.');
    }

    public function test_unticking_the_recording_hides_the_unit_at_once(): void
    {
        $unit = $this->unit(['title' => 'An invented lecture on tomorrow', 'permission_recording' => true, 'permission_slides_share' => true, 'permissions_source' => 'paper',
            'permissions_at' => '2026-11-01 23:00:00', 'permissions_text_version' => 'q2-2026-12-07']);
        $this->get('/teaching')->assertSee('An invented lecture on tomorrow');

        $this->save($this->team, $unit, ['permission_slides_share'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'The unit is offline until the recording may be shown again.');

        $this->get('/teaching')->assertDontSee('An invented lecture on tomorrow');
        $unit->refresh();
        $this->assertFalse($unit->permission_recording);
        // Taking away keeps the proof of what is left: source, date and version.
        $this->assertSame('paper', $unit->permissions_source);
        $this->assertSame('2026-11-01 23:00:00', $unit->permissions_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('q2-2026-12-07', $unit->permissions_text_version);
        $this->assertSame('rec=0 share=1 adapt=0 paper 2026-11-02 q2-2026-12-07', TeachingLog::sole()->detail);

        // The permission comes back: the unit is on the library again (status was not changed).
        $this->save($this->team, $unit, ['permission_recording', 'permission_slides_share'], '2026-12-01')->assertSessionHasNoErrors();
        $this->get('/teaching')->assertSee('An invented lecture on tomorrow');
    }

    public function test_giving_a_permission_needs_the_paper_date(): void
    {
        $unit = $this->unit();
        $before = $this->row($unit);

        $this->save($this->team, $unit, ['permission_recording'])->assertSessionHasErrors(['permissions_paper_date' => 'Enter the date on the paper.']);
        $this->save($this->team, $unit, ['permission_recording'], '2026-02-31')->assertSessionHasErrors('permissions_paper_date');
        $this->save($this->team, $unit, ['permission_recording'], 'yesterday')->assertSessionHasErrors('permissions_paper_date');

        $this->assertNothingChanged($unit, $before);
    }

    public function test_a_paper_date_in_the_future_is_refused(): void
    {
        $unit = $this->unit();
        $before = $this->row($unit);

        $this->save($this->team, $unit, ['permission_recording'], '2026-12-09')->assertSessionHasErrors(['permissions_paper_date' => 'The date cannot be in the future.']);
        $this->assertNothingChanged($unit, $before);

        // Today in Oslo is allowed, also late in the evening UTC of the day before.
        Carbon::setTestNow(Carbon::parse('2026-12-08 23:30:00', 'UTC'));
        $this->save($this->team, $unit, ['permission_recording'], '2026-12-09')->assertSessionHasNoErrors();
    }

    public function test_adapt_without_share_is_refused(): void
    {
        $unit = $this->unit();
        $before = $this->row($unit);

        $this->save($this->team, $unit, ['permission_recording', 'permission_slides_adapt'], '2026-11-02')
            ->assertSessionHasErrors(['permission_slides_adapt' => 'Teachers may adapt the slides only when the slides may be shared.']);

        $this->assertNothingChanged($unit, $before);

        // Taking share away while adapt stays ticked is the same refusal.
        $unit = $this->unit(['permission_slides_share' => true, 'permission_slides_adapt' => true]);
        $before = $this->row($unit);
        $this->save($this->team, $unit, ['permission_slides_adapt'])->assertSessionHasErrors('permission_slides_adapt');
        $this->assertNothingChanged($unit, $before);
    }

    public function test_nothing_to_change_says_so(): void
    {
        $unit = $this->unit(['permission_recording' => true]);
        $before = $this->row($unit);

        $this->save($this->team, $unit, ['permission_recording'])->assertSessionHasErrors(['permissions' => 'Nothing changed.']);

        $this->assertNothingChanged($unit, $before);
    }

    public function test_a_forged_list_is_a_validation_error(): void
    {
        $unit = $this->unit();
        $before = $this->row($unit);

        $this->save($this->team, $unit, [], '2026-11-02', null, ['permission_recording' => ['1', '1']])->assertSessionHasErrors('permission_recording');
        $this->save($this->team, $unit, [], '2026-11-02', null, ['permission_slides_share' => 'yes'])->assertSessionHasErrors('permission_slides_share');
        $this->save($this->team, $unit, ['permission_recording'], null, null, ['permissions_paper_date' => ['2026-11-02']])->assertSessionHasErrors('permissions_paper_date');
        $this->save($this->team, $unit, ['permission_recording'], '2026-11-02', 'short')->assertSessionHasErrors('permissions_stamp');

        $this->assertNothingChanged($unit, $before);
    }

    public function test_a_stale_form_is_refused_and_checked_against_the_stored_row(): void
    {
        $unit = $this->unit(['permission_recording' => true]);
        $loaded = UnitPermissions::fingerprint($unit->fresh());

        // Someone else records more, after the form was loaded.
        $this->save($this->admin, $unit, ['permission_recording', 'permission_slides_share'], '2026-11-02')->assertSessionHasNoErrors();
        $afterOther = $this->row($unit);
        $logs = TeachingLog::count();

        // The old form would now take the recording away. The stored row has more than the form knew.
        $this->save($this->team, $unit, [], null, $loaded)->assertSessionHasErrors(['permissions' => 'The permissions changed in the meantime. Reload the page.']);

        $this->assertSame($afterOther, $this->row($unit));
        $this->assertSame($logs, TeachingLog::count());

        // A made-up stamp is refused the same way.
        $this->save($this->team, $unit, [], null, str_repeat('a', 64))->assertSessionHasErrors('permissions');
        $this->assertSame($afterOther, $this->row($unit));
    }

    public function test_after_an_online_withdrawal_the_lecture_team_cannot_give_it_back_and_nothing_changes(): void
    {
        $unit = $this->unit(['permissions_source' => 'online', 'permissions_at' => '2026-10-05 08:00:00', 'permissions_text_version' => 'q2-2026-12-07',
            'permission_withdrawn_at' => '2026-12-01 10:00:00']);
        $before = $this->row($unit);

        $this->save($this->team, $unit, ['permission_recording'], '2026-12-05')
            ->assertSessionHasErrors(['permissions' => 'The speaker withdrew a permission in My lectures. Only the speaker, or an admin with a paper permission dated later, can give it back.']);

        $this->assertNothingChanged($unit, $before);
        // The boxes that are off cannot be ticked on the page.
        $this->actingAs($this->team)->get('/admin/teaching/units/'.$unit->id)
            ->assertSee('The speaker withdrew a permission in My lectures.')
            ->assertSeeHtml('id="f-permission_recording"')
            ->assertSeeInOrder(['id="f-permission_recording"', 'disabled', 'The recording and its transcript may be shown and linked']);
    }

    public function test_after_an_online_withdrawal_the_lecture_team_may_still_take_away(): void
    {
        $unit = $this->unit(['permission_slides_share' => true, 'permission_slides_adapt' => true, 'permissions_source' => 'online',
            'permissions_at' => '2026-10-05 08:00:00', 'permissions_text_version' => 'q2-2026-12-07', 'permission_withdrawn_at' => '2026-12-01 10:00:00']);

        $this->save($this->team, $unit, ['permission_slides_share'])->assertSessionHasNoErrors();

        $unit->refresh();
        $this->assertTrue($unit->permission_slides_share);
        $this->assertFalse($unit->permission_slides_adapt);
        $this->assertSame('online', $unit->permissions_source);
        $this->assertSame('2026-10-05 08:00:00', $unit->permissions_at->utc()->format('Y-m-d H:i:s'));
        $this->assertNotNull($unit->permission_withdrawn_at);
        $this->assertSame('rec=0 share=1 adapt=0 online 2026-10-05 q2-2026-12-07', TeachingLog::sole()->detail);
    }

    public function test_an_admin_paper_date_before_the_withdrawal_is_refused(): void
    {
        // Withdrawn on 1 December 2026 at 23:30 UTC, which is 2 December in Oslo.
        $unit = $this->unit(['permissions_source' => 'online', 'permission_withdrawn_at' => '2026-12-01 23:30:00']);
        $before = $this->row($unit);

        foreach (['2026-11-30', '2026-12-01', '2026-12-02'] as $date) {
            $this->save($this->admin, $unit, ['permission_recording'], $date)
                ->assertSessionHasErrors(['permissions_paper_date' => "The paper must be dated after the speaker's withdrawal on 2 December 2026."]);
        }

        $this->assertNothingChanged($unit, $before);
    }

    public function test_an_admin_paper_date_in_the_future_is_refused(): void
    {
        $unit = $this->unit(['permissions_source' => 'online', 'permission_withdrawn_at' => '2026-12-01 10:00:00']);
        $before = $this->row($unit);

        $this->save($this->admin, $unit, ['permission_recording'], '2026-12-09')->assertSessionHasErrors(['permissions_paper_date' => 'The date cannot be in the future.']);

        $this->assertNothingChanged($unit, $before);
    }

    public function test_an_admin_paper_date_after_the_withdrawal_is_accepted_and_logged(): void
    {
        $unit = $this->unit(['permissions_source' => 'online', 'permissions_at' => '2026-10-05 08:00:00', 'permission_withdrawn_at' => '2026-12-01 10:00:00']);

        $this->save($this->admin, $unit, ['permission_recording'], '2026-12-02')->assertSessionHasNoErrors();

        $unit->refresh();
        $this->assertTrue($unit->permission_recording);
        $this->assertSame('paper', $unit->permissions_source);
        $this->assertSame('2026-12-01 23:00:00', $unit->permissions_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(PermissionTexts::VERSION, $unit->permissions_text_version);
        // The withdrawal stays on record: the lecture team still cannot give anything else back.
        $this->assertNotNull($unit->permission_withdrawn_at);
        $log = TeachingLog::sole();
        $this->assertSame($this->admin->id, $log->actor_id);
        $this->assertSame('rec=1 share=0 adapt=0 paper 2026-12-02 q2-2026-12-07', $log->detail);

        $this->save($this->team, $unit, ['permission_recording', 'permission_slides_share'], '2026-12-05')->assertSessionHasErrors('permissions');
    }

    public function test_withdrawing_both_slide_permissions_deletes_published_and_draft_files(): void
    {
        Storage::fake('local');
        $published = 'teaching/units/1/slides-'.str_repeat('a', 40).'.pdf';
        $draftFile = 'teaching/units/1/slides-'.str_repeat('b', 40).'.pptx';
        Storage::disk('local')->put($published, 'one');
        Storage::disk('local')->put($draftFile, 'two');
        $unit = $this->unit(['permission_recording' => true, 'permission_slides_share' => true, 'permission_slides_adapt' => true, 'permissions_source' => 'paper',
            'permissions_at' => '2026-11-01 23:00:00', 'permissions_text_version' => 'q2-2026-12-07', 'slides_path' => $published, 'slides_ext' => 'pdf',
            'draft' => ['title' => 'A draft', 'slides_path' => $draftFile, 'slides_ext' => 'pptx'], 'draft_saved_at' => now()->subMinute()]);

        $this->save($this->team, $unit, ['permission_recording'])->assertSessionHasNoErrors();

        Storage::disk('local')->assertMissing($published);
        Storage::disk('local')->assertMissing($draftFile);
        $unit->refresh();
        $this->assertNull($unit->slides_path);
        $this->assertNull($unit->slides_ext);
        $this->assertSame(['title' => 'A draft'], $unit->draft);
        $this->assertFalse($unit->permission_slides_share);
        $this->assertFalse($unit->permission_slides_adapt);
        $this->assertSame('rec=1 share=0 adapt=0 paper 2026-11-02 q2-2026-12-07', TeachingLog::sole()->detail);
    }

    public function test_taking_away_only_adapt_keeps_the_slides(): void
    {
        Storage::fake('local');
        $path = 'teaching/units/1/slides-'.str_repeat('a', 40).'.pdf';
        Storage::disk('local')->put($path, 'one');
        $unit = $this->unit(['permission_slides_share' => true, 'permission_slides_adapt' => true, 'slides_path' => $path, 'slides_ext' => 'pdf']);

        $this->save($this->team, $unit, ['permission_slides_share'])->assertSessionHasNoErrors();

        Storage::disk('local')->assertExists($path);
        $this->assertSame($path, $unit->fresh()->slides_path);
    }

    public function test_a_withheld_unit_is_refused(): void
    {
        $id = DB::table('teaching_units')->insertGetId([
            'slug' => 'raw-withheld', 'title' => 'Equality Work in Esports', 'speaker_line' => 'X (example)', 'topic' => 'T', 'level' => 'Master',
            'prerequisites' => 'None', 'status' => 'draft', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($this->team)->put('/admin/teaching/units/'.$id.'/permissions', ['permission_recording' => '1', 'permissions_paper_date' => '2026-11-02', 'permissions_stamp' => str_repeat('a', 64)])
            ->assertSessionHasErrors(['permissions' => WithheldTalks::MESSAGE]);

        $this->assertFalse((bool) DB::table('teaching_units')->where('id', $id)->value('permission_recording'));
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_a_failed_form_keeps_what_was_typed(): void
    {
        $unit = $this->unit();

        $this->save($this->team, $unit, ['permission_recording', 'permission_slides_adapt'], '2026-11-02');

        $page = $this->actingAs($this->team)->get('/admin/teaching/units/'.$unit->id)->assertSee('Teachers may adapt the slides only when the slides may be shared.');
        $page->assertSee('value="2026-11-02"', false);
        $page->assertSeeInOrder(['id="f-permission_recording"', 'checked', 'The recording and its transcript may be shown and linked']);
        $page->assertSeeInOrder(['id="f-permission_slides_share"', 'The slides may be shared in the teaching package']);
    }

    /** A unit linked to a proposal whose speaker withdrew online on 1 December. @return array{TeachingUnit, LectureProposal, string} */
    private function withdrawnLinked(array $unitAttrs = [], array $proposalAttrs = []): array
    {
        [$proposal, $token] = $this->proposalWithToken($proposalAttrs + [
            'step' => 3, 'email' => 'speaker@example.test', 'name' => 'Priya Invented', 'title' => 'An invented secret lecture title',
            'permissions_at' => '2026-10-05 08:00:00', 'permissions_text_version' => 'q2-2026-12-07', 'permission_withdrawn_at' => '2026-12-01 10:00:00',
        ]);
        $unit = $this->unit($unitAttrs + ['permission_recording' => false, 'permissions_source' => 'online', 'permissions_at' => '2026-10-05 08:00:00', 'permission_withdrawn_at' => '2026-12-01 10:00:00']);
        $unit->forceFill(['lecture_proposal_id' => $proposal->id])->save();

        return [$unit->fresh(), $proposal, $token];
    }

    public function test_the_save_is_refused_as_stale_when_the_linked_proposal_changed_before_the_lock(): void
    {
        [$first] = $this->proposalWithToken(['step' => 3]);
        [$second] = $this->proposalWithToken(['step' => 3]);
        $unit = $this->unit(['permission_recording' => true]);
        $unit->forceFill(['lecture_proposal_id' => $first->id])->save();
        $stamp = UnitPermissions::fingerprint($unit->fresh());
        $before = $this->row($unit);

        // The first load (the route) sees the old link. Then another save moves the unit to another proposal.
        $done = false;
        TeachingUnit::retrieved(function () use (&$done, $unit, $second): void {
            if (! $done) {
                $done = true;
                DB::table('teaching_units')->where('id', $unit->id)->update(['lecture_proposal_id' => $second->id]);
            }
        });

        $response = $this->save($this->team, $unit, [], null, $stamp);
        TeachingUnit::flushEventListeners();

        $response->assertSessionHasErrors(['permissions' => UnitPermissions::STALE]);
        $this->assertTrue($done);
        $this->assertEquals(['lecture_proposal_id' => $second->id] + $before, $this->row($unit));
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_lecture_team_change_on_linked_unit_is_mirrored_to_the_proposal(): void
    {
        Storage::fake('local');
        [$proposal] = $this->proposalWithToken(['step' => 3, 'perm_recording' => true, 'perm_slides_share' => true, 'permission_withdrawn_at' => '2026-12-01 10:00:00']);
        $own = 'teaching/proposals/'.$proposal->id.'/slides-'.str_repeat('p', 40).'.pdf';
        Storage::disk('local')->put($own, 'mine');
        $proposal->forceFill(['slides_path' => $own, 'slides_ext' => 'pdf', 'slides_uploaded_at' => now()])->save();
        $unit = $this->unit(['permission_recording' => true, 'permission_slides_share' => true, 'permissions_source' => 'paper', 'permissions_at' => '2026-11-01 23:00:00',
            'permissions_text_version' => 'q2-2026-12-07']);
        $unit->forceFill(['lecture_proposal_id' => $proposal->id])->save();

        // The team takes the slides permission away: the proposal follows and its slides file goes (decision 9).
        $this->save($this->team, $unit, ['permission_recording'])->assertSessionHasNoErrors();

        $proposal->refresh();
        $this->assertTrue($proposal->perm_recording);
        $this->assertFalse($proposal->perm_slides_share);
        $this->assertNull($proposal->slides_path);
        $this->assertNull($proposal->slides_uploaded_at);
        $this->assertSame('2026-11-01 23:00:00', $proposal->permissions_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('q2-2026-12-07', $proposal->permissions_text_version);
        // The speaker's own withdrawal date is never touched by the team.
        $this->assertSame('2026-12-01 10:00:00', $proposal->permission_withdrawn_at->utc()->format('Y-m-d H:i:s'));
        Storage::disk('local')->assertMissing($own);
        $log = TeachingLog::sole();
        $this->assertSame([$unit->id, $proposal->id], [$log->teaching_unit_id, $log->lecture_proposal_id]);
    }

    public function test_admin_paper_after_withdrawal_sends_notice_without_link_and_logs_it(): void
    {
        Mail::fake();
        [$unit, $proposal, $token] = $this->withdrawnLinked();
        $hash = $proposal->token_hash;

        $this->save($this->admin, $unit, ['permission_recording'], '2026-12-02')->assertSessionHasNoErrors()
            ->assertSessionHas('status', UnitPermissions::SAVED);

        Mail::assertSent(ProposalNewsMail::class, 1);
        Mail::assertSent(ProposalNewsMail::class, function (ProposalNewsMail $mail) use ($token) {
            $this->assertTrue($mail->hasTo('speaker@example.test'));
            $this->assertSame('paper_permission', $mail->kind);
            $this->assertNotInstanceOf(ShouldQueue::class, $mail);
            $html = $mail->render();
            $text = view('mail.proposal-news-text', ['sentence' => News::sentence($mail->kind), 'status' => News::status($mail->kind), 'page' => News::pageUrl(), 'team' => (string) config('ern.lecture_team_email')])->render();
            foreach ([$html, $text] as $body) {
                $this->assertStringContainsString('The ERN lecture team recorded a permission you gave on paper. Check your permissions in My lectures.', html_entity_decode($body));
                $this->assertStringContainsString('Send me my link again', $body);
                $this->assertDoesNotMatchRegularExpression('/[A-Za-z0-9]{48}/', $body);
                $this->assertStringNotContainsString($token, $body);
                foreach (['secret lecture title', 'Priya', 'rec=', 'slides-', 'q2-2026'] as $never) {
                    $this->assertStringNotContainsString($never, $body);
                }
            }

            return true;
        });
        $notice = TeachingLog::where('action', 'paper_notice')->sole();
        $this->assertSame([$this->admin->id, $unit->id, $proposal->id, 'sent'], [$notice->actor_id, $notice->teaching_unit_id, $notice->lecture_proposal_id, $notice->detail]);
        $this->assertStringNotContainsString('speaker@example.test', json_encode(TeachingLog::all()->toArray()));
        // The speaker's link keeps working and nothing was renewed.
        $this->assertSame($hash, $proposal->fresh()->token_hash);
        $this->get('/teaching/my-lectures/'.$token)->assertOk();
        // The proposal shows the recorded permission.
        $this->assertTrue($proposal->fresh()->perm_recording);
    }

    public function test_no_notice_when_the_proposal_was_deleted(): void
    {
        Mail::fake();
        [$unit, $proposal] = $this->withdrawnLinked();
        $proposal->delete();
        $this->assertNull($unit->fresh()->lecture_proposal_id);

        $this->save($this->admin, $unit->fresh(), ['permission_recording'], '2026-12-02')->assertSessionHasNoErrors();

        Mail::assertNothingSent();
        $this->assertSame(0, TeachingLog::where('action', 'paper_notice')->count());
    }

    public function test_no_notice_for_paper_without_a_previous_withdrawal(): void
    {
        Mail::fake();
        [$unit] = $this->withdrawnLinked(['permission_withdrawn_at' => null], ['permission_withdrawn_at' => null]);

        $this->save($this->team, $unit, ['permission_recording'], '2026-12-02')->assertSessionHasNoErrors();

        Mail::assertNothingSent();
        $this->assertSame(0, TeachingLog::where('action', 'paper_notice')->count());
    }

    public function test_no_notice_when_the_team_only_takes_away(): void
    {
        Mail::fake();
        [$unit] = $this->withdrawnLinked(['permission_recording' => true, 'permission_slides_share' => true]);

        $this->save($this->team, $unit, ['permission_recording'])->assertSessionHasNoErrors();

        Mail::assertNothingSent();
    }

    public function test_failed_notice_is_logged_without_address_and_shown(): void
    {
        [$unit, $proposal] = $this->withdrawnLinked();
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp down for speaker@example.test'));
        Log::spy();

        $this->save($this->admin, $unit, ['permission_recording'], '2026-12-02')->assertSessionHasNoErrors()
            ->assertSessionHas('status', UnitPermissions::SAVED.' The e-mail could not be sent.');

        // The change stands, and the log says it failed.
        $this->assertTrue($unit->fresh()->permission_recording);
        $this->assertSame('failed', TeachingLog::where('action', 'paper_notice')->sole()->detail);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => $context === ['proposal' => $proposal->id, 'kind' => 'paper_permission', 'error' => \RuntimeException::class])->once();
        $this->assertStringNotContainsString('speaker@example.test', json_encode(TeachingLog::all()->toArray()));
    }
}
