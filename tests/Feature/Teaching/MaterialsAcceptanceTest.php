<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\LectureProposal;
use App\Models\SeriesLecture;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use App\Models\User;
use App\Teaching\DraftSaver;
use App\Teaching\MaterialsAcceptance;
use App\Teaching\ProposalLink;
use App\Teaching\ProposalRetention;
use App\Teaching\SpeakerPermissions;
use App\Teaching\UnitDraft;
use App\Teaching\UnitSlides;
use App\Teaching\WithheldTalks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

/** R3-24: "Accept the changes" puts the speaker's materials into the unit's draft, never into a public place. */
class MaterialsAcceptanceTest extends TestCase
{
    use MakesProposalUnits;
    use MakesSlideFiles;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProposalUnits();
    }

    protected function tearDown(): void
    {
        $this->tearDownSlideFiles();
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A proposal with materials sent, and its unit. @return array{LectureProposal, TeachingUnit} */
    private function sentUnit(array $attrs = [], array $options = []): array
    {
        $proposal = $this->withMaterials($this->proposalAtMaterials($attrs), $options);

        return [$proposal, $this->unitFor($proposal)];
    }

    private function errorOf(TestResponse $response): string
    {
        $response->assertRedirect('/admin/teaching/library')->assertSessionHasErrors('materials');
        $bag = $response->baseResponse->getSession()->get('errors');

        return (string) $bag->getBag('default')->first('materials');
    }

    /** Fills the draft with what a "ready" unit needs, without moving its stamp. */
    private function makePublishable(TeachingUnit $unit): void
    {
        $unit = $unit->fresh();
        $unit->forceFill(['draft' => array_replace($unit->draft, [
            'topic' => 'Research methods', 'questions_before' => 'What do you expect?', 'questions_seminar' => 'What did you find?',
            'activity' => 'Discuss in pairs.', 'recording_provider' => 'youtube', 'recording_id' => 'abcDEF12345', 'recording_minutes' => 45,
        ])])->save();
    }

    private function publish(TeachingUnit $unit): TestResponse
    {
        return $this->actingAs($this->team)->post('/admin/teaching/units/'.$unit->id.'/publish', [
            'status' => 'ready', 'draft_saved_at' => (string) $unit->fresh()->draft_saved_at->getTimestamp(),
        ]);
    }

    /** @return array<string, mixed> everything the accept must not touch when it refuses */
    private function snapshot(TeachingUnit $unit): array
    {
        return [
            'unit' => (array) DB::table('teaching_units')->where('id', $unit->id)->first(),
            'proposal' => (array) DB::table('lecture_proposals')->where('id', $unit->lecture_proposal_id)->first(),
            'logs' => TeachingLog::count(),
            'files' => $this->filesIn('teaching'),
        ];
    }

    public function test_rows_with_sent_materials_show_the_tag_and_the_button(): void
    {
        $proposal = $this->withMaterials($this->proposalAtMaterials());

        // Without a unit: the tag, but no button to accept.
        $this->actingAs($this->team)->get('/admin/teaching/library')->assertOk()
            ->assertSee('Changes from the speaker to review, sent 8 December 2026')->assertDontSee('Accept the changes');

        $unit = $this->unitFor($proposal);
        $page = $this->actingAs($this->team)->get('/admin/teaching/library')->assertOk();
        $page->assertSee('Changes from the speaker to review, sent 8 December 2026')->assertSee('Accept the changes')
            ->assertSee('action="'.url('/admin/teaching/units/'.$unit->id.'/accept').'"', false)
            ->assertSee('name="sent_at" value="'.Carbon::parse('2026-12-08 11:30:00', 'UTC')->getTimestamp().'"', false);
        $this->assertSame(1, substr_count($page->getContent(), 'Changes from the speaker to review'));

        // A unit whose proposal sent nothing shows neither.
        $quiet = $this->unitFor($this->proposalAtMaterials(['title' => 'A quiet invented lecture']));
        $this->assertSame(1, substr_count($this->actingAs($this->team)->get('/admin/teaching/library')->getContent(), 'Accept the changes<'), 'only the unit with sent materials');
        $this->assertNotSame($unit->id, $quiet->id);
    }

    public function test_after_acceptance_the_tag_and_the_button_are_gone(): void
    {
        [, $unit] = $this->sentUnit();
        $this->accept($unit)->assertSessionHasNoErrors();

        $this->actingAs($this->team)->get('/admin/teaching/library')->assertOk()
            ->assertDontSee('Changes from the speaker to review')->assertDontSee('Accept the changes');
    }

    public function test_accepting_copies_the_slides_into_the_draft(): void
    {
        [$proposal, $unit] = $this->sentUnit();

        $this->accept($unit)->assertRedirect('/admin/teaching/units/'.$unit->id.'#from-speaker')
            ->assertSessionHas('status', 'Accepted. The materials of the speaker are in the unit draft now. Publish the unit to make them public.');

        $fresh = $unit->fresh();
        $path = $fresh->draft['slides_path'];
        $this->assertTrue(UnitSlides::isStoredPath($path));
        $this->assertStringStartsWith('teaching/units/'.$unit->id.'/slides-', $path);
        $this->assertSame('pdf', $fresh->draft['slides_ext']);
        $this->assertSame(self::PDF, Storage::disk('local')->get($path));
        // A copy, not a move: the proposal keeps its file, under another name.
        Storage::disk('local')->assertExists($proposal->slides_path);
        $this->assertNotSame($proposal->slides_path, $path);
        $this->assertSame($proposal->slides_path, $proposal->fresh()->slides_path);
        // The published columns do not change.
        $this->assertNull($fresh->slides_path);
        $this->assertNull($fresh->slides_ext);
    }

    public function test_the_public_pages_and_the_package_are_unchanged_until_publishing_and_then_show_no_text(): void
    {
        [$proposal, $unit] = $this->sentUnit(options: ['slides' => false, 'texts' => false, 'send' => false]);
        $this->makePublishable($unit);
        $this->publish($unit)->assertSessionHasNoErrors();
        $slug = $unit->fresh()->slug;
        $this->assertSame(0, $unit->fresh()->version_minor);

        $addresses = ['/teaching/'.$slug, '/teaching/'.$slug.'/teacher-guide'];
        $before = array_map(fn (string $a): string => $this->get($a)->assertOk()->getContent(), $addresses);
        $zip = $this->get('/teaching/'.$slug.'/package.zip')->assertOk();
        $zipNames = $this->zipNames($zip);
        $this->assertNotContains('slides.pdf', array_map('basename', $zipNames));

        // The speaker sends slides and texts, the team accepts them.
        $this->withMaterials($proposal->fresh());
        $this->accept($unit)->assertSessionHasNoErrors();

        // Nothing public moved.
        $this->assertSame($before, array_map(fn (string $a): string => $this->get($a)->assertOk()->getContent(), $addresses));
        $this->assertSame($zipNames, $this->zipNames($this->get('/teaching/'.$slug.'/package.zip')->assertOk()));
        $this->assertNull($unit->fresh()->slides_path);
        $this->assertSame(0, $unit->fresh()->version_minor);

        // Publishing makes the slides public, and the texts stay out of every public place.
        $this->publish($unit)->assertSessionHasNoErrors();
        $this->assertSame(1, $unit->fresh()->version_minor);
        $this->assertNotNull($unit->fresh()->slides_path);
        $names = $this->zipNames($this->get('/teaching/'.$slug.'/package.zip')->assertOk());
        $this->assertContains('slides.pdf', array_map('basename', $names));
        foreach (array_merge($addresses, ['/teaching', '/teaching/guide']) as $address) {
            $html = $this->get($address)->getContent();
            foreach (['INVENTED-READING-TEXT', 'INVENTED-QUESTIONS-TEXT', 'INVENTED-ACTIVITY-TEXT'] as $text) {
                $this->assertStringNotContainsString($text, $html, $address);
            }
        }
        $zip = new ZipArchive;
        $zip->open($this->get('/teaching/'.$slug.'/package.zip')->baseResponse->getFile()->getPathname(), ZipArchive::RDONLY);
        for ($i = 0; $i < $zip->numFiles; $i++) {
            if (! str_ends_with((string) $zip->getNameIndex($i), '.pdf')) {
                $this->assertStringNotContainsString('INVENTED-', (string) $zip->getFromIndex($i), (string) $zip->getNameIndex($i));
            }
        }
        $zip->close();
        // The unit row holds no speaker text either.
        $this->assertStringNotContainsString('INVENTED-', json_encode($unit->fresh()->getAttributes()));
    }

    /** @return list<string> */
    private function zipNames(TestResponse $response): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($response->baseResponse->getFile()->getPathname(), ZipArchive::RDONLY) === true);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = (string) $zip->getNameIndex($i);
        }
        $zip->close();
        sort($names);

        return $names;
    }

    public function test_the_texts_appear_in_the_from_the_speaker_box_escaped(): void
    {
        [$proposal, $unit] = $this->sentUnit();
        $proposal->forceFill(['mat_reading' => "Line one <script>alert(1)</script>\nLine two & more", 'mat_activity' => null])->save();

        $this->accept($unit)->assertSessionHasNoErrors();

        $page = $this->actingAs($this->team)->get('/admin/teaching/units/'.$unit->id)->assertOk();
        $page->assertSee('id="from-speaker"', false)->assertSee('From the speaker')
            ->assertSee('Accepted on 8 December 2026. Work these into the draft by hand. Nothing here goes public by itself.')
            ->assertSee('Reading list')->assertSee('Two questions to prepare')->assertSee('An idea for the activity')
            ->assertSee('INVENTED-QUESTIONS-TEXT')->assertSee('None sent.')
            ->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertSee('Line two &amp; more', false);
        $this->assertStringContainsString('white-space:pre-line', $page->getContent());
        // MySQL keeps JSON keys in its own order: compare the set of keys, not their order.
        $this->assertEqualsCanonicalizing(['reading', 'questions', 'activity', 'accepted_at'], array_keys($unit->fresh()->draft['from_speaker']));
        $this->assertNull($unit->fresh()->draft['from_speaker']['activity']);
    }

    public function test_the_box_is_not_there_before_an_acceptance_and_is_gone_after_publishing(): void
    {
        [, $unit] = $this->sentUnit();
        $this->actingAs($this->team)->get('/admin/teaching/units/'.$unit->id)->assertOk()->assertDontSee('From the speaker');

        $this->accept($unit)->assertSessionHasNoErrors();
        $this->makePublishable($unit);
        $this->publish($unit)->assertSessionHasNoErrors();

        $this->assertNull($unit->fresh()->draft);
        $this->actingAs($this->team)->get('/admin/teaching/units/'.$unit->id)->assertOk()->assertDontSee('From the speaker')->assertDontSee('INVENTED-READING-TEXT');
        $this->assertStringNotContainsString('INVENTED-', json_encode($unit->fresh()->getAttributes()));
    }

    public function test_accepting_sets_materials_accepted_at_and_keeps_the_proposal_otherwise(): void
    {
        [$proposal, $unit] = $this->sentUnit();
        $this->assertNull($proposal->materials_accepted_at);

        $this->accept($unit)->assertSessionHasNoErrors();

        $fresh = $proposal->fresh();
        $this->assertSame(Carbon::parse('2026-12-08 12:00:00', 'UTC')->getTimestamp(), $fresh->materials_accepted_at->getTimestamp());
        $this->assertSame(Carbon::parse('2026-12-08 11:30:00', 'UTC')->getTimestamp(), $fresh->materials_sent_at->getTimestamp());
        $this->assertSame($proposal->mat_reading, $fresh->mat_reading);
        $this->assertSame((int) $proposal->step, (int) $fresh->step);
        // The library says nothing waits any more, and the team's proposal card says when.
        $this->actingAs($this->team)->get('/admin/teaching/proposals/'.$proposal->id)->assertOk()
            ->assertSee('Accepted on 8 December 2026.')->assertSee('Accepted on 8 December 2026');
    }

    public function test_the_acceptance_time_is_never_earlier_than_the_sending(): void
    {
        [$proposal, $unit] = $this->sentUnit();
        // The clock of the server is behind the time of the sending (a restored backup, a changed clock).
        Carbon::setTestNow(Carbon::parse('2026-12-08 11:00:00', 'UTC'));

        $this->accept($unit)->assertSessionHasNoErrors();

        $this->assertSame(Carbon::parse('2026-12-08 11:30:00', 'UTC')->getTimestamp(), $proposal->fresh()->materials_accepted_at->getTimestamp());
    }

    public function test_the_speaker_sees_accepted_on_the_date_on_both_routes_and_a_later_change_as_not_yet_sent(): void
    {
        $member = User::factory()->create();
        [$proposal, $unit] = $this->sentUnit(['user_id' => $member->id, 'step' => 4]);
        $token = ProposalLink::issue($proposal);
        $this->accept($unit)->assertSessionHasNoErrors();

        foreach (['link' => $this->get('/teaching/my-lectures/'.$token), 'member' => $this->actingAs($member)->get('/teaching/my-lectures')] as $route => $page) {
            $page->assertOk();
            $this->assertSame(4, substr_count($page->getContent(), 'Accepted on 8 December 2026'), $route);
            $page->assertDontSee('not yet sent for review');
        }

        // A change after the acceptance is not accepted and not sent yet.
        $this->actingAs($member)->post('/teaching/my-lectures/proposals/'.$proposal->id.'/materials', ['mat_reading' => 'A newer invented reading list.', 'mat_questions' => self::QUESTIONS, 'mat_activity' => self::ACTIVITY])
            ->assertSessionHasNoErrors();
        $page = $this->actingAs($member)->get('/teaching/my-lectures')->assertOk();
        $this->assertSame(3, substr_count($page->getContent(), 'Accepted on 8 December 2026'));
        $page->assertSee('not yet sent for review');
        $this->assertSame(1, substr_count($page->getContent(), 'not yet sent for review'));
    }

    public function test_a_send_in_the_same_second_as_the_acceptance_waits_again(): void
    {
        $member = User::factory()->create();
        [$proposal, $unit] = $this->sentUnit(['user_id' => $member->id]);
        // The acceptance happens at 12:00:00. The speaker changes a text and sends in the same second.
        $this->accept($unit)->assertSessionHasNoErrors();
        $this->actingAs($member)->post('/teaching/my-lectures/proposals/'.$proposal->id.'/materials', ['mat_reading' => 'Another invented reading list.', 'mat_questions' => self::QUESTIONS, 'mat_activity' => self::ACTIVITY])
            ->assertSessionHasNoErrors();
        $this->actingAs($member)->post('/teaching/my-lectures/proposals/'.$proposal->id.'/materials/send')->assertSessionHasNoErrors();

        $fresh = $proposal->fresh();
        $this->assertGreaterThan($fresh->materials_accepted_at->getTimestamp(), $fresh->materials_sent_at->getTimestamp());
        $this->assertTrue(MaterialsAcceptance::waiting($fresh));
        $this->actingAs($this->team)->get('/admin/teaching/library')->assertSee('Changes from the speaker to review')->assertSee('Accept the changes');

        // And it can be accepted, with the sending time the page showed.
        $this->accept($unit)->assertSessionHasNoErrors();
        $this->assertSame('Another invented reading list.', $unit->fresh()->draft['from_speaker']['reading']);
        $this->assertFalse(MaterialsAcceptance::waiting($proposal->fresh()));
    }

    public function test_a_send_a_fraction_of_a_second_after_the_acceptance_waits_again(): void
    {
        $member = User::factory()->create();
        [$proposal, $unit] = $this->sentUnit(['user_id' => $member->id]);
        Carbon::setTestNow(Carbon::parse('2026-12-08 12:00:00', 'UTC'));
        $this->accept($unit)->assertSessionHasNoErrors();
        $this->actingAs($member)->post('/teaching/my-lectures/proposals/'.$proposal->id.'/materials', ['mat_reading' => 'Yet another invented reading list.', 'mat_questions' => self::QUESTIONS, 'mat_activity' => self::ACTIVITY])
            ->assertSessionHasNoErrors();
        // The send comes 0.4 seconds later: the same stored second, but still after the acceptance.
        Carbon::setTestNow(Carbon::parse('2026-12-08 12:00:00.400000', 'UTC'));
        $this->actingAs($member)->post('/teaching/my-lectures/proposals/'.$proposal->id.'/materials/send')->assertSessionHasNoErrors();

        $fresh = $proposal->fresh();
        $this->assertGreaterThan($fresh->materials_accepted_at->getTimestamp(), $fresh->materials_sent_at->getTimestamp());
        $this->assertTrue(MaterialsAcceptance::waiting($fresh));
    }

    public function test_a_change_in_the_same_second_as_the_acceptance_is_not_taken_as_accepted(): void
    {
        $member = User::factory()->create();
        [$proposal, $unit] = $this->sentUnit(['user_id' => $member->id]);
        $this->accept($unit)->assertSessionHasNoErrors();

        $this->actingAs($member)->post('/teaching/my-lectures/proposals/'.$proposal->id.'/slides', ['slides' => $this->pdfFile()])->assertSessionHasNoErrors();

        $fresh = $proposal->fresh();
        $this->assertGreaterThan($fresh->materials_accepted_at->getTimestamp(), $fresh->slides_uploaded_at->getTimestamp());
        $this->assertSame(['slides'], MaterialsAcceptance::items($fresh));
    }

    public function test_accepting_with_unsent_changes_is_refused(): void
    {
        [$proposal, $unit] = $this->sentUnit();
        $proposal->forceFill(['mat_reading' => 'A newer text that was not sent.', 'mat_reading_at' => '2026-12-08 11:45:00'])->save();
        $before = $this->snapshot($unit);

        $this->assertSame('The speaker changed the materials after sending them. Accept them once the speaker sends them again.', $this->errorOf($this->accept($unit)));

        $this->assertSame($before, $this->snapshot($unit));
        $this->assertNull($unit->fresh()->draft['slides_path'] ?? null);
    }

    public function test_a_stale_sent_at_is_refused_and_nothing_is_written(): void
    {
        [, $unit] = $this->sentUnit();
        $before = $this->snapshot($unit);
        $older = (string) Carbon::parse('2026-12-08 11:00:00', 'UTC')->getTimestamp();

        $this->assertSame('The speaker sent new changes in the meantime. Check them, then accept again.', $this->errorOf($this->accept($unit, $older)));

        $this->assertSame($before, $this->snapshot($unit));
    }

    public function test_a_forged_sent_at_gives_the_stale_message(): void
    {
        [, $unit] = $this->sentUnit();
        $before = $this->snapshot($unit);

        foreach (['abc', '1e9', '-5', '', '  ', '12345678901234567890'] as $forged) {
            $this->assertSame(MaterialsAcceptance::STALE, $this->errorOf($this->accept($unit, $forged)), var_export($forged, true));
        }
        $this->actingAs($this->team)->post('/admin/teaching/units/'.$unit->id.'/accept', ['sent_at' => ['1', '2']])->assertRedirect('/admin/teaching/library')
            ->assertSessionHasErrors(['materials' => MaterialsAcceptance::STALE]);
        $this->actingAs($this->team)->post('/admin/teaching/units/'.$unit->id.'/accept')->assertRedirect('/admin/teaching/library')
            ->assertSessionHasErrors(['materials' => MaterialsAcceptance::STALE]);

        $this->assertSame($before, $this->snapshot($unit));
    }

    public function test_nothing_to_accept_is_refused_after_an_acceptance_and_before_any_sending(): void
    {
        [, $unit] = $this->sentUnit();
        $this->accept($unit)->assertSessionHasNoErrors();
        $afterFirst = $this->snapshot($unit);

        // A second press (a double click) finds nothing, and writes nothing, and copies nothing.
        $this->assertSame('Nothing to accept: there are no new changes from the speaker.', $this->errorOf($this->accept($unit)));
        $this->assertSame($afterFirst, $this->snapshot($unit));
        $this->assertCount(1, $this->filesIn('teaching/units/'.$unit->id));

        // A proposal that sent nothing.
        [, $quiet] = $this->sentUnit(['title' => 'A quiet invented lecture'], ['slides' => false, 'texts' => false, 'send' => false]);
        $this->assertSame(MaterialsAcceptance::NOTHING, $this->errorOf($this->accept($quiet, '0')));
        $this->assertNull($quiet->fresh()->draft['from_speaker'] ?? null);
    }

    public function test_accepting_without_the_share_permission_on_the_unit_is_refused(): void
    {
        [, $unit] = $this->sentUnit();
        // The proposal and the unit differ (a hand edit of the row).
        DB::table('teaching_units')->where('id', $unit->id)->update(['permission_slides_share' => false]);
        $before = $this->snapshot($unit);

        $this->assertSame('The speaker has not allowed the slides to be shared. Record the permission first.', $this->errorOf($this->accept($unit)));

        $this->assertSame($before, $this->snapshot($unit));
        $this->assertSame([], $this->filesIn('teaching/units'));
    }

    public function test_accepting_without_the_share_permission_on_the_proposal_is_refused(): void
    {
        [$proposal, $unit] = $this->sentUnit();
        DB::table('lecture_proposals')->where('id', $proposal->id)->update(['perm_slides_share' => false]);
        $before = $this->snapshot($unit);

        $this->assertSame(MaterialsAcceptance::NOT_ALLOWED, $this->errorOf($this->accept($unit)));

        $this->assertSame($before, $this->snapshot($unit));
        $this->assertSame([], $this->filesIn('teaching/units'));
    }

    public function test_a_missing_or_foreign_or_mistyped_slides_file_is_refused_and_no_copy_is_left(): void
    {
        // The file is gone.
        [$proposal, $unit] = $this->sentUnit();
        Storage::disk('local')->delete($proposal->slides_path);
        $before = $this->snapshot($unit);
        $this->assertSame('The slides file of the speaker is missing. Ask the speaker to upload it again.', $this->errorOf($this->accept($unit)));
        $this->assertSame($before, $this->snapshot($unit));

        // The path lies in another proposal's folder.
        [$second, $unit2] = $this->sentUnit(['title' => 'A second invented lecture']);
        $foreign = 'teaching/proposals/999999/slides-'.Str::random(40).'.pdf';
        Storage::disk('local')->put($foreign, self::PDF);
        DB::table('lecture_proposals')->where('id', $second->id)->update(['slides_path' => $foreign]);
        $before = $this->snapshot($unit2);
        $this->assertSame(MaterialsAcceptance::FILE_MISSING, $this->errorOf($this->accept($unit2)));
        $this->assertSame($before, $this->snapshot($unit2));

        // The content is a program, whatever the name says.
        [, $unit3] = $this->sentUnit(['title' => 'A third invented lecture'], ['content' => "MZ\x90\x00\x03\x00\x00\x00\x04\x00\x00\x00\xff\xff\x00\x00".str_repeat("\0", 200)]);
        $before = $this->snapshot($unit3);
        $this->assertSame(MaterialsAcceptance::FILE_MISSING, $this->errorOf($this->accept($unit3)));
        $this->assertSame($before, $this->snapshot($unit3));

        // A real PDF stored with the name of another type.
        [$fourth, $unit4] = $this->sentUnit(['title' => 'A fourth invented lecture']);
        $renamed = 'teaching/proposals/'.$fourth->id.'/slides-'.Str::random(40).'.pptx';
        Storage::disk('local')->put($renamed, self::PDF);
        DB::table('lecture_proposals')->where('id', $fourth->id)->update(['slides_path' => $renamed, 'slides_ext' => 'pptx']);
        $before = $this->snapshot($unit4);
        $this->assertSame(MaterialsAcceptance::FILE_MISSING, $this->errorOf($this->accept($unit4)));
        $this->assertSame($before, $this->snapshot($unit4));

        $this->assertSame([], array_filter(Storage::disk('local')->allFiles('teaching'), fn (string $f): bool => str_starts_with($f, 'teaching/units/')));
    }

    public function test_a_failure_after_the_copy_deletes_the_copy_and_rolls_everything_back(): void
    {
        [$proposal, $unit] = $this->sentUnit();
        $before = $this->snapshot($unit);
        TeachingLog::creating(function (TeachingLog $line): void {
            if ($line->action === TeachingLog::MATERIALS_ACCEPTED) {
                throw new RuntimeException('The log could not be written.');
            }
        });

        try {
            MaterialsAcceptance::accept($unit->id, $proposal->materials_sent_at->getTimestamp(), $this->team->id);
            $this->fail('The failure must reach the caller.');
        } catch (RuntimeException $e) {
            $this->assertSame('The log could not be written.', $e->getMessage());
        }

        $this->assertSame($before, $this->snapshot($unit));
        $this->assertSame([], $this->filesIn('teaching/units'));
    }

    public function test_unchanged_slides_are_not_copied_again_and_the_teams_own_slides_stay(): void
    {
        [$proposal, $unit] = $this->sentUnit();
        $this->accept($unit)->assertSessionHasNoErrors();
        // The team puts its own file into the draft by hand.
        $own = 'teaching/units/'.$unit->id.'/slides-'.Str::random(40).'.pdf';
        Storage::disk('local')->put($own, self::PDF."%team's own\n");
        $fresh = $unit->fresh();
        $fresh->forceFill(['draft' => array_replace($fresh->draft, ['slides_path' => $own, 'slides_ext' => 'pdf'])])->save();
        $firstCopy = $this->filesIn('teaching/units/'.$unit->id);

        // The speaker changes only a text and sends again.
        Carbon::setTestNow(Carbon::parse('2026-12-08 12:10:00', 'UTC'));
        $proposal->fresh()->forceFill(['mat_reading' => 'A newer invented reading list.', 'mat_reading_at' => '2026-12-08 12:05:00', 'materials_sent_at' => '2026-12-08 12:06:00'])->save();
        $this->accept($unit)->assertSessionHasNoErrors();

        $after = $unit->fresh();
        $this->assertSame($own, $after->draft['slides_path']);
        $this->assertSame('A newer invented reading list.', $after->draft['from_speaker']['reading']);
        $this->assertEqualsCanonicalizing($firstCopy, $this->filesIn('teaching/units/'.$unit->id));
        $this->assertSame('reading', TeachingLog::where('action', TeachingLog::MATERIALS_ACCEPTED)->orderByDesc('id')->value('detail'));
    }

    public function test_a_replaced_draft_only_file_is_deleted_and_the_published_file_stays(): void
    {
        [$proposal, $unit] = $this->sentUnit();
        $published = 'teaching/units/'.$unit->id.'/slides-'.Str::random(40).'.pdf';
        $draftOnly = 'teaching/units/'.$unit->id.'/slides-'.Str::random(40).'.pdf';
        Storage::disk('local')->put($published, self::PDF);
        Storage::disk('local')->put($draftOnly, self::PDF);
        $fresh = $unit->fresh();
        $fresh->forceFill(['slides_path' => $published, 'slides_ext' => 'pdf', 'draft' => array_replace($fresh->draft, ['slides_path' => $draftOnly, 'slides_ext' => 'pdf'])])->save();

        $this->accept($unit)->assertSessionHasNoErrors();

        $after = $unit->fresh();
        Storage::disk('local')->assertMissing($draftOnly);
        Storage::disk('local')->assertExists($published);
        Storage::disk('local')->assertExists($after->draft['slides_path']);
        $this->assertNotSame($draftOnly, $after->draft['slides_path']);
        $this->assertSame($published, $after->slides_path);

        // And when the draft pointed at the published file, that file is kept.
        $again = $unit->fresh();
        $again->forceFill(['draft' => array_replace($again->draft, ['slides_path' => $published])])->save();
        Carbon::setTestNow(Carbon::parse('2026-12-08 12:10:00', 'UTC'));
        $proposal->fresh()->forceFill(['slides_uploaded_at' => '2026-12-08 12:05:00', 'materials_sent_at' => '2026-12-08 12:06:00'])->save();
        $this->accept($unit)->assertSessionHasNoErrors();
        Storage::disk('local')->assertExists($published);
    }

    public function test_withdrawing_the_share_after_accepting_deletes_the_copy(): void
    {
        $member = User::factory()->create();
        [$proposal, $unit] = $this->sentUnit(['user_id' => $member->id]);
        $this->accept($unit)->assertSessionHasNoErrors();
        $copy = $unit->fresh()->draft['slides_path'];
        Storage::disk('local')->assertExists($copy);

        $this->actingAs($member)->post('/teaching/my-lectures/proposals/'.$proposal->id.'/permissions', [
            'perm_recording' => '1', 'perm_stamp' => SpeakerPermissions::fingerprint($proposal->fresh()),
        ])->assertSessionHasNoErrors();

        Storage::disk('local')->assertMissing($copy);
        $this->assertArrayNotHasKey('slides_path', $unit->fresh()->draft);
        $this->assertSame([], $this->filesIn('teaching/proposals'));
    }

    public function test_accepting_with_an_outcome_or_on_a_withheld_unit_or_without_a_proposal_is_refused(): void
    {
        [$proposal, $unit] = $this->sentUnit();
        DB::table('lecture_proposals')->where('id', $proposal->id)->update(['outcome' => 'deferred']);
        $before = $this->snapshot($unit);
        $this->assertSame('This proposal has an outcome. Its materials cannot be accepted.', $this->errorOf($this->accept($unit)));
        $this->assertSame($before, $this->snapshot($unit));
        $this->actingAs($this->team)->get('/admin/teaching/library')->assertDontSee('Accept the changes');

        [, $withheld] = $this->sentUnit(['title' => 'A withheld invented lecture']);
        DB::table('teaching_units')->where('id', $withheld->id)->update(['title' => WithheldTalks::TITLES[1]]);
        $before = $this->snapshot($withheld);
        $this->assertSame(WithheldTalks::MESSAGE, $this->errorOf($this->accept($withheld)));
        $this->assertSame($before, $this->snapshot($withheld));

        $handMade = TeachingUnit::factory()->create();
        $this->assertSame('This teaching unit has no proposal.', $this->errorOf($this->accept($handMade, '123')));
    }

    public function test_an_open_editor_form_is_refused_as_stale_after_an_acceptance_and_keeps_its_input(): void
    {
        [, $unit] = $this->sentUnit();
        $this->actingAs($this->team)->get('/admin/teaching/units/'.$unit->id)->assertOk();
        $oldStamp = (string) $unit->fresh()->draft_saved_at->getTimestamp();

        $this->accept($unit)->assertSessionHasNoErrors();
        $this->assertGreaterThan((int) $oldStamp, $unit->fresh()->draft_saved_at->getTimestamp());

        $this->actingAs($this->team)->from('/admin/teaching/units/'.$unit->id)->put('/admin/teaching/units/'.$unit->id, [
            'title' => 'A typed invented title', 'draft_saved_at' => $oldStamp,
        ])->assertRedirect('/admin/teaching/units/'.$unit->id)
            ->assertSessionHasErrors(['draft_saved_at' => DraftSaver::STALE])->assertSessionHasInput('title', 'A typed invented title');
        $this->assertSame('An invented lecture on tidy things', $unit->fresh()->draft['title']);
        $this->assertArrayHasKey('from_speaker', $unit->fresh()->draft);
    }

    public function test_a_save_of_the_editor_keeps_the_box(): void
    {
        [, $unit] = $this->sentUnit();
        $this->accept($unit)->assertSessionHasNoErrors();

        $this->actingAs($this->team)->put('/admin/teaching/units/'.$unit->id, [
            'title' => 'A renamed invented lecture', 'draft_saved_at' => (string) $unit->fresh()->draft_saved_at->getTimestamp(),
        ])->assertSessionHasNoErrors();

        $draft = $unit->fresh()->draft;
        $this->assertSame('A renamed invented lecture', $draft['title']);
        $this->assertSame(self::READING, $draft['from_speaker']['reading']);
    }

    public function test_the_accept_log_lines_hold_item_words_only(): void
    {
        [$proposal, $unit] = $this->sentUnit(['title' => 'TITLE-NOT-IN-LOG tidy', 'name' => 'NAME-NOT-IN-LOG Invented']);
        $this->accept($unit)->assertSessionHasNoErrors();

        $line = TeachingLog::where('action', TeachingLog::MATERIALS_ACCEPTED)->firstOrFail();
        $this->assertSame('slides reading questions activity', $line->detail);
        $this->assertSame($this->team->id, $line->actor_id);
        $this->assertSame($unit->id, $line->teaching_unit_id);
        $this->assertSame($proposal->id, $line->lecture_proposal_id);
        $this->assertSame(2, TeachingLog::where('action', TeachingLog::DRAFT_SAVED)->count(), 'one from creating, one from accepting');
        foreach (TeachingLog::all() as $row) {
            $text = json_encode($row->getAttributes());
            foreach (['NOT-IN-LOG', 'INVENTED-', 'slides-', '.pdf'] as $secret) {
                $this->assertStringNotContainsString($secret, $text);
            }
        }
    }

    public function test_the_data_download_lists_accepted_at(): void
    {
        $member = User::factory()->create();
        [, $unit] = $this->sentUnit(['user_id' => $member->id]);

        $before = $this->actingAs($member)->get('/members/profile/data')->assertOk()->json();
        $this->assertNull($before['lecture_proposals'][0]['materials']['accepted_at']);

        $this->accept($unit)->assertSessionHasNoErrors();

        $after = $this->actingAs($member)->get('/members/profile/data')->assertOk()->json();
        $materials = $after['lecture_proposals'][0]['materials'];
        $this->assertSame('2026-12-08T12:00:00+00:00', $materials['accepted_at']);
        $this->assertArrayNotHasKey('slides_path', $materials);
    }

    public function test_the_draft_is_built_from_the_columns_when_the_unit_has_none_yet(): void
    {
        // A unit linked later (raw data) without a draft: accepting writes a full draft, so nothing of the columns is lost.
        $proposal = $this->withMaterials($this->proposalAtMaterials());
        $unit = TeachingUnit::factory()->recordingOnly()->create(['title' => 'A published invented lecture']);
        DB::table('teaching_units')->where('id', $unit->id)->update(['lecture_proposal_id' => $proposal->id, 'permission_slides_share' => true]);

        $this->accept($unit->fresh())->assertSessionHasNoErrors();

        $draft = $unit->fresh()->draft;
        $this->assertSame('A published invented lecture', $draft['title']);
        $this->assertSame($unit->speaker_line, $draft['speaker_line']);
        $this->assertSame(UnitDraft::readingIds($unit->fresh()), $draft['publication_ids']);
        $this->assertSame('A published invented lecture', $unit->fresh()->title);
        $this->assertSame(0, $unit->fresh()->version_minor);
    }

    public function test_refusals_are_plain_redirects_to_the_library(): void
    {
        [, $unit] = $this->sentUnit();

        $this->actingAs($this->team)->from('/somewhere-else')->post('/admin/teaching/units/'.$unit->id.'/accept', ['sent_at' => 'x'])
            ->assertRedirect('/admin/teaching/library');
        $this->assertStringNotContainsString('sent_at', (string) session()->previousUrl());
    }

    /** R3-35: what was accepted goes with a deleted unit, so a new unit can take the same materials again. */
    public function test_after_the_unit_is_deleted_a_new_unit_can_take_the_materials(): void
    {
        [$proposal, $unit] = $this->sentUnit();
        $this->accept($unit)->assertSessionHasNoErrors();
        $this->assertNotNull($proposal->fresh()->materials_accepted_at);

        $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs(User::factory()->withRoles(Role::Admin)->create())
            ->delete('/admin/teaching/units/'.$unit->id)->assertSessionHas('status', 'The teaching unit is deleted.');
        $this->assertNull($proposal->fresh()->materials_accepted_at);

        $next = $this->unitFor($proposal->fresh());
        $this->accept($next)->assertSessionHasNoErrors();
        $this->assertNotNull($proposal->fresh()->materials_accepted_at);
        $this->assertNotNull($next->fresh()->draft['slides_path'] ?? null);
    }

    /** R3-35: deleting the unit does not make the daily job delete the proposal, whose last activity was the acceptance. */
    public function test_a_deleted_unit_does_not_shorten_the_keeping_of_the_proposal(): void
    {
        [$proposal, $unit] = $this->sentUnit();
        $this->accept($unit)->assertSessionHasNoErrors();
        SeriesLecture::query()->where('proposal_id', $proposal->id)->delete();
        $long = now()->subMonths(13);
        $columns = ['permissions_at', 'slides_uploaded_at', 'materials_changed_at', 'materials_sent_at', 'mat_reading_at', 'mat_questions_at', 'mat_activity_at'];
        DB::table('lecture_proposals')->where('id', $proposal->id)->update(array_fill_keys($columns, $long) + ['step_changed_at' => $long, 'created_at' => $long, 'materials_accepted_at' => now()->subMonth()]);

        $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs(User::factory()->withRoles(Role::Admin)->create())
            ->delete('/admin/teaching/units/'.$unit->id)->assertSessionHas('status', 'The teaching unit is deleted.');

        $this->assertNull($proposal->fresh()->materials_accepted_at);
        $this->assertFalse(ProposalRetention::due(now())->whereKey($proposal->id)->exists());
        $this->assertTrue(ProposalRetention::due(now()->addMonths(12))->whereKey($proposal->id)->exists());
    }
}
