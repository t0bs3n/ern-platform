<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\LectureProposal;
use App\Models\LectureSeries;
use App\Models\TeachingLog;
use App\Models\User;
use App\Teaching\ProposalDeleter;
use App\Teaching\ProposalFiles;
use App\Teaching\ProposalLink;
use App\Teaching\SpeakerMaterials;
use App\Teaching\SpeakerPermissions;
use App\Teaching\UnitSlides;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/** R3-23: the speaker's materials in "My lectures", on both routes. All people are invented. */
class SpeakerMaterialsTest extends TestCase
{
    use MakesMyLectures;
    use MakesSlideFiles;
    use RefreshDatabase;

    private const NOW = '2026-12-08 12:00:00';

    private User $member;

    private LectureProposal $proposal;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));
        Storage::fake('local');
        $this->member = User::factory()->create();
        $this->proposal = LectureProposal::factory()->create(['user_id' => $this->member->id, 'step' => 3, 'perm_slides_share' => true]);
        $this->token = ProposalLink::issue($this->proposal);
    }

    protected function tearDown(): void
    {
        $this->tearDownSlideFiles();
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function viaLink(string $do, array $body = []): TestResponse
    {
        return $this->post('/teaching/my-lectures/'.$this->token, ['do' => $do] + $body);
    }

    private function viaMember(string $what, array $body = [], ?LectureProposal $proposal = null): TestResponse
    {
        $proposal ??= $this->proposal;
        $address = ['slides' => 'slides', 'texts' => 'materials', 'send' => 'materials/send'][$what];

        return $this->actingAs(User::find($proposal->user_id))->post('/teaching/my-lectures/proposals/'.$proposal->id.'/'.$address, $body);
    }

    private function slides(UploadedFile $file, string $route = 'link'): TestResponse
    {
        return $route === 'link' ? $this->viaLink('slides', ['slides' => $file]) : $this->viaMember('slides', ['slides' => $file]);
    }

    private function bag(): string
    {
        return 'materials'.$this->proposal->id;
    }

    /** @return list<string> */
    private function stored(): array
    {
        return Storage::disk('local')->allFiles();
    }

    private function fresh(): LectureProposal
    {
        return $this->proposal->fresh();
    }

    /** One free-standing upload with a text, so that a send is possible. */
    private function pending(): void
    {
        $this->viaLink('texts', ['mat_reading' => 'Invented reading list.'])->assertSessionHasNoErrors();
    }

    private function postMaxBytes(): int
    {
        $raw = trim((string) ini_get('post_max_size'));
        $bytes = (int) $raw * match (strtoupper(substr($raw, -1))) {
            'G' => 1024 ** 3, 'M' => 1024 ** 2, 'K' => 1024, default => 1
        };
        if ($bytes <= 0) {
            $this->markTestSkipped('post_max_size has no limit on this machine.');
        }

        return $bytes;
    }

    // ---------------------------------------------------------------- slides

    public function test_upload_pdf_pptx_odp_through_the_link(): void
    {
        foreach ([['pdfFile', 'pdf'], ['pptxFile', 'pptx'], ['odpFile', 'odp']] as [$make, $ext]) {
            $this->slides($this->{$make}())->assertSessionHasNoErrors()
                ->assertSessionHas('status', SpeakerMaterials::UPLOADED)
                ->assertRedirect(url('/teaching/my-lectures/'.$this->token));
            $this->assertSame($ext, $this->fresh()->slides_ext);
            $this->assertMatchesRegularExpression('#\Ateaching/proposals/'.$this->proposal->id.'/slides-[A-Za-z0-9]{40}\.'.$ext.'\z#', $this->fresh()->slides_path);
            $this->assertCount(1, $this->stored(), 'The replaced file is gone.');
        }
    }

    public function test_upload_pdf_pptx_odp_through_the_member_route(): void
    {
        foreach ([['pdfFile', 'pdf'], ['pptxFile', 'pptx'], ['odpFile', 'odp']] as [$make, $ext]) {
            $this->slides($this->{$make}(), 'member')->assertSessionHasNoErrors()
                ->assertSessionHas('status', SpeakerMaterials::UPLOADED)
                ->assertRedirect('/teaching/my-lectures#proposal-'.$this->proposal->id);
            $this->assertSame($ext, $this->fresh()->slides_ext);
            Storage::disk('local')->assertExists($this->fresh()->slides_path);
        }
        $this->assertNotNull($this->fresh()->slides_uploaded_at);
        $this->assertNotNull($this->fresh()->materials_changed_at);
        $this->assertNull($this->fresh()->materials_sent_at);
    }

    public function test_refuses_svg_html_exe_and_exe_renamed_to_pdf(): void
    {
        $files = [
            $this->fileWith('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'slides.svg'),
            $this->fileWith('<!doctype html><title>x</title>', 'slides.html'),
            $this->exeFile('program.exe'),
            $this->exeFile('slides.pdf'),
            $this->fileWith('<!doctype html><script>alert(1)</script>', 'slides.pdf'),
        ];
        foreach (['link', 'member'] as $route) {
            foreach ($files as $file) {
                $this->slides($file, $route)->assertSessionHasErrors(['slides' => UnitSlides::WRONG_TYPE], null, $this->bag());
            }
        }
        $this->assertSame([], $this->stored());
        $this->assertNull($this->fresh()->slides_path);
        $this->assertNull($this->fresh()->materials_changed_at);
    }

    public function test_no_file_is_refused(): void
    {
        $this->viaLink('slides')->assertSessionHasErrors(['slides' => 'Choose a file.'], null, $this->bag());
        $this->assertSame([], $this->stored());
    }

    public function test_extension_comes_from_the_content(): void
    {
        // A presentation that was named .pdf by the speaker is stored as .pptx.
        $this->slides($this->pptxFile('looks-like.pdf'))->assertSessionHasNoErrors();

        $this->assertSame('pptx', $this->fresh()->slides_ext);
        $this->assertStringEndsWith('.pptx', $this->fresh()->slides_path);
    }

    public function test_too_large_is_refused_and_24mb_passes(): void
    {
        $this->slides($this->pdfFile('big.pdf', 26 * 1024 * 1024))
            ->assertSessionHasErrors(['slides' => 'The file is too large. At most 25 MB.'], null, $this->bag());
        $this->assertSame([], $this->stored());

        $this->slides($this->pdfFile('ok.pdf', 24 * 1024 * 1024))->assertSessionHasNoErrors();
        $this->assertCount(1, $this->stored());
    }

    public function test_upload_error_shows_too_large(): void
    {
        $path = $this->tempFile('.pdf');
        file_put_contents($path, '%PDF-1.4');
        $failed = new UploadedFile($path, 'slides.pdf', null, UPLOAD_ERR_INI_SIZE, true);

        $this->slides($failed)->assertSessionHasErrors(['slides' => 'The file is too large. At most 25 MB.'], null, $this->bag());
        $this->assertSame([], $this->stored());
    }

    public function test_413_on_the_private_link_says_too_large_and_carries_private_headers(): void
    {
        $response = $this->call('POST', '/teaching/my-lectures/'.$this->token, [], [], [], ['CONTENT_LENGTH' => $this->postMaxBytes() + 1]);

        $response->assertStatus(413)
            ->assertSee('The file is too large. At most 25 MB.')
            ->assertSee('Go back to My lectures with the back button of your browser and choose a smaller file.')
            ->assertDontSee('Back to the start page')
            ->assertDontSee('teaching library')
            ->assertDontSee($this->token)
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString("default-src 'self'", (string) $response->headers->get('Content-Security-Policy'));
        $this->assertSame('DENY', $response->headers->get('X-Frame-Options'));
        $this->assertSame([], $this->stored());
    }

    public function test_413_on_the_member_route(): void
    {
        $response = $this->actingAs($this->member)->call('POST', '/teaching/my-lectures/proposals/'.$this->proposal->id.'/slides', [], [], [], ['CONTENT_LENGTH' => $this->postMaxBytes() + 1]);

        $response->assertStatus(413)->assertSee('The file is too large. At most 25 MB.')
            ->assertDontSee('/teaching/my-lectures')
            ->assertDontSee($this->token)
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame('DENY', $response->headers->get('X-Frame-Options'));
    }

    public function test_stored_privately_with_random_name_and_no_public_copy(): void
    {
        $this->slides($this->pdfFile('My Talk Final.pdf'))->assertSessionHasNoErrors();
        $path = $this->fresh()->slides_path;

        Storage::disk('local')->assertExists($path);
        $this->assertFalse(Storage::disk('public')->exists($path));
        $this->assertFileDoesNotExist(public_path($path));
        $this->assertFileDoesNotExist(public_path('storage/'.$path));
        $this->assertSame(1, preg_match('#/slides-[A-Za-z0-9]{40}\.pdf\z#', $path));
        $this->slides($this->pdfFile('My Talk Final.pdf'))->assertSessionHasNoErrors();
        $this->assertNotSame($path, $this->fresh()->slides_path, 'A new random name each time.');
    }

    public function test_original_file_name_appears_nowhere(): void
    {
        $this->slides($this->pdfFile('Secret-Talk-Final-v7.pdf'))->assertSessionHasNoErrors();
        $this->slides($this->pdfFile('Secret-Talk-Final-v7.pdf'), 'member')->assertSessionHasNoErrors();
        $this->viaLink('send')->assertSessionHasNoErrors();
        $team = User::factory()->withRoles(Role::LectureTeam)->create();

        $everything = json_encode(DB::table('lecture_proposals')->get()).json_encode(DB::table('teaching_log')->get())
            .json_encode(Storage::disk('local')->allFiles())
            .$this->get('/teaching/my-lectures/'.$this->token)->getContent()
            .$this->actingAs($this->member)->get('/teaching/my-lectures')->getContent()
            .$this->actingAs($team)->get('/admin/teaching/proposals/'.$this->proposal->id)->getContent();
        $download = $this->actingAs($team)->get('/admin/teaching/proposals/'.$this->proposal->id.'/slides');
        $everything .= $download->headers->get('Content-Disposition');
        $everything .= json_encode($this->actingAs($this->member)->get('/members/profile/data')->json());

        $this->assertStringNotContainsStringIgnoringCase('Secret-Talk', $everything);
        $this->assertStringContainsString('slides-proposal-'.$this->proposal->id.'.pdf', (string) $download->headers->get('Content-Disposition'));
    }

    public function test_replace_deletes_the_old_file_after_the_commit(): void
    {
        $this->slides($this->pdfFile())->assertSessionHasNoErrors();
        $old = $this->fresh()->slides_path;

        $this->slides($this->pptxFile(), 'member')->assertSessionHasNoErrors();

        Storage::disk('local')->assertMissing($old);
        Storage::disk('local')->assertExists($this->fresh()->slides_path);
        $this->assertCount(1, $this->stored());
    }

    public function test_failed_replace_keeps_the_old_file_and_deletes_the_new_one(): void
    {
        $this->slides($this->pdfFile())->assertSessionHasNoErrors();
        $old = $this->fresh()->slides_path;
        LectureProposal::updating(function (): void {
            throw new RuntimeException('The save failed.');
        });
        $this->withoutExceptionHandling();

        try {
            $this->slides($this->pptxFile());
            $this->fail('The failure should reach the caller.');
        } catch (RuntimeException) {
            // Expected.
        }

        $this->assertSame([$old], $this->stored());
        $this->assertSame($old, $this->fresh()->slides_path);
    }

    public function test_a_failed_disk_write_says_so_and_stores_nothing(): void
    {
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('putFileAs')->once()->andReturn(false);
        $disk->shouldReceive('delete')->never();
        Storage::set('local', $disk);

        $this->slides($this->pdfFile())->assertSessionHasErrors(['slides' => 'The file could not be saved. Please try again.'], null, $this->bag());

        $this->assertNull($this->fresh()->slides_path);
        $this->assertNull($this->fresh()->materials_changed_at);
    }

    public function test_a_save_in_the_same_second_as_a_send_is_pending_and_can_be_sent(): void
    {
        $this->viaLink('texts', ['mat_reading' => 'First reading list.'])->assertSessionHasNoErrors();
        $this->viaLink('send')->assertSessionHasNoErrors();
        $this->assertSame(['reading' => 'sent'], array_filter(array_map(fn ($r) => $r['state'], SpeakerMaterials::states($this->fresh())), fn ($s) => $s !== 'missing'));

        // The clock has not moved: the same second as the send.
        $this->viaLink('texts', ['mat_reading' => 'A different reading list.'])->assertSessionHasNoErrors();

        $this->assertSame(['reading'], SpeakerMaterials::pendingItems($this->fresh()));
        $this->assertSame('pending', SpeakerMaterials::states($this->fresh())['reading']['state']);
        $this->viaLink('send')->assertSessionHasNoErrors()->assertSessionHas('status', SpeakerMaterials::SENT);
    }

    public function test_an_upload_in_the_same_second_as_a_send_is_pending(): void
    {
        $this->pending();
        $this->viaLink('send')->assertSessionHasNoErrors();

        $this->slides($this->pdfFile())->assertSessionHasNoErrors();

        $this->assertSame(['slides'], SpeakerMaterials::pendingItems($this->fresh()));
        $this->viaLink('send')->assertSessionHasNoErrors()->assertSessionHas('status', SpeakerMaterials::SENT);
    }

    public function test_refusal_on_the_locked_row_deletes_the_new_file(): void
    {
        // The permission is taken away after the first check, as by a second window at the same moment.
        $loads = 0;
        LectureProposal::retrieved(function (LectureProposal $row) use (&$loads): void {
            if (++$loads === 3) {
                DB::table('lecture_proposals')->where('id', $row->id)->update(['perm_slides_share' => false]);
                $row->setRawAttributes(array_merge($row->getAttributes(), ['perm_slides_share' => false]), true);
            }
        });

        $this->slides($this->pdfFile(), 'member')->assertSessionHasErrors(['slides' => SpeakerMaterials::SHARE_FIRST], null, $this->bag());

        $this->assertGreaterThanOrEqual(3, $loads);
        $this->assertSame([], $this->stored());
        $this->assertNull($this->fresh()->slides_path);
        $this->assertNull($this->fresh()->materials_changed_at);
    }

    public function test_upload_is_refused_without_the_share_permission_and_the_line_is_shown(): void
    {
        $this->proposal->forceFill(['perm_slides_share' => false, 'perm_recording' => true])->save();

        foreach (['link', 'member'] as $route) {
            $this->slides($this->pdfFile(), $route)->assertSessionHasErrors(['slides' => SpeakerMaterials::SHARE_FIRST], null, $this->bag());
        }
        $this->assertSame([], $this->stored());
        $this->assertNull($this->fresh()->slides_path);

        $page = $this->get('/teaching/my-lectures/'.$this->token);
        $page->assertSee('Slides can be uploaded once you give', false)->assertSee('The slides may be shared', false)
            ->assertDontSee('name="slides"', false)->assertDontSee('Slides file');
    }

    public function test_withdrawing_share_after_a_real_upload_deletes_the_uploaded_file(): void
    {
        $this->slides($this->pdfFile())->assertSessionHasNoErrors();
        $path = $this->fresh()->slides_path;
        Storage::disk('local')->assertExists($path);

        $this->post('/teaching/my-lectures/'.$this->token, [
            'do' => 'permissions', 'perm_stamp' => SpeakerPermissions::fingerprint($this->fresh()), 'perm_recording' => '1',
        ])->assertSessionHasNoErrors();

        Storage::disk('local')->assertMissing($path);
        $this->assertNull($this->fresh()->slides_path);
        $this->assertNull($this->fresh()->slides_uploaded_at);
        // The text stays; the slides state is "Missing" again.
        $text = preg_replace('/\s+/', ' ', strip_tags($this->get('/teaching/my-lectures/'.$this->token)->getContent()));
        $this->assertStringContainsString('My teaching materials Slides Missing', $text);
    }

    public function test_deleting_the_proposal_removes_the_uploaded_file(): void
    {
        $this->slides($this->pdfFile())->assertSessionHasNoErrors();
        $this->assertCount(1, $this->stored());
        $this->proposal->forceFill(['outcome' => 'declined', 'outcome_at' => now()])->save();
        $this->assertTrue(ProposalDeleter::canDelete($this->fresh()));

        $this->actingAs(User::factory()->withRoles(Role::LectureTeam)->create())
            ->withSession(['auth.password_confirmed_at' => now()->unix()])
            ->delete('/admin/teaching/proposals/'.$this->proposal->id, ['at_step' => '3', 'at_outcome' => 'declined'])
            ->assertSessionHasNoErrors();

        $this->assertNull(LectureProposal::find($this->proposal->id));
        $this->assertSame([], $this->stored());
    }

    public function test_upload_limit_20_an_hour_per_proposal(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->slides($this->pdfFile())->assertSessionHasNoErrors();
        }
        $path = $this->fresh()->slides_path;

        $this->slides($this->pdfFile())->assertSessionHasErrors(['slides' => 'Too many tries. Please try again in 60 minutes.'], null, $this->bag());
        // Over the limit nothing is stored, not even for a file that is wrong.
        $this->slides($this->exeFile('x.pdf'), 'member')->assertSessionHasErrors(['slides' => 'Too many tries. Please try again in 60 minutes.'], null, $this->bag());

        $this->assertSame([$path], $this->stored());
        $this->assertSame($path, $this->fresh()->slides_path);

        $other = LectureProposal::factory()->create(['user_id' => $this->member->id, 'step' => 3, 'perm_slides_share' => true]);
        $this->actingAs($this->member)->post('/teaching/my-lectures/proposals/'.$other->id.'/slides', ['slides' => $this->pdfFile()])->assertSessionHasNoErrors();
        $this->assertNotNull($other->fresh()->slides_path);

        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC')->addHour()->addSecond());
        $this->slides($this->pdfFile())->assertSessionHasNoErrors();
    }

    // ----------------------------------------------------------------- texts

    public function test_texts_saved_with_times_through_both_routes(): void
    {
        $this->viaLink('texts', ['mat_reading' => "  Invented reading.\r\nSecond line.  ", 'mat_questions' => 'Question one?', 'mat_activity' => ''])
            ->assertSessionHasNoErrors()->assertSessionHas('status', SpeakerMaterials::SAVED)
            ->assertRedirect(url('/teaching/my-lectures/'.$this->token));

        $row = $this->fresh();
        $this->assertSame("Invented reading.\nSecond line.", $row->mat_reading);
        $this->assertSame('Question one?', $row->mat_questions);
        $this->assertNull($row->mat_activity);
        $this->assertNull($row->mat_activity_at, 'An empty text that was empty stays unchanged.');
        $this->assertSame(self::NOW, $row->mat_reading_at->format('Y-m-d H:i:s'));
        $this->assertSame(self::NOW, $row->mat_questions_at->format('Y-m-d H:i:s'));
        $this->assertSame(self::NOW, $row->materials_changed_at->format('Y-m-d H:i:s'));
        $this->assertNull($row->materials_sent_at);

        $this->viaMember('texts', ['mat_activity' => 'An idea.'])->assertSessionHasNoErrors()
            ->assertRedirect('/teaching/my-lectures#proposal-'.$this->proposal->id);
        $this->assertSame('An idea.', $this->fresh()->mat_activity);
        $this->assertSame("Invented reading.\nSecond line.", $this->fresh()->mat_reading, 'A text that is not in the post stays.');
    }

    public function test_text_of_3000_passes_3001_refused_and_typed_text_kept(): void
    {
        $this->viaLink('texts', ['mat_reading' => str_repeat('a', 3000)])->assertSessionHasNoErrors();
        $this->assertSame(3000, mb_strlen($this->fresh()->mat_reading));

        $this->viaLink('texts', ['mat_reading' => 'Short again.', 'mat_questions' => str_repeat('b', 3001)])
            ->assertSessionHasErrors(['mat_questions' => 'This is too long.'], null, $this->bag())
            ->assertSessionHasInput('mat_questions', str_repeat('b', 3001))
            ->assertSessionHasInput('mat_reading', 'Short again.');
        $this->assertSame(3000, mb_strlen($this->fresh()->mat_reading), 'Nothing was saved.');
        $this->assertNull($this->fresh()->mat_questions);

        $this->viaMember('texts', ['mat_activity' => str_repeat('c', 3001)])->assertSessionHasErrors(['mat_activity' => 'This is too long.'], null, $this->bag());
        $this->viaLink('texts', ['mat_activity' => ['a']])->assertSessionHasErrors(['mat_activity'], null, $this->bag());
    }

    public function test_the_typed_text_comes_back_in_the_form_after_an_error(): void
    {
        $long = str_repeat('x', 3001);
        $this->viaLink('texts', ['mat_reading' => $long])->assertRedirect();

        $this->followingRedirects()->post('/teaching/my-lectures/'.$this->token, ['do' => 'texts', 'mat_reading' => $long])
            ->assertSee('This is too long.')->assertSee($long, false);
    }

    public function test_unchanged_texts_say_nothing_changed(): void
    {
        $this->viaLink('texts', ['mat_reading' => 'Same text.'])->assertSessionHasNoErrors();
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC')->addHour());

        $this->viaMember('texts', ['mat_reading' => "Same text.\r\n"])->assertSessionHasErrors(['materials' => 'Nothing changed.'], null, $this->bag());
        $this->viaLink('texts', [])->assertSessionHasErrors(['materials' => 'Nothing changed.'], null, $this->bag());

        $this->assertSame(self::NOW, $this->fresh()->mat_reading_at->format('Y-m-d H:i:s'), 'The time did not move.');
    }

    public function test_clearing_a_text_counts_as_a_change(): void
    {
        $this->pending();
        $this->viaLink('send')->assertSessionHasNoErrors();
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC')->addHour());

        $this->viaLink('texts', ['mat_reading' => ''])->assertSessionHasNoErrors();

        $this->assertNull($this->fresh()->mat_reading);
        $this->assertSame('missing', SpeakerMaterials::states($this->fresh())['reading']['state']);
        $this->assertSame(['reading'], SpeakerMaterials::pendingItems($this->fresh()));
        $this->viaLink('send')->assertSessionHasNoErrors()->assertSessionHas('status', SpeakerMaterials::SENT);
    }

    // ---------------------------------------------------------- states, send

    public function test_states_missing_pending_sent(): void
    {
        $states = fn () => array_map(fn ($row) => $row['state'], SpeakerMaterials::states($this->fresh()));
        $this->assertSame(['slides' => 'missing', 'reading' => 'missing', 'questions' => 'missing', 'activity' => 'missing'], $states());

        $this->slides($this->pdfFile())->assertSessionHasNoErrors();
        $this->viaLink('texts', ['mat_reading' => 'Reading.', 'mat_questions' => 'Questions.'])->assertSessionHasNoErrors();
        $this->assertSame(['slides' => 'pending', 'reading' => 'pending', 'questions' => 'pending', 'activity' => 'missing'], $states());

        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC')->addMinutes(5));
        $this->viaLink('send')->assertSessionHasNoErrors();
        $this->assertSame(['slides' => 'sent', 'reading' => 'sent', 'questions' => 'sent', 'activity' => 'missing'], $states());

        // A save after the send turns only that item pending.
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC')->addMinutes(10));
        $this->viaLink('texts', ['mat_questions' => 'Better questions.'])->assertSessionHasNoErrors();
        $this->assertSame(['slides' => 'sent', 'reading' => 'sent', 'questions' => 'pending', 'activity' => 'missing'], $states());
        $this->assertSame(['questions'], SpeakerMaterials::pendingItems($this->fresh()));

        $page = $this->get('/teaching/my-lectures/'.$this->token)->getContent();
        $text = preg_replace('/\s+/', ' ', strip_tags($page));
        $this->assertStringContainsString('Saved 8 December 2026, 13:10 (Oslo time), not yet sent for review', $text);
        $this->assertStringContainsString('Sent for review', $text);
        $this->assertStringContainsString('Missing', $text);
        $this->assertStringContainsString('PDF', $text);
        $this->assertStringContainsString('Last sent 8 December 2026. The lecture team checks it before anything goes public.', $text);
    }

    public function test_an_accepted_item_is_accepted_until_it_changes_and_a_send_never_shares_the_second_of_an_acceptance(): void
    {
        $this->slides($this->pdfFile())->assertSessionHasNoErrors();
        $this->viaLink('texts', ['mat_reading' => 'Reading.'])->assertSessionHasNoErrors();
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC')->addMinutes(5));
        $this->viaLink('send')->assertSessionHasNoErrors();
        $this->proposal->forceFill(['materials_accepted_at' => now()])->save();
        $states = fn () => array_map(fn ($row) => $row['state'], SpeakerMaterials::states($this->fresh()));
        $this->assertSame(['slides' => 'accepted', 'reading' => 'accepted', 'questions' => 'missing', 'activity' => 'missing'], $states());

        // A save in the very second of the acceptance is later than it, so it is pending and never counted as accepted.
        $this->viaLink('texts', ['mat_reading' => 'Better reading.'])->assertSessionHasNoErrors();
        $this->assertSame(['slides' => 'accepted', 'reading' => 'pending', 'questions' => 'missing', 'activity' => 'missing'], $states());

        // A send in that second is stored one second after the acceptance.
        $this->viaLink('send')->assertSessionHasNoErrors();
        $fresh = $this->fresh();
        $this->assertSame($fresh->materials_accepted_at->getTimestamp() + 1, $fresh->materials_sent_at->getTimestamp());
        $this->assertSame(['slides' => 'accepted', 'reading' => 'sent', 'questions' => 'missing', 'activity' => 'missing'], $states());
    }

    public function test_slides_state_says_uploaded_with_the_time_and_the_button_changes(): void
    {
        $page = $this->get('/teaching/my-lectures/'.$this->token);
        $page->assertSee('My teaching materials')->assertSee('Slides file')->assertSee('Submit changes for review')->assertSee('Save the texts')
            ->assertSee('PDF, PowerPoint (.pptx) or OpenDocument (.odp), at most 25 MB.')
            ->assertSee('Reading list')->assertSee('Two questions to prepare')->assertSee('An idea for the activity')
            ->assertSee('>Upload<', false)->assertDontSee('Replace')->assertDontSee('Last sent');

        $this->slides($this->pdfFile())->assertSessionHasNoErrors();
        $text = preg_replace('/\s+/', ' ', strip_tags($this->get('/teaching/my-lectures/'.$this->token)->getContent()));
        $this->assertStringContainsString('Uploaded 8 December 2026, 13:00 (Oslo time), not yet sent for review', $text);
        $this->get('/teaching/my-lectures/'.$this->token)->assertSee('>Replace<', false);
    }

    public function test_time_uses_the_zone_of_the_series(): void
    {
        $series = LectureSeries::factory()->create(['timezone' => 'America/New_York']);
        $this->proposal->forceFill(['lecture_series_id' => $series->id])->save();
        $this->pending();

        $this->get('/teaching/my-lectures/'.$this->token)->assertSee('Saved 8 December 2026, 07:00 (New York time), not yet sent for review');
    }

    public function test_send_with_nothing_changed_is_refused(): void
    {
        foreach (['link', 'member'] as $route) {
            $answer = $route === 'link' ? $this->viaLink('send') : $this->viaMember('send');
            $answer->assertSessionHasErrors(['materials' => 'Upload a file or save a text first.'], null, $this->bag());
        }
        $this->assertNull($this->fresh()->materials_sent_at);
        $this->assertSame(0, TeachingLog::where('action', 'materials_sent')->count());

        $this->pending();
        $this->viaLink('send')->assertSessionHasNoErrors();
        // Sent once: a second press with nothing new is refused.
        $this->viaMember('send')->assertSessionHasErrors(['materials' => 'Upload a file or save a text first.'], null, $this->bag());
        $this->assertSame(1, TeachingLog::where('action', 'materials_sent')->count());
    }

    public function test_send_sets_time_and_logs_item_words_only(): void
    {
        $this->slides($this->pdfFile('Secret-Name.pdf'))->assertSessionHasNoErrors();
        $this->viaLink('texts', ['mat_reading' => 'SECRETTEXT reading', 'mat_activity' => 'SECRETTEXT activity'])->assertSessionHasNoErrors();
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC')->addMinutes(3));

        $this->viaMember('send')->assertSessionHas('status', 'Sent for review. The lecture team checks your changes before they go public.')
            ->assertRedirect('/teaching/my-lectures#proposal-'.$this->proposal->id);

        $this->assertSame('2026-12-08 12:03:00', $this->fresh()->materials_sent_at->format('Y-m-d H:i:s'));
        $this->assertNull($this->fresh()->materials_accepted_at);
        $this->assertSame(3, (int) $this->fresh()->step, 'The step does not move.');
        $log = TeachingLog::where('action', 'materials_sent')->get();
        $this->assertCount(1, $log);
        $this->assertSame($this->member->id, $log[0]->actor_id);
        $this->assertSame($this->proposal->id, $log[0]->lecture_proposal_id);
        $this->assertSame('slides reading activity', $log[0]->detail);
        // Uploads and saves are not logged; the private link logs no actor.
        $this->assertSame(1, TeachingLog::count());
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC')->addMinutes(6));
        $this->viaLink('texts', ['mat_questions' => 'Q?'])->assertSessionHasNoErrors();
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC')->addMinutes(9));
        $this->viaLink('send')->assertSessionHasNoErrors();
        $this->assertNull(TeachingLog::latest('id')->first()->actor_id);
        $this->assertSame('questions', TeachingLog::latest('id')->first()->detail);
        $this->assertStringNotContainsString('SECRETTEXT', json_encode(DB::table('teaching_log')->get()));
    }

    public function test_the_last_sent_line_shows_only_after_a_send(): void
    {
        $this->get('/teaching/my-lectures/'.$this->token)->assertDontSee('Last sent');
        $this->pending();
        $this->viaLink('send');
        $this->get('/teaching/my-lectures/'.$this->token)->assertSee('Last sent 8 December 2026. The lecture team checks it before anything goes public.');
    }

    // ------------------------------------------------------- before scheduled

    public function test_refused_before_scheduled_and_with_each_outcome(): void
    {
        $cases = [['step' => 0], ['step' => 1], ['step' => 2]];
        foreach (['needs_changes', 'declined', 'deferred', 'withdrawn', 'canceled'] as $outcome) {
            $cases[] = ['step' => 4, 'outcome' => $outcome, 'outcome_at' => now()];
        }
        foreach ($cases as $attrs) {
            $this->proposal->forceFill($attrs + ['outcome' => null, 'outcome_at' => null, 'materials_changed_at' => null])->save();
            $before = $this->fresh()->getAttributes();
            $note = ['materials' => SpeakerMaterials::CANNOT_CHANGE];

            $this->slides($this->pdfFile())->assertSessionHasErrors(['slides' => SpeakerMaterials::CANNOT_CHANGE], null, $this->bag());
            $this->viaLink('texts', ['mat_reading' => 'Text.'])->assertSessionHasErrors($note, null, $this->bag());
            $this->viaMember('texts', ['mat_reading' => 'Text.'])->assertSessionHasErrors($note, null, $this->bag());
            $this->viaMember('send')->assertSessionHasErrors($note, null, $this->bag());
            $this->viaLink('send')->assertSessionHasErrors($note, null, $this->bag());

            $this->assertSame($before, $this->fresh()->getAttributes(), json_encode($attrs));
            $this->assertSame([], $this->stored());
        }
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_a_send_is_refused_when_the_outcome_arrives_after_the_texts(): void
    {
        $this->pending();
        $this->proposal->forceFill(['outcome' => 'canceled', 'outcome_at' => now()])->save();

        $this->viaLink('send')->assertSessionHasErrors(['materials' => SpeakerMaterials::CANNOT_CHANGE], null, $this->bag());
        $this->assertNull($this->fresh()->materials_sent_at);
    }

    public function test_section_hidden_below_scheduled_and_uploads_note_stays(): void
    {
        $this->proposal->forceFill(['step' => 2])->save();

        $this->get('/teaching/my-lectures/'.$this->token)->assertDontSee('My teaching materials')->assertDontSee('Submit changes for review')
            ->assertSee('Uploads open once your lecture is scheduled.');

        $this->proposal->forceFill(['step' => 3])->save();
        $this->get('/teaching/my-lectures/'.$this->token)->assertSee('My teaching materials')->assertDontSee('Uploads open once your lecture is scheduled.');

        $this->proposal->forceFill(['outcome' => 'declined', 'outcome_at' => now()])->save();
        $this->get('/teaching/my-lectures/'.$this->token)->assertDontSee('My teaching materials');
    }

    public function test_texts_and_send_are_shown_and_accepted_at_every_step_from_scheduled(): void
    {
        foreach ([3, 4, 5, 6, 7] as $step) {
            DB::table('lecture_proposals')->where('id', $this->proposal->id)->update(['step' => $step, 'mat_reading' => null, 'mat_reading_at' => null, 'materials_changed_at' => null, 'materials_sent_at' => null]);
            $this->viaLink('texts', ['mat_reading' => 'Text at '.$step])->assertSessionHasNoErrors();
            $this->viaLink('send')->assertSessionHasNoErrors();
        }
    }

    // ---------------------------------------------------------- the private link

    public function test_posted_proposal_id_is_ignored_on_the_link(): void
    {
        $other = LectureProposal::factory()->create(['step' => 3, 'perm_slides_share' => true]);
        $before = $other->fresh()->getAttributes();

        $this->viaLink('texts', ['id' => $other->id, 'proposal_id' => $other->id, 'lecture_proposal_id' => $other->id, 'mat_reading' => 'Mine.'])->assertSessionHasNoErrors();
        $this->viaLink('slides', ['id' => $other->id, 'slides' => $this->pdfFile()])->assertSessionHasNoErrors();
        $this->viaLink('send', ['id' => $other->id])->assertSessionHasNoErrors();

        $this->assertSame($before, $other->fresh()->getAttributes());
        $this->assertSame('Mine.', $this->fresh()->mat_reading);
        $this->assertStringContainsString('/proposals/'.$this->proposal->id.'/', $this->fresh()->slides_path);
    }

    public function test_the_member_route_ignores_a_posted_proposal_id(): void
    {
        $other = LectureProposal::factory()->create(['user_id' => $this->member->id, 'step' => 3, 'perm_slides_share' => true]);
        $before = $other->fresh()->getAttributes();

        $this->viaMember('texts', ['id' => $other->id, 'mat_reading' => 'Mine.'])->assertSessionHasNoErrors();

        $this->assertSame($before, $other->fresh()->getAttributes());
        $this->assertSame('Mine.', $this->fresh()->mat_reading);
    }

    public function test_token_is_not_in_session_or_page_after_a_multipart_post(): void
    {
        config(['session.driver' => 'database']);
        $referrer = 'https://elsewhere.example.test/somewhere';

        foreach (['slides' => ['slides' => $this->pdfFile()], 'texts' => ['mat_reading' => 'Invented.'], 'send' => []] as $do => $body) {
            $response = $this->withHeader('Referer', $referrer)->post('/teaching/my-lectures/'.$this->token, ['do' => $do] + $body);
            $response->assertRedirect(url('/teaching/my-lectures/'.$this->token));
            $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        }
        $page = $this->get('/teaching/my-lectures/'.$this->token);
        $this->assertStringNotContainsString($this->token, $page->getContent());
        foreach (DB::table('sessions')->get() as $row) {
            $text = json_encode($row).base64_decode((string) $row->payload);
            $this->assertStringNotContainsString($this->token, $text);
            $this->assertStringNotContainsString('my-lectures/', $text);
        }
    }

    public function test_redirects_are_fixed_addresses(): void
    {
        $referrer = 'https://elsewhere.example.test/somewhere';
        $link = url('/teaching/my-lectures/'.$this->token);
        $member = '/teaching/my-lectures#proposal-'.$this->proposal->id;

        $this->withHeader('Referer', $referrer)->post('/teaching/my-lectures/'.$this->token, ['do' => 'send'])->assertRedirect($link);
        $this->withHeader('Referer', $referrer)->post('/teaching/my-lectures/'.$this->token, ['do' => 'slides'])->assertRedirect($link);
        $this->withHeader('Referer', $referrer)->actingAs($this->member)
            ->post('/teaching/my-lectures/proposals/'.$this->proposal->id.'/materials', ['mat_reading' => str_repeat('a', 3001)])->assertRedirect($member);
        $this->withHeader('Referer', $referrer)->actingAs($this->member)
            ->post('/teaching/my-lectures/proposals/'.$this->proposal->id.'/slides')->assertRedirect($member);
        $this->withHeader('Referer', $referrer)->actingAs($this->member)
            ->post('/teaching/my-lectures/proposals/'.$this->proposal->id.'/materials/send')->assertRedirect($member);
    }

    public function test_the_forms_on_the_link_page_have_no_address_and_the_member_forms_have_their_own(): void
    {
        $link = $this->get('/teaching/my-lectures/'.$this->token)->getContent();
        $this->assertStringNotContainsString($this->token, $link);
        $this->assertStringNotContainsString('/slides"', $link);
        $this->assertSame(3, substr_count($link, 'name="do" value="'.'slides"') + substr_count($link, 'name="do" value="texts"') + substr_count($link, 'name="do" value="send"'));
        $this->assertStringContainsString('enctype="multipart/form-data"', $link);

        $member = $this->actingAs($this->member)->get('/teaching/my-lectures')->getContent();
        foreach (['slides', 'materials', 'materials/send'] as $end) {
            $this->assertStringContainsString('/teaching/my-lectures/proposals/'.$this->proposal->id.'/'.$end.'"', $member);
        }
    }

    // ------------------------------------------------------------- escaping

    public function test_texts_are_escaped_on_speaker_and_team_pages(): void
    {
        $script = '<script>alert(1)</script>';
        $image = '"><img src=x onerror=alert(2)>';
        $this->viaLink('texts', ['mat_reading' => $script, 'mat_questions' => $image, 'mat_activity' => "Line one\nLine two"])->assertSessionHasNoErrors();
        $team = User::factory()->withRoles(Role::LectureTeam)->create();

        $pages = [
            $this->get('/teaching/my-lectures/'.$this->token)->getContent(),
            $this->actingAs($this->member)->get('/teaching/my-lectures')->getContent(),
            $this->actingAs($team)->get('/admin/teaching/proposals/'.$this->proposal->id)->getContent(),
        ];
        foreach ($pages as $page) {
            $this->assertStringNotContainsString($script, $page);
            $this->assertStringNotContainsString($image, $page);
            $this->assertStringNotContainsString('<img src=x', $page);
            $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $page);
            $this->assertStringContainsString('&quot;&gt;&lt;img src=x onerror=alert(2)&gt;', $page);
        }
    }

    // --------------------------------------------------------- data download

    public function test_data_download_has_texts_and_times_but_no_path(): void
    {
        $this->slides($this->pdfFile('Secret-Name.pdf'))->assertSessionHasNoErrors();
        $this->viaLink('texts', ['mat_reading' => 'Invented reading.'])->assertSessionHasNoErrors();
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC')->addMinutes(5));
        $this->viaLink('send')->assertSessionHasNoErrors();

        $response = $this->actingAs($this->member)->get('/members/profile/data')->assertOk();
        $materials = $response->json('lecture_proposals.0.materials');

        $this->assertSame('Invented reading.', $materials['reading_list']);
        $this->assertSame('2026-12-08T12:05:00+00:00', $materials['sent_for_review_at']);
        $this->assertSame('2026-12-08T12:00:00+00:00', $materials['slides_uploaded_at']);
        $this->assertSame('2026-12-08T12:00:00+00:00', $materials['reading_list_saved_at']);
        $this->assertNull($materials['idea_for_the_activity_saved_at']);
        $raw = $response->getContent();
        $this->assertStringNotContainsString('teaching\/proposals', $raw);
        $this->assertStringNotContainsString('slides-', $raw);
        $this->assertStringNotContainsString('Secret-Name', $raw);
        $this->assertStringNotContainsString($this->token, $raw);
    }

    public function test_the_files_helper_rules(): void
    {
        $this->assertTrue(ProposalFiles::belongsTo('teaching/proposals/5/slides-'.str_repeat('a', 40).'.pdf', 5));
        $this->assertFalse(ProposalFiles::belongsTo('teaching/proposals/5/slides-'.str_repeat('a', 40).'.pdf', 6));
        $this->assertFalse(ProposalFiles::belongsTo('teaching/proposals/5/../6/slides-'.str_repeat('a', 40).'.pdf', 5));
        $this->assertFalse(ProposalFiles::belongsTo('teaching/proposals/5/other.pdf', 5));
        $this->assertFalse(ProposalFiles::belongsTo(null, 5));
    }
}
