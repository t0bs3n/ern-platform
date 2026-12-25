<?php

namespace Tests\Feature\Teaching;

use App\Models\LectureProposal;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use App\Models\User;
use App\Teaching\PermissionTexts;
use App\Teaching\SpeakerPermissions;
use App\Teaching\WithheldTalks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** R3-22: the speaker's permissions in "My lectures", on both routes. All people are invented. */
class SpeakerPermissionsTest extends TestCase
{
    use MakesMyLectures;
    use MakesPackageUnits {
        MakesPackageUnits::unit as makeUnit;
    }
    use RefreshDatabase;

    private const NOW = '2026-12-08 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A scheduled proposal (step 3) with its token. @return array{LectureProposal, string} */
    private function scheduled(array $attrs = []): array
    {
        return $this->proposalWithToken($attrs + ['step' => 3]);
    }

    /** @param  list<string>  $ticked  proposal columns */
    private function submit(LectureProposal $proposal, array $ticked, ?string $stamp = null, array $extra = [], ?string $token = null, ?User $member = null): TestResponse
    {
        $body = ['perm_stamp' => $stamp ?? SpeakerPermissions::fingerprint($proposal->fresh())] + $extra;
        foreach ($ticked as $column) {
            $body[$column] = '1';
        }
        if ($token !== null) {
            return $this->call('POST', '/teaching/my-lectures/'.$token, ['do' => 'permissions'] + $body);
        }

        return $this->actingAs($member ?? User::find($proposal->user_id))->call('POST', '/teaching/my-lectures/proposals/'.$proposal->id.'/permissions', $body);
    }

    private function flags(LectureProposal $p): string
    {
        $p = $p->fresh();

        return (int) $p->perm_recording.(int) $p->perm_slides_share.(int) $p->perm_slides_adapt;
    }

    private function linked(LectureProposal $proposal, array $attrs = []): TeachingUnit
    {
        $unit = $this->makeUnit($attrs + ['permission_recording' => false], false);
        $unit->forceFill(['lecture_proposal_id' => $proposal->id])->save();

        return $unit->fresh();
    }

    private function row(string $table, int $id): array
    {
        return (array) DB::table($table)->where('id', $id)->first();
    }

    public function test_scheduled_speaker_gives_permissions_through_the_link(): void
    {
        [$p, $token] = $this->scheduled();

        $this->submit($p, ['perm_recording', 'perm_slides_share'], null, [], $token)
            ->assertRedirect('/teaching/my-lectures/'.$token)
            ->assertSessionHas('status', 'Thank you. Your permissions are saved.')->assertSessionHasNoErrors();

        $p->refresh();
        $this->assertSame('110', $this->flags($p));
        $this->assertSame(self::NOW, $p->permissions_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(PermissionTexts::VERSION, $p->permissions_text_version);
        $this->assertNull($p->permission_withdrawn_at);
    }

    public function test_member_gives_permissions_through_the_member_route(): void
    {
        $user = User::factory()->create();
        [$p] = $this->scheduled(['user_id' => $user->id]);

        $this->submit($p, ['perm_recording'])->assertRedirect('/teaching/my-lectures#proposal-'.$p->id)
            ->assertSessionHas('status', 'Thank you. Your permissions are saved.');

        $this->assertSame('100', $this->flags($p));
        $this->assertSame($user->id, TeachingLog::sole()->actor_id);
    }

    public function test_first_button_reads_give_then_save_and_date_line_shows(): void
    {
        [$p, $token] = $this->scheduled();

        $page = $this->get('/teaching/my-lectures/'.$token)->assertOk()
            ->assertSee('Packages that teachers have already downloaded cannot be called back.')
            ->assertSee('Give these permissions')->assertDontSee('Save my permissions')->assertDontSee('You gave these permissions on')
            ->assertSee(PermissionTexts::RECORDING)->assertSee(PermissionTexts::SLIDES_SHARE)->assertSee(PermissionTexts::SLIDES_ADAPT)
            ->assertSee('name="do" value="permissions"', false);
        // On the private link the form has no address of its own: the token is in no form.
        $this->assertStringNotContainsString($token, $page->getContent());

        $this->submit($p, ['perm_recording'], null, [], $token);

        $this->get('/teaching/my-lectures/'.$token)->assertSee('Save my permissions')->assertDontSee('Give these permissions')
            ->assertSee('You gave these permissions on 8 December 2026.');
    }

    public function test_change_and_withdraw_update_proposal_and_linked_unit_with_source_online_time_and_version(): void
    {
        // The unit of another speaker, made first, stays as it is (R1-84).
        $foreign = $this->linked($this->scheduled(['email' => 'other@example.test'])[0]);
        $before = $this->row('teaching_units', $foreign->id);
        [$p, $token] = $this->scheduled();
        $unit = $this->linked($p, ['permissions_source' => 'paper', 'permissions_at' => '2026-10-01 10:00:00', 'permissions_text_version' => 'old-version']);

        $this->submit($p, ['perm_recording', 'perm_slides_share', 'perm_slides_adapt'], null, [], $token)->assertSessionHasNoErrors();
        $this->assertSame($before, $this->row('teaching_units', $foreign->id));
        $unit->refresh();
        $this->assertTrue($unit->permission_recording && $unit->permission_slides_share && $unit->permission_slides_adapt);
        $this->assertSame('online', $unit->permissions_source);
        $this->assertSame(self::NOW, $unit->permissions_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(PermissionTexts::VERSION, $unit->permissions_text_version);
        $this->assertNull($unit->permission_withdrawn_at);

        Carbon::setTestNow(Carbon::parse('2026-12-09 08:00:00', 'UTC'));
        $this->submit($p, ['perm_recording', 'perm_slides_share'], null, [], $token)->assertSessionHasNoErrors();
        $this->assertSame('110', $this->flags($p));
        $unit->refresh();
        $this->assertFalse($unit->permission_slides_adapt);
        $this->assertSame('2026-12-09 08:00:00', $unit->permission_withdrawn_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-09 08:00:00', $p->fresh()->permission_withdrawn_at->utc()->format('Y-m-d H:i:s'));
        // Taking away keeps the date and the version of what was given.
        $this->assertSame(self::NOW, $unit->permissions_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(self::NOW, $p->fresh()->permissions_at->utc()->format('Y-m-d H:i:s'));

        // Giving a permission back later keeps the date of the withdrawal on both rows.
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'UTC'));
        $this->submit($p, ['perm_recording', 'perm_slides_share', 'perm_slides_adapt'], null, [], $token)->assertSessionHasNoErrors();
        $this->assertSame('111', $this->flags($p));
        $this->assertSame('2026-12-09 08:00:00', $unit->fresh()->permission_withdrawn_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-09 08:00:00', $p->fresh()->permission_withdrawn_at->utc()->format('Y-m-d H:i:s'));
    }

    public function test_withdrawing_recording_takes_unit_offline_and_sets_withdrawn_at_on_both(): void
    {
        [$p, $token] = $this->scheduled();
        $unit = $this->linked($p, ['permission_recording' => true, 'slug' => 'invented-offline-test']);
        $p->forceFill(['perm_recording' => true, 'permissions_at' => now()->subDay(), 'permissions_text_version' => PermissionTexts::VERSION])->save();
        $this->get('/teaching/invented-offline-test')->assertOk();

        $this->submit($p, [], null, [], $token)->assertSessionHasNoErrors();

        $this->get('/teaching/invented-offline-test')->assertNotFound();
        $this->get('/teaching/invented-offline-test/package.zip')->assertNotFound();
        $this->assertNotNull($unit->fresh()->permission_withdrawn_at);
        $this->assertNotNull($p->fresh()->permission_withdrawn_at);
        $this->assertFalse(TeachingUnit::query()->public()->whereKey($unit->id)->exists());
    }

    public function test_withdrawing_share_deletes_unit_published_and_draft_slides_and_proposal_slides_after_commit(): void
    {
        [$p, $token] = $this->scheduled();
        $unit = $this->linked($p, ['permission_slides_share' => true]);
        $unitFile = $this->withSlides($unit);
        $draftFile = 'teaching/units/'.$unit->id.'/slides-'.str_repeat('d', 40).'.pptx';
        Storage::disk('local')->put($draftFile, 'draft');
        $unit->forceFill(['draft' => ['title' => 'A draft', 'slides_path' => $draftFile, 'slides_ext' => 'pptx']])->save();
        $own = 'teaching/proposals/'.$p->id.'/slides-'.str_repeat('p', 40).'.pdf';
        Storage::disk('local')->put($own, 'mine');
        $p->forceFill(['perm_slides_share' => true, 'perm_slides_adapt' => true, 'slides_path' => $own, 'slides_ext' => 'pdf', 'slides_uploaded_at' => now()])->save();

        // A refused save deletes nothing (stale stamp).
        $this->submit($p, [], str_repeat('0', 64), [], $token)->assertSessionHasErrors(null, 'permissions'.$p->id);
        foreach ([$unitFile, $draftFile, $own] as $file) {
            Storage::disk('local')->assertExists($file);
        }

        $this->submit($p, [], null, [], $token)->assertSessionHasNoErrors();

        foreach ([$unitFile, $draftFile, $own] as $file) {
            Storage::disk('local')->assertMissing($file);
        }
        $p->refresh();
        $this->assertNull($p->slides_path);
        $this->assertNull($p->slides_ext);
        $this->assertNull($p->slides_uploaded_at);
        $unit->refresh();
        $this->assertNull($unit->slides_path);
        $this->assertSame(['title' => 'A draft'], $unit->draft);
    }

    public function test_package_has_no_slides_after_withdrawal(): void
    {
        [$p, $token] = $this->scheduled();
        $unit = $this->makeUnit(['permission_recording' => true, 'slug' => 'invented-package-test'], true);
        $unit->forceFill(['lecture_proposal_id' => $p->id])->save();
        $this->withSlides($unit);
        $p->forceFill(['perm_recording' => true, 'perm_slides_share' => true])->save();

        $before = $this->get('/teaching/invented-package-test/package.zip')->assertOk();
        $this->assertStringContainsString('slides.pdf', $this->zipNames($before));

        $this->submit($p, ['perm_recording'], null, [], $token)->assertSessionHasNoErrors();

        $after = $this->get('/teaching/invented-package-test/package.zip')->assertOk();
        $this->assertStringNotContainsString('slides.pdf', $this->zipNames($after));
        $this->get('/teaching/invented-package-test/files/slides.pdf')->assertNotFound();
    }

    private function zipNames(TestResponse $response): string
    {
        $file = tempnam(sys_get_temp_dir(), 'ern-zip');
        file_put_contents($file, $response->streamedContent());
        $zip = new \ZipArchive;
        $names = [];
        if ($zip->open($file) === true) {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $names[] = (string) $zip->getNameIndex($i);
            }
            $zip->close();
        }
        @unlink($file);

        return implode("\n", $names);
    }

    public function test_withdrawing_only_adapt_keeps_the_slides(): void
    {
        [$p, $token] = $this->scheduled();
        $unit = $this->linked($p, ['permission_slides_adapt' => true]);
        $file = $this->withSlides($unit);
        $unit->forceFill(['permission_slides_adapt' => true])->save();
        $own = 'teaching/proposals/'.$p->id.'/slides-'.str_repeat('p', 40).'.pdf';
        Storage::disk('local')->put($own, 'mine');
        $p->forceFill(['perm_slides_share' => true, 'perm_slides_adapt' => true, 'slides_path' => $own, 'slides_ext' => 'pdf'])->save();

        $this->submit($p, ['perm_slides_share'], null, [], $token)->assertSessionHasNoErrors();

        $this->assertSame('010', $this->flags($p));
        Storage::disk('local')->assertExists($file);
        Storage::disk('local')->assertExists($own);
        $this->assertSame($own, $p->fresh()->slides_path);
    }

    public function test_adapt_without_share_is_refused_and_nothing_changes(): void
    {
        [$p, $token] = $this->scheduled();
        $before = $this->row('lecture_proposals', $p->id);

        $this->submit($p, ['perm_slides_adapt'], null, [], $token)
            ->assertSessionHasErrors(['permissions' => 'Teachers may adapt the slides only when the slides may be shared.'], null, 'permissions'.$p->id);

        $this->assertSame($before, $this->row('lecture_proposals', $p->id));
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_nothing_changed_is_refused(): void
    {
        [$p, $token] = $this->scheduled();
        $this->submit($p, [], null, [], $token)->assertSessionHasErrors(['permissions' => 'Nothing changed.'], null, 'permissions'.$p->id);
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_stale_form_is_refused_and_shows_stored_values(): void
    {
        [$p, $token] = $this->scheduled();
        $stamp = SpeakerPermissions::fingerprint($p);
        $this->submit($p, ['perm_recording'], $stamp, [], $token)->assertSessionHasNoErrors();
        $before = $this->row('lecture_proposals', $p->id);

        $response = $this->submit($p, ['perm_recording', 'perm_slides_share'], $stamp, [], $token);
        // The page after the refusal shows the stored values: only the recording is ticked. (Reading the page uses up the messages.)
        $page = $this->followRedirect($response)->getContent();
        $this->assertSame($before, $this->row('lecture_proposals', $p->id));
        $this->assertStringContainsString('Your permissions changed in the meantime. Check them and save again.', $page);
        $this->assertMatchesRegularExpression('/id="perm-'.$p->id.'-recording"[^>]*checked/', $page);
        $this->assertDoesNotMatchRegularExpression('/id="perm-'.$p->id.'-share"[^>]*checked/', $page);
    }

    private function followRedirect(TestResponse $response): TestResponse
    {
        return $this->get((string) parse_url((string) $response->headers->get('Location'), PHP_URL_PATH));
    }

    public function test_giving_is_refused_before_scheduled_and_with_an_outcome(): void
    {
        foreach ([['step' => 2], ['step' => 3, 'outcome' => 'deferred', 'outcome_at' => now()], ['step' => 4, 'outcome' => 'canceled', 'outcome_at' => now()], ['step' => 3, 'outcome' => 'withdrawn', 'outcome_at' => now()]] as $attrs) {
            [$p, $token] = $this->proposalWithToken($attrs);
            $before = $this->row('lecture_proposals', $p->id);

            $this->submit($p, ['perm_recording'], null, [], $token)
                ->assertSessionHasErrors(['permissions' => 'Permissions can be given once your lecture is scheduled.'], null, 'permissions'.$p->id);

            $this->assertSame($before, $this->row('lecture_proposals', $p->id));
        }
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_withdrawing_works_after_an_outcome(): void
    {
        foreach (['deferred', 'canceled', 'withdrawn'] as $outcome) {
            [$p, $token] = $this->proposalWithToken(['step' => 4, 'outcome' => $outcome, 'outcome_at' => now(), 'perm_recording' => true, 'perm_slides_share' => true]);

            $page = $this->get('/teaching/my-lectures/'.$token)->assertOk()->getContent();
            $this->assertStringContainsString('id="permissions-'.$p->id.'"', $page, $outcome);

            $this->submit($p, ['perm_recording'], null, [], $token)->assertSessionHasNoErrors();

            $this->assertSame('100', $this->flags($p), $outcome);
            $this->assertNotNull($p->fresh()->permission_withdrawn_at);
        }
    }

    public function test_section_hidden_below_scheduled_without_permissions(): void
    {
        [$p, $token] = $this->proposalWithToken(['step' => 2]);
        $this->get('/teaching/my-lectures/'.$token)->assertOk()->assertDontSee('id="permissions-'.$p->id.'"', false)
            ->assertSee('Uploads open once your lecture is scheduled.');

        [$q, $tokenQ] = $this->proposalWithToken(['step' => 3, 'outcome' => 'declined', 'outcome_at' => now()]);
        $this->get('/teaching/my-lectures/'.$tokenQ)->assertDontSee('id="permissions-'.$q->id.'"', false);

        [$r, $tokenR] = $this->proposalWithToken(['step' => 3]);
        $this->get('/teaching/my-lectures/'.$tokenR)->assertSee('id="permissions-'.$r->id.'"', false);
    }

    public function test_forged_list_gives_validation_error(): void
    {
        [$p, $token] = $this->scheduled();
        $before = $this->row('lecture_proposals', $p->id);

        $response = $this->submit($p, [], null, ['perm_recording' => ['1'], 'perm_slides_share' => 'yes'], $token)
            ->assertSessionHasErrors(['perm_recording', 'perm_slides_share'], null, 'permissions'.$p->id)
            ->assertSessionHas('permissions_card', $p->id);
        $this->assertSame($before, $this->row('lecture_proposals', $p->id));

        // A missing stamp says what to do.
        $this->call('POST', '/teaching/my-lectures/'.$token, ['do' => 'permissions', 'perm_recording' => '1'])
            ->assertSessionHasErrors(['perm_stamp' => SpeakerPermissions::STALE], null, 'permissions'.$p->id);
    }

    public function test_posted_proposal_id_is_ignored_on_the_private_link(): void
    {
        [$mine, $token] = $this->scheduled();
        [$other] = $this->scheduled();
        $before = $this->row('lecture_proposals', $other->id);

        $this->submit($mine, ['perm_recording'], null, ['id' => $other->id, 'proposal' => $other->id, 'lecture_proposal_id' => $other->id], $token)->assertSessionHasNoErrors();

        $this->assertSame('100', $this->flags($mine));
        $this->assertSame($before, $this->row('lecture_proposals', $other->id));
    }

    public function test_log_line_holds_values_source_version_and_no_title_or_token(): void
    {
        $user = User::factory()->create();
        [$p, $token] = $this->scheduled(['user_id' => $user->id, 'title' => 'An invented secret title']);
        $unit = $this->linked($p);

        $this->submit($p, ['perm_recording', 'perm_slides_share'], null, [], $token);
        $link = TeachingLog::sole();
        $this->assertSame('permissions', $link->action);
        $this->assertNull($link->actor_id);
        $this->assertSame($p->id, $link->lecture_proposal_id);
        $this->assertSame($unit->id, $link->teaching_unit_id);
        $this->assertSame('rec=1 share=1 adapt=0 online 2026-12-08 b-2026-12-21', $link->detail);

        $this->submit($p, ['perm_recording'], null, [], null, $user);
        $member = TeachingLog::orderByDesc('id')->first();
        $this->assertSame($user->id, $member->actor_id);
        $this->assertSame('rec=1 share=0 adapt=0 online 2026-12-08 b-2026-12-21', $member->detail);

        $dump = json_encode(TeachingLog::all()->toArray());
        $this->assertStringNotContainsString('secret', $dump);
        $this->assertStringNotContainsString($token, $dump);
    }

    public function test_withheld_linked_unit_does_not_stop_the_withdrawal(): void
    {
        [$p, $token] = $this->scheduled();
        $unit = $this->linked($p, ['permission_slides_share' => true]);
        $file = $this->withSlides($unit);
        $p->forceFill(['perm_recording' => true, 'perm_slides_share' => true])->save();
        // A row written past the model, as the second guard of the withheld talks expects.
        DB::table('teaching_units')->where('id', $unit->id)->update(['title' => WithheldTalks::TITLES[0]]);

        $this->submit($p, [], null, [], $token)->assertSessionHasNoErrors();

        $this->assertSame('000', $this->flags($p));
        // The unit was not written, so its slides stay on the disk and its columns still point to them.
        Storage::disk('local')->assertExists($file);
        $row = $this->row('teaching_units', $unit->id);
        $this->assertNotNull($row['slides_path']);
        $this->assertSame($unit->slides_path, $row['slides_path']);
        $this->assertSame(1, (int) $row['permission_slides_share']);
    }

    public function test_stale_stamp_on_the_member_route_goes_back_to_the_card_with_the_error_and_changes_nothing(): void
    {
        [$p] = $this->scheduled(['user_id' => User::factory()->create()->id]);
        $before = $this->row('lecture_proposals', $p->id);

        $this->submit($p, ['perm_recording'], str_repeat('0', 64))
            ->assertRedirect(url('/teaching/my-lectures#proposal-'.$p->id))
            ->assertSessionHasErrors(['permissions' => SpeakerPermissions::STALE], null, 'permissions'.$p->id);
        $this->assertSame($before, $this->row('lecture_proposals', $p->id));
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_forged_list_on_the_member_route_goes_back_to_the_card_with_the_error_and_changes_nothing(): void
    {
        [$p] = $this->scheduled(['user_id' => User::factory()->create()->id]);
        $before = $this->row('lecture_proposals', $p->id);

        $this->submit($p, [], null, ['perm_recording' => ['1']])
            ->assertRedirect(url('/teaching/my-lectures#proposal-'.$p->id))
            ->assertSessionHasErrors(['perm_recording'], null, 'permissions'.$p->id);
        $this->assertSame($before, $this->row('lecture_proposals', $p->id));
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_unit_without_proposal_still_works_as_in_r3_05(): void
    {
        $unit = $this->makeUnit(['permission_recording' => true], false);
        $this->assertNull($unit->lecture_proposal_id);
        [$p, $token] = $this->scheduled();

        $this->submit($p, ['perm_recording'], null, [], $token)->assertSessionHasNoErrors();

        $this->assertTrue($unit->fresh()->permission_recording);
        $this->assertNull($unit->fresh()->permission_withdrawn_at);
    }

    public function test_private_link_pages_keep_no_store_and_no_referrer_headers_after_save(): void
    {
        [$p, $token] = $this->scheduled();

        $response = $this->submit($p, ['perm_recording'], null, [], $token);

        $response->assertRedirect('/teaching/my-lectures/'.$token)->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $page = $this->get('/teaching/my-lectures/'.$token);
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
        $page->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    }
}
