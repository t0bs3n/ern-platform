<?php

namespace Tests\Feature\Admin;

use App\Admin\LogLines;
use App\Conference\AbstractRecording;
use App\Enums\Role;
use App\Members\AnonymizeMember;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceAbstractAgreement;
use App\Models\ContentLog;
use App\Models\User;
use App\Teaching\Recording;
use App\Teaching\TeachingInputException;
use App\Teaching\Transcript;
use App\Teaching\WithheldTalkException;
use App\Teaching\WithheldTalks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use Tests\TestCase;
use Tests\Unit\Teaching\RecordingTest;

/**
 * R4-09: the recording, the transcript and the presenters' agreement in the abstract editor. Invented abstracts and
 * invented video ids only. The two withheld talks can never get any of it.
 */
class ConferenceAbstractRecordingTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/admin/conference/ernc26/abstracts';

    private const ID = 'AbC_dEf-123';

    private const WITHHELD = 'Equality Work in Esports';

    private Conference $conference;

    private User $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-12 12:00');
        $this->conference = Conference::factory()->upcoming()->create(['slug' => 'ernc26', 'name' => 'ERNC26']);
        $this->team = User::factory()->withRoles(Role::ConferenceTeam)->create();
    }

    /** @param array<string, mixed> $attributes */
    private function make(array $attributes = []): ConferenceAbstract
    {
        return ConferenceAbstract::factory()->for($this->conference)->published()->create($attributes);
    }

    /** A withheld abstract: its recording fields are empty (the model would refuse them). */
    private function withheld(string $title = self::WITHHELD): ConferenceAbstract
    {
        return $this->make(['title' => $title]);
    }

    private function url(ConferenceAbstract $abstract, string $tail = ''): string
    {
        return self::BASE.'/'.$abstract->id.$tail;
    }

    /**
     * Saves the recording form as the page would send it: the stamp of the stored row, then the given fields.
     *
     * @param  array<string, mixed>  $fields
     */
    private function save(ConferenceAbstract $abstract, array $fields, ?User $by = null, ?string $stamp = null): TestResponse
    {
        $body = ['recording_form' => '1', 'recording_stamp' => $stamp ?? AbstractRecording::fingerprint($abstract->fresh())] + $fields;

        return $this->actingAs($by ?? $this->team)->put($this->url($abstract, '/recording'), $body);
    }

    private function agree(array $more = []): array
    {
        return $more + ['recording_agreed' => '1', 'recording_agreed_source' => 'writing', 'recording_agreed_on' => '2026-12-10'];
    }

    /** A recorded and agreed abstract, stored through the model. */
    private function recorded(array $attributes = []): ConferenceAbstract
    {
        $abstract = $this->make($attributes);
        $abstract->forceFill([
            'recording_provider' => 'youtube', 'recording_id' => self::ID, 'recording_minutes' => 20,
            'transcript' => "0:00 An invented first line.\n0:20 An invented second line.", 'transcript_checked' => true,
            'recording_agreed' => true, 'recording_agreed_source' => 'registration', 'recording_agreed_on' => '2026-12-01',
        ])->save();

        return $abstract->fresh();
    }

    /** @return list<string> */
    private function log(): array
    {
        return ContentLog::orderBy('id')->get()->map(fn ($l) => $l->kind.':'.$l->action.':'.$l->item_id)->all();
    }

    public function test_the_editor_shows_the_recording_fieldset_in_its_wording(): void
    {
        $abstract = $this->recorded();

        $html = $this->actingAs($this->team)->get($this->url($abstract))->assertOk()
            ->assertSee('<legend>Recording</legend>', false)
            ->assertSee('Link to the recording')
            ->assertSee('https://www.youtube.com/watch?v='.self::ID, false)
            ->assertSee('Length in minutes')
            ->assertSee('The recording is in preparation')
            ->assertSee("Only without a link. Visitors see it only when the presenters' agreement is recorded.", false)
            ->assertSee('Transcript')
            ->assertSee('Paste WebVTT, SRT, or lines with a time and the text, for example 0:12 Welcome. Tags, settings and the repeated lines of automatic captions are removed.')
            ->assertSee('A person has checked the transcript')
            ->assertSee('The presenters agreed that this recording is shown')
            ->assertSee('Without it, the abstract page shows no recording, no transcript and nothing about a video.')
            ->assertSee('At registration')
            ->assertSee('In writing')
            ->assertSee('Agreed on')
            ->assertSee('Not in the future.')
            ->assertSee('Save the recording')
            ->assertDontSee('The class plans and the unit page are built from this number.')
            ->getContent();

        $this->assertStringContainsString('action="'.url($this->url($abstract, '/recording')).'"', $html);
        $this->assertStringContainsString('name="recording_stamp" value="'.AbstractRecording::fingerprint($abstract).'"', $html);
        $this->assertMatchesRegularExpression('/id="f-recording_agreed"[^>]*\schecked[\s>\/]/', $html);
        $this->assertMatchesRegularExpression('/value="registration"[^>]*\schecked[\s>\/]/', $html);
        $this->assertStringContainsString('value="2026-12-01"', $html);
    }

    public function test_the_new_abstract_form_has_no_recording_fieldset(): void
    {
        $this->actingAs($this->team)->get(self::BASE.'/new')->assertOk()
            ->assertDontSee('Link to the recording')
            ->assertDontSee('recording_stamp')
            ->assertDontSee('Save the recording');
    }

    #[DataProviderExternal(RecordingTest::class, 'accepted')]
    public function test_each_accepted_address_stores_provider_and_id_never_the_address(string $address, string $provider, string $id): void
    {
        $abstract = $this->make();

        $this->save($abstract, ['recording_url' => $address])->assertRedirect($this->url($abstract).'#recording')->assertSessionHasNoErrors();

        $row = $abstract->fresh();
        $this->assertSame($provider, $row->recording_provider);
        $this->assertSame($id, $row->recording_id);
        $this->assertStringNotContainsString('http', json_encode($row->getAttributes()));
    }

    #[DataProviderExternal(RecordingTest::class, 'refused')]
    public function test_each_refused_address_saves_nothing_and_shows_the_message(string $address): void
    {
        $abstract = $this->make();
        $before = json_encode($abstract->fresh()->getAttributes());

        // The framework trims outer white space before the rules run: an address that is only white space is an empty
        // link, and one that is valid once trimmed is saved as its id. Both are covered by their own tests.
        if (trim($address) === '' || Recording::parse(trim($address)) !== null) {
            $this->save($abstract, ['recording_url' => $address])->assertSessionHasNoErrors();
            $this->assertStringNotContainsString('http', json_encode($abstract->fresh()->getAttributes()));

            return;
        }

        $this->save($abstract, ['recording_url' => $address])->assertRedirect($this->url($abstract).'#recording')
            ->assertSessionHasErrors(['recording_url' => Recording::MESSAGE]);

        $this->assertSame($before, json_encode($abstract->fresh()->getAttributes()));
        $this->assertSame([], $this->log());
    }

    public function test_an_empty_link_clears_provider_and_id(): void
    {
        $abstract = $this->recorded();

        $this->save($abstract, $this->agree(['recording_url' => '', 'recording_minutes' => '20']))->assertSessionHasNoErrors();

        $row = $abstract->fresh();
        $this->assertNull($row->recording_provider);
        $this->assertNull($row->recording_id);
        $this->assertFalse($row->showsRecording());
    }

    public function test_the_open_link_opens_a_new_tab_without_referrer(): void
    {
        $abstract = $this->recorded();

        $html = $this->actingAs($this->team)->get($this->url($abstract))->getContent();

        $this->assertMatchesRegularExpression('#<a class="x-link" href="https://www\.youtube\.com/watch\?v='.self::ID.'" target="_blank" rel="noopener noreferrer">Open the recording<span class="x-vh"> \(opens in a new tab\)</span></a>#', $html);
        $this->actingAs($this->team)->get($this->url($this->make()))->assertDontSee('Open the recording');
    }

    #[DataProvider('badMinutes')]
    public function test_minutes_outside_1_to_180_are_refused(string $minutes): void
    {
        $abstract = $this->make();

        $this->save($abstract, ['recording_minutes' => $minutes])->assertSessionHasErrors(['recording_minutes' => 'Enter a number of minutes from 1 to 180.']);

        $this->assertNull($abstract->fresh()->recording_minutes);
    }

    /** @return array<string, array{string}> */
    public static function badMinutes(): array
    {
        return ['zero' => ['0'], 'negative' => ['-5'], 'too long' => ['181'], 'text' => ['abc'], 'decimal' => ['2.5']];
    }

    public function test_minutes_1_and_180_are_accepted_and_empty_clears_them(): void
    {
        $abstract = $this->make();
        foreach (['1' => 1, '180' => 180, '' => null] as $sent => $stored) {
            $this->save($abstract, ['recording_minutes' => $sent])->assertSessionHasNoErrors();
            $this->assertSame($stored, $abstract->fresh()->recording_minutes);
        }
    }

    public function test_a_transcript_from_vtt_srt_and_plain_is_stored_normalized(): void
    {
        $abstract = $this->make();
        $forms = [
            "WEBVTT\n\n00:00:12.000 --> 00:00:15.000\n<v Speaker>Welcome</v>\n" => '0:12 Welcome',
            "1\n00:00:12,000 --> 00:00:15,000\nWelcome\n" => '0:12 Welcome',
            "0:12 Welcome\n1:05 Thank you" => "0:12 Welcome\n1:05 Thank you",
        ];
        foreach ($forms as $typed => $stored) {
            $this->save($abstract, ['transcript' => $typed])->assertSessionHasNoErrors();
            $this->assertSame($stored, $abstract->fresh()->transcript);
            $this->assertSame(Transcript::parse($typed), $abstract->fresh()->transcript);
        }
        $html = $this->actingAs($this->team)->get($this->url($abstract))->getContent();
        $this->assertStringContainsString('1:05 Thank you', $html);
    }

    public function test_a_garbage_transcript_is_refused_with_the_line_message(): void
    {
        $abstract = $this->make();

        $this->save($abstract, ['transcript' => "just some words\nwithout any times"])->assertSessionHasErrors('transcript');
        $this->assertNull($abstract->fresh()->transcript);
        $message = session('errors')->first('transcript');
        $this->assertNotSame('', $message);
        $this->assertSame(
            (function () {
                try {
                    Transcript::parse("just some words\nwithout any times");
                } catch (TeachingInputException $e) {
                    return $e->getMessage();
                }
            })(),
            $message,
        );
    }

    public function test_a_transcript_over_the_limit_and_invalid_utf8_are_refused(): void
    {
        $abstract = $this->make();
        // Every line differs: the repeated lines of automatic captions are removed before the length is counted.
        $long = implode("\n", array_map(fn (int $i) => '0:01 line '.$i.' '.str_repeat('word ', 40), range(1, 900)));

        $this->save($abstract, ['transcript' => $long])
            ->assertSessionHasErrors(['transcript' => 'The transcript is too long: at most 150,000 characters.']);
        $this->save($abstract, ['transcript' => "0:01 caf\xE9 broken"])->assertSessionHasErrors(['transcript' => 'Use plain text.']);
        $this->save($abstract, ['transcript' => str_repeat('a', Transcript::INPUT_MAX + 1)])
            ->assertSessionHasErrors(['transcript' => 'The transcript is too long: at most 150,000 characters.']);
        $this->assertNull($abstract->fresh()->transcript);
    }

    public function test_the_checked_box_is_stored_and_cleared_with_an_empty_transcript(): void
    {
        $abstract = $this->make();

        $this->save($abstract, ['transcript' => '0:01 A line', 'transcript_checked' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue($abstract->fresh()->transcript_checked);

        $this->save($abstract, ['transcript' => '', 'transcript_checked' => '1'])->assertSessionHasNoErrors();
        $row = $abstract->fresh();
        $this->assertNull($row->transcript);
        $this->assertFalse($row->transcript_checked);

        $this->save($abstract, ['transcript' => '0:01 A line'])->assertSessionHasNoErrors();
        $this->assertFalse($abstract->fresh()->transcript_checked);
    }

    public function test_in_preparation_is_stored_only_without_a_link(): void
    {
        $abstract = $this->make();

        $this->save($abstract, ['recording_soon' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue($abstract->fresh()->recording_soon);

        // A saved link ends "in preparation", and it does not come back when the link is removed later.
        $this->save($abstract, ['recording_soon' => '1', 'recording_url' => 'https://youtu.be/'.self::ID])->assertSessionHasNoErrors();
        $this->assertFalse($abstract->fresh()->recording_soon);
        $this->save($abstract, ['recording_url' => ''])->assertSessionHasNoErrors();
        $this->assertFalse($abstract->fresh()->recording_soon);
    }

    public function test_ticking_needs_a_source_and_a_date(): void
    {
        $abstract = $this->make();

        $this->save($abstract, ['recording_agreed' => '1'])
            ->assertSessionHasErrors(['recording_agreed_source' => 'Choose where the presenters agreed.', 'recording_agreed_on' => 'Enter the date of the agreement.']);
        $this->save($abstract, ['recording_agreed' => '1', 'recording_agreed_source' => 'writing'])
            ->assertSessionHasErrors(['recording_agreed_on' => 'Enter the date of the agreement.'])->assertSessionDoesntHaveErrors('recording_agreed_source');
        $this->save($abstract, ['recording_agreed' => '1', 'recording_agreed_on' => '2026-12-10'])
            ->assertSessionHasErrors(['recording_agreed_source' => 'Choose where the presenters agreed.']);

        $this->assertFalse($abstract->fresh()->recording_agreed);
        $this->assertSame([], $this->log());
        $this->assertSame(0, ConferenceAbstractAgreement::count());
    }

    public function test_an_unknown_source_and_a_bad_date_are_refused(): void
    {
        $abstract = $this->make();

        $this->save($abstract, $this->agree(['recording_agreed_source' => 'by phone']))->assertSessionHasErrors(['recording_agreed_source' => 'Choose where the presenters agreed.']);
        foreach (['10.12.2026', '2026-13-01', '2026-02-30', 'tomorrow', '2026-12-1'] as $date) {
            $this->save($abstract, $this->agree(['recording_agreed_on' => $date]))->assertSessionHasErrors(['recording_agreed_on' => 'Enter a valid date.']);
        }
        $this->save($abstract, ['recording_agreed' => ['1']])->assertSessionHasErrors(['recording_agreed' => 'Please choose one.']);
        $this->save($abstract, ['recording_agreed' => 'yes'])->assertSessionHasErrors(['recording_agreed' => 'Please choose one.']);

        $this->assertFalse($abstract->fresh()->recording_agreed);
        $this->assertSame(0, ConferenceAbstractAgreement::count());
    }

    public function test_the_date_cannot_be_in_the_future_counted_in_berlin(): void
    {
        // 23:30 UTC on 12 December is 00:30 on 13 December in Berlin.
        $this->travelTo('2026-12-12 23:30:00');
        $abstract = $this->make();

        $this->save($abstract, $this->agree(['recording_agreed_on' => '2026-12-14']))
            ->assertSessionHasErrors(['recording_agreed_on' => 'The date of the agreement cannot be in the future.']);
        $this->assertFalse($abstract->fresh()->recording_agreed);

        $this->save($abstract, $this->agree(['recording_agreed_on' => '2026-12-13']))->assertSessionHasNoErrors();
        $this->assertSame('2026-12-13', $abstract->fresh()->recording_agreed_on->toDateString());
    }

    public function test_ticking_records_source_and_date_and_shows_the_recording(): void
    {
        $abstract = $this->make();

        $this->save($abstract, $this->agree([
            'recording_url' => 'https://www.youtube.com/watch?v='.self::ID, 'recording_minutes' => '25',
            'transcript' => '0:05 An invented line', 'recording_agreed_source' => 'registration',
        ]))->assertSessionHasNoErrors()->assertSessionHas('status', 'Saved.');

        $row = $abstract->fresh();
        $this->assertTrue($row->recording_agreed);
        $this->assertSame('registration', $row->recording_agreed_source);
        $this->assertSame('2026-12-10', $row->recording_agreed_on->toDateString());
        $this->assertSame(25, $row->recording_minutes);
        $this->assertTrue($row->showsRecording());
        $this->assertTrue($row->showsTranscript());
    }

    public function test_unticking_takes_recording_transcript_and_in_preparation_off_at_once(): void
    {
        $abstract = $this->recorded();
        $this->assertTrue($abstract->showsRecording());
        $soon = $this->make(['position' => 9]);
        $soon->forceFill(['recording_soon' => true, 'recording_agreed' => true, 'recording_agreed_source' => 'writing', 'recording_agreed_on' => '2026-12-01'])->save();
        $this->assertTrue($soon->fresh()->showsRecordingSoon());

        $this->save($abstract, ['recording_url' => 'https://youtu.be/'.self::ID, 'recording_minutes' => '20', 'transcript' => $abstract->transcript])
            ->assertSessionHas('status', 'The recording is no longer shown.');
        $this->save($soon, ['recording_soon' => '1'])->assertSessionHas('status', 'The recording is no longer shown.');

        $this->assertFalse($abstract->fresh()->showsRecording());
        $this->assertFalse($abstract->fresh()->showsTranscript());
        $this->assertFalse($soon->fresh()->showsRecordingSoon());
    }

    public function test_unticking_keeps_link_transcript_source_and_date_stored_and_ignores_changed_ones(): void
    {
        $abstract = $this->recorded();

        $this->save($abstract, [
            'recording_url' => 'https://youtu.be/'.self::ID, 'recording_minutes' => '20', 'transcript' => $abstract->transcript,
            'transcript_checked' => '1', 'recording_agreed_source' => 'writing', 'recording_agreed_on' => '2026-12-11',
        ])->assertSessionHasNoErrors();

        $row = $abstract->fresh();
        $this->assertFalse($row->recording_agreed);
        $this->assertSame(self::ID, $row->recording_id);
        $this->assertSame($abstract->transcript, $row->transcript);
        $this->assertTrue($row->transcript_checked);
        $this->assertSame('registration', $row->recording_agreed_source);
        $this->assertSame('2026-12-01', $row->recording_agreed_on->toDateString());

        $html = $this->actingAs($this->team)->get($this->url($abstract))->getContent();
        $this->assertStringContainsString('Recorded earlier: At registration, 1 December 2026. Kept as a record.', $html);
        $this->assertDoesNotMatchRegularExpression('/id="f-recording_agreed"[^>]*\schecked[\s>\/]/', $html);
    }

    public function test_ticking_again_needs_a_date_and_replaces_source_and_date(): void
    {
        $abstract = $this->recorded();
        $this->save($abstract, ['recording_url' => 'https://youtu.be/'.self::ID, 'transcript' => $abstract->transcript]);
        $this->assertFalse($abstract->fresh()->recording_agreed);

        $this->save($abstract, ['recording_url' => 'https://youtu.be/'.self::ID, 'recording_agreed' => '1', 'recording_agreed_source' => 'writing'])
            ->assertSessionHasErrors(['recording_agreed_on' => 'Enter the date of the agreement.']);
        $this->assertFalse($abstract->fresh()->recording_agreed);

        $this->save($abstract, ['recording_url' => 'https://youtu.be/'.self::ID, 'transcript' => $abstract->transcript] + $this->agree(['recording_agreed_on' => '2026-12-11']))
            ->assertSessionHasNoErrors();
        $row = $abstract->fresh();
        $this->assertTrue($row->recording_agreed);
        $this->assertSame('writing', $row->recording_agreed_source);
        $this->assertSame('2026-12-11', $row->recording_agreed_on->toDateString());
        $this->assertTrue($row->showsRecording());
    }

    public function test_the_abstract_list_shows_none_after_unticking(): void
    {
        $abstract = $this->recorded();
        $this->assertStringContainsString('Shown', $this->actingAs($this->team)->get(self::BASE)->getContent());

        $this->save($abstract, ['recording_url' => 'https://youtu.be/'.self::ID]);

        $html = $this->actingAs($this->team)->get(self::BASE)->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('/>\s*Shown\s*</', $html);
        $this->assertMatchesRegularExpression('/>\s*None\s*</', $html);
    }

    public function test_unticking_removes_the_video_tag_and_count_from_the_abstracts_list_at_once(): void
    {
        $past = Conference::factory()->create(['slug' => 'exconf-rec', 'name' => 'EXCONFREC']);
        $abstract = ConferenceAbstract::factory()->for($past)->published()->create(['title' => 'An invented talk about nothing']);
        $abstract->forceFill(['recording_provider' => 'youtube', 'recording_id' => self::ID, 'recording_agreed' => true, 'recording_agreed_source' => 'writing', 'recording_agreed_on' => '2026-12-01'])->save();
        $public = '/conferences/exconf-rec/abstracts';

        $html = $this->get($public)->assertOk()->getContent();
        $this->assertSame(1, preg_match_all('/<span class="x-tag"><svg[^>]*>.*?<\/svg>\s*Video<\/span>/s', $html));
        $this->assertStringContainsString('With video (1)', $html);

        $this->actingAs($this->team)->put('/admin/conference/exconf-rec/abstracts/'.$abstract->id.'/recording', [
            'recording_form' => '1', 'recording_stamp' => AbstractRecording::fingerprint($abstract->fresh()),
            'recording_url' => 'https://youtu.be/'.self::ID,
        ])->assertSessionHasNoErrors()->assertSessionHas('status', 'The recording is no longer shown.');

        $html = $this->get($public)->assertOk()->getContent();
        $this->assertSame(0, preg_match_all('/<span class="x-tag"><svg[^>]*>.*?<\/svg>\s*Video<\/span>/s', $html));
        $this->assertStringContainsString('With video (0)', $html);
        $this->assertStringNotContainsString('Video in preparation', $html);
    }

    public function test_a_refused_save_does_not_tick_an_unticked_box_again(): void
    {
        $abstract = $this->recorded();

        // The team unticked the agreement and the checked box, and typed a bad link: the page shows the boxes unticked.
        $this->save($abstract, ['recording_url' => 'https://example.org/nope', 'recording_soon' => '1'])
            ->assertSessionHasErrors('recording_url');
        $html = $this->actingAs($this->team)->get($this->url($abstract))->getContent();

        $this->assertDoesNotMatchRegularExpression('/id="f-recording_agreed"[^>]*\schecked[\s>\/]/', $html);
        $this->assertDoesNotMatchRegularExpression('/id="f-transcript_checked"[^>]*\schecked[\s>\/]/', $html);
        $this->assertMatchesRegularExpression('/id="f-recording_soon"[^>]*\schecked[\s>\/]/', $html);
        $this->assertStringContainsString('https://example.org/nope', $html);
        $this->assertTrue($abstract->fresh()->recording_agreed);
    }

    public function test_a_stale_form_is_refused_and_changes_nothing(): void
    {
        $abstract = $this->recorded();
        $oldStamp = AbstractRecording::fingerprint($abstract);
        // A colleague unticks the agreement while the page is open.
        $this->save($abstract, ['recording_url' => 'https://youtu.be/'.self::ID, 'transcript' => $abstract->transcript]);
        $before = json_encode($abstract->fresh()->getAttributes());
        $logBefore = $this->log();

        $this->save($abstract, $this->agree(['recording_url' => 'https://youtu.be/'.self::ID, 'transcript' => '0:01 Typed on the old page']), stamp: $oldStamp)
            ->assertRedirect($this->url($abstract).'#recording')
            ->assertSessionHasErrors(['recording_stamp' => 'The recording changed in the meantime. Reload the page.']);

        $this->assertSame($before, json_encode($abstract->fresh()->getAttributes()));
        $this->assertSame($logBefore, $this->log());
        $this->assertNull(session()->getOldInput('transcript'));
        $this->assertFalse($abstract->fresh()->recording_agreed);
        $this->followingRedirects()->actingAs($this->team)->put($this->url($abstract, '/recording'), ['recording_form' => '1', 'recording_stamp' => $oldStamp])
            ->assertOk()->assertSee('The recording changed in the meantime. Reload the page.')->assertSee('Not saved.');
    }

    public function test_a_missing_or_wrong_stamp_is_refused(): void
    {
        $abstract = $this->make();
        $this->actingAs($this->team)->put($this->url($abstract, '/recording'), ['recording_url' => 'https://youtu.be/'.self::ID])
            ->assertSessionHasErrors(['recording_stamp' => 'The recording changed in the meantime. Reload the page.']);
        $this->save($abstract, ['recording_url' => 'https://youtu.be/'.self::ID], stamp: str_repeat('a', 64))
            ->assertSessionHasErrors('recording_stamp');
        $this->assertNull($abstract->fresh()->recording_id);
    }

    public function test_the_form_cannot_change_title_status_or_content_fields(): void
    {
        $abstract = $this->make(['position' => 4, 'book_page' => 9]);
        $before = $abstract->fresh()->only(['title', 'byline', 'authors', 'sections', 'keywords', 'references', 'format', 'book_page', 'position', 'status', 'ref', 'conference_id']);

        $this->save($abstract, [
            'title' => 'A forged new title', 'byline' => 'Forged', 'status' => 'hidden', 'format' => 'poster', 'position' => '99',
            'book_page' => '1', 'ref' => 'x', 'conference_id' => '999', 'sections' => [['heading' => 'x', 'text' => 'y']],
            'recording_minutes' => '10',
        ])->assertSessionHasNoErrors();

        $this->assertSame($before, $abstract->fresh()->only(array_keys($before)));
        $this->assertSame(10, $abstract->fresh()->recording_minutes);
    }

    public function test_saving_works_on_a_draft_and_a_hidden_abstract_and_keeps_the_status(): void
    {
        foreach ([ConferenceAbstract::DRAFT, ConferenceAbstract::HIDDEN] as $status) {
            $abstract = $this->make(['status' => $status]);

            $this->save($abstract, $this->agree(['recording_url' => 'https://youtu.be/'.self::ID]))->assertSessionHasNoErrors();

            $row = $abstract->fresh();
            $this->assertSame($status, $row->status);
            $this->assertTrue($row->recording_agreed);
            $this->assertFalse($row->isPublic());
        }
    }

    public function test_the_content_save_leaves_the_recording_fields_alone(): void
    {
        $abstract = $this->recorded();
        $before = $abstract->only(ConferenceAbstract::RECORDING_FIELDS + ['recording_minutes', 'transcript_checked']);

        $this->actingAs($this->team)->put($this->url($abstract), [
            'title' => 'A changed invented title', 'byline' => 'Invented Author, Example University (example)', 'format' => 'talk', 'position' => '3',
            'sections' => [['heading' => 'Introduction', 'text' => 'An invented text.']],
            'recording_id' => 'ZZZZZZZZZZZ', 'recording_agreed' => '0', 'transcript' => 'forged', 'recording_url' => 'https://youtu.be/ZZZZZZZZZZZ',
        ])->assertSessionHasNoErrors();

        $row = $abstract->fresh();
        $this->assertSame('A changed invented title', $row->title);
        $this->assertSame(json_encode($before), json_encode($row->only(array_keys($before))));
        $this->assertSame(0, ConferenceAbstractAgreement::count());
    }

    public function test_log_lines_edited_agreement_both_or_none_with_ids_only(): void
    {
        $abstract = $this->make(['title' => 'An invented secret title']);
        $id = $abstract->id;

        // Only the recording: edited.
        $this->save($abstract, ['recording_url' => 'https://youtu.be/'.self::ID])->assertSessionHasNoErrors();
        // Only the agreement: agreement.
        $this->save($abstract, $this->agree(['recording_url' => 'https://youtu.be/'.self::ID]))->assertSessionHasNoErrors();
        // Both: edited and agreement.
        $this->save($abstract, ['recording_url' => 'https://youtu.be/ZZZZZZZZZZZ', 'transcript' => '0:01 A secret transcript line']);
        // Nothing changed: no line.
        $this->save($abstract, ['recording_url' => 'https://youtu.be/ZZZZZZZZZZZ', 'transcript' => '0:01 A secret transcript line']);

        $this->assertSame([
            "abstract:edited:$id", "abstract:agreement:$id", "abstract:edited:$id", "abstract:agreement:$id",
        ], $this->log());
        $dump = json_encode(ContentLog::all()->toArray());
        foreach (['secret', 'youtu', 'ZZZZ', 'AbC_'] as $word) {
            $this->assertStringNotContainsString($word, $dump);
        }
        $this->assertSame($this->team->id, ContentLog::first()->actor_id);
    }

    public function test_the_log_page_describes_the_agreement_line(): void
    {
        $abstract = $this->make();
        $this->save($abstract, $this->agree());
        $row = ContentLog::where('action', 'agreement')->firstOrFail();

        $this->assertSame("Changed the presenters' agreement for abstract ".$abstract->id, LogLines::describe('content', $row));
        $this->actingAs(User::factory()->withRoles(Role::Admin)->create())->get('/admin/system/logs/content')->assertOk()
            ->assertSee('Changed the presenters&#039; agreement for abstract '.$abstract->id, false);
        $this->assertSame('Edited abstract 5', LogLines::describe('content', (new ContentLog)->forceFill(['kind' => 'abstract', 'action' => 'edited', 'item_id' => 5])));
    }

    public function test_text_is_escaped(): void
    {
        $abstract = $this->make();
        $this->save($abstract, ['transcript' => '0:05 Tom & Jerry say 1 < 2'])->assertSessionHasNoErrors();
        $html = $this->actingAs($this->team)->get($this->url($abstract))->getContent();
        $this->assertStringContainsString('Tom &amp; Jerry say 1 &lt; 2', $html);

        // A stored value with markup (written through the model by another route) is shown as text too.
        $abstract->forceFill(['transcript' => '0:05 <script>alert("x")</script>'])->save();
        $html = $this->actingAs($this->team)->get($this->url($abstract))->getContent();
        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);

        // A typed address that is refused is shown back as text.
        $this->save($abstract, ['recording_url' => '"><script>alert(1)</script>'])->assertSessionHasErrors('recording_url');
        $html = $this->actingAs($this->team)->get($this->url($abstract))->getContent();
        $this->assertStringNotContainsString('<script>alert(1)', $html);
    }

    /** @return array<string, array{string}> */
    public static function withheldTitles(): array
    {
        return [
            'first talk' => ['Being an Esports Fan Across Borders'],
            'second talk' => ['Equality Work in Esports'],
            'spelling variant' => ['EQUALITY work in e-sports: a case study'],
        ];
    }

    #[DataProvider('withheldTitles')]
    public function test_a_withheld_abstract_shows_the_message_instead_of_the_fieldset(string $title): void
    {
        $abstract = $this->withheld($title);

        $html = $this->actingAs($this->team)->get($this->url($abstract))->assertOk()->assertSee(WithheldTalks::RECORDING_MESSAGE)->getContent();

        foreach (['name="recording_url"', 'name="transcript"', 'name="recording_agreed"', 'name="recording_stamp"', 'name="recording_minutes"', 'Save the recording'] as $needle) {
            $this->assertStringNotContainsString($needle, $html, $needle);
        }
    }

    /** @return array<string, array{array<string, string>}> */
    public static function withheldPosts(): array
    {
        return [
            'link' => [['recording_url' => 'https://youtu.be/AbC_dEf-123']],
            'minutes' => [['recording_minutes' => '20']],
            'in preparation' => [['recording_soon' => '1']],
            'transcript' => [['transcript' => '0:05 An invented line']],
            'checked' => [['transcript_checked' => '1']],
            'agreed' => [['recording_agreed' => '1']],
            'source' => [['recording_agreed_source' => 'writing']],
            'date' => [['recording_agreed_on' => '2026-12-10']],
            'all' => [['recording_url' => 'https://youtu.be/AbC_dEf-123', 'recording_minutes' => '20', 'recording_soon' => '1', 'transcript' => '0:05 An invented line',
                'transcript_checked' => '1', 'recording_agreed' => '1', 'recording_agreed_source' => 'writing', 'recording_agreed_on' => '2026-12-10']],
            'empty' => [[]],
        ];
    }

    /** @param array<string, string> $fields */
    #[DataProvider('withheldPosts')]
    public function test_a_withheld_abstract_refuses_every_field_posted_by_hand(array $fields): void
    {
        $abstract = $this->withheld();
        $before = json_encode($abstract->fresh()->getAttributes());

        $this->save($abstract, $fields)->assertRedirect($this->url($abstract).'#recording')
            ->assertSessionHasErrors(['recording' => WithheldTalks::RECORDING_MESSAGE]);

        $this->assertSame($before, json_encode($abstract->fresh()->getAttributes()));
        $this->assertSame([], $this->log());
        $this->assertSame(0, ConferenceAbstractAgreement::count());
        $this->followingRedirects()->actingAs($this->team)->put($this->url($abstract, '/recording'), ['recording_form' => '1', 'transcript' => '0:01 x'])
            ->assertOk()->assertSee('Not saved.')->assertSee(WithheldTalks::RECORDING_MESSAGE);
    }

    public function test_the_withheld_refusal_comes_before_field_errors(): void
    {
        $abstract = $this->withheld();

        $response = $this->save($abstract, ['recording_url' => 'https://example.org/bad', 'recording_agreed' => '1', 'recording_agreed_on' => '2099-01-01', 'recording_minutes' => '999']);

        $response->assertSessionHasErrors(['recording' => WithheldTalks::RECORDING_MESSAGE]);
        $errors = session('errors')->getBag('default')->keys();
        $this->assertSame(['recording'], $errors);
    }

    public function test_the_withheld_refusal_puts_no_input_in_the_session(): void
    {
        $abstract = $this->withheld();

        $this->save($abstract, ['transcript' => '0:05 A pasted line of a withheld talk', 'recording_url' => 'https://youtu.be/AbC_dEf-123']);

        $this->assertNull(session()->get('_old_input'));
    }

    public function test_an_abstract_renamed_to_a_withheld_title_after_the_page_opened_is_refused(): void
    {
        $abstract = $this->make(['title' => 'An invented neutral title']);
        $stamp = AbstractRecording::fingerprint($abstract);
        // A colleague renames the row in the database right after the request has loaded it (so the request's own check
        // sees the old title). Only the locked-row check of the controller can stop the save: the post carries a field
        // the model's own guard allows (the length), so the model would not refuse it.
        $renamed = false;
        $armed = false;
        ConferenceAbstract::retrieved(function (ConferenceAbstract $row) use (&$renamed, &$armed, $abstract): void {
            if ($armed && ! $renamed && $row->id === $abstract->id) {
                $renamed = true;
                DB::table('conference_abstracts')->where('id', $abstract->id)->update(['title' => self::WITHHELD]);
            }
        });
        $updatedAt = $abstract->fresh()->updated_at->toDateTimeString();
        $armed = true;

        $this->save($abstract, ['recording_minutes' => '20'], stamp: $stamp)
            ->assertSessionHasErrors(['recording' => WithheldTalks::RECORDING_MESSAGE]);

        $this->assertTrue($renamed);
        $this->assertNull($abstract->fresh()->recording_minutes);
        $this->assertSame(self::WITHHELD, $abstract->fresh()->title);
        $this->assertSame($updatedAt, $abstract->fresh()->updated_at->toDateTimeString());
        $this->assertSame([], $this->log());
        $this->assertSame(0, ConferenceAbstractAgreement::count());
    }

    public function test_an_unticked_agreement_ignores_the_place_and_the_date_even_when_they_are_bad(): void
    {
        $abstract = $this->recorded();

        $this->save($abstract, ['recording_url' => 'https://youtu.be/'.self::ID, 'recording_agreed_source' => 'by phone', 'recording_agreed_on' => 'tomorrow'])
            ->assertSessionHasNoErrors();

        $row = $abstract->fresh();
        $this->assertFalse($row->recording_agreed);
        $this->assertSame('registration', $row->recording_agreed_source);
        $this->assertSame('2026-12-01', $row->recording_agreed_on->toDateString());
    }

    public function test_get_on_the_recording_address_is_not_allowed(): void
    {
        $abstract = $this->make();

        $this->actingAs($this->team)->get($this->url($abstract, '/recording'))->assertStatus(405);
    }

    public function test_a_hidden_box_for_unticking_is_the_safe_direction(): void
    {
        $abstract = $this->recorded();

        // A forged post without the box unticks (never ticks).
        $this->save($abstract, ['recording_url' => 'https://youtu.be/'.self::ID])->assertSessionHasNoErrors();

        $this->assertFalse($abstract->fresh()->showsRecording());
    }

    public function test_ticking_unticking_and_ticking_again_add_history_rows_in_order(): void
    {
        $abstract = $this->make();
        $link = ['recording_url' => 'https://youtu.be/'.self::ID];

        $this->save($abstract, $link + $this->agree(['recording_agreed_source' => 'registration', 'recording_agreed_on' => '2026-12-01']));
        $this->save($abstract, $link + ['recording_minutes' => '12']);
        $this->save($abstract, $link + $this->agree(['recording_minutes' => '12']));
        // A save that changes nothing about the agreement adds no row.
        $this->save($abstract, $link + $this->agree(['recording_minutes' => '13']));

        $rows = ConferenceAbstractAgreement::orderBy('id')->get();
        $this->assertCount(3, $rows);
        $this->assertSame([true, false, true], $rows->map->agreed->all());
        $this->assertSame(['registration', null, 'writing'], $rows->map->source->all());
        $this->assertSame(['2026-12-01', null, '2026-12-10'], $rows->map(fn ($r) => $r->agreed_on?->toDateString())->all());
        $this->assertSame([$this->team->id, $this->team->id, $this->team->id], $rows->map->changed_by->all());
        $this->assertSame([$abstract->id], $rows->pluck('conference_abstract_id')->unique()->values()->all());
        $this->assertSame('2026-12-12 12:00:00', $rows[0]->created_at->format('Y-m-d H:i:s'));
    }

    public function test_a_changed_date_while_ticked_adds_a_row_and_a_refused_save_adds_none(): void
    {
        $abstract = $this->recorded();
        $link = ['recording_url' => 'https://youtu.be/'.self::ID, 'transcript' => $abstract->transcript, 'recording_minutes' => '20', 'transcript_checked' => '1'];

        $this->save($abstract, $link + $this->agree(['recording_agreed_source' => 'registration', 'recording_agreed_on' => '2026-12-01']));
        $this->assertSame(0, ConferenceAbstractAgreement::count());

        $this->save($abstract, $link + $this->agree(['recording_agreed_on' => '2026-12-05']));
        $this->assertSame(1, ConferenceAbstractAgreement::count());

        $this->save($abstract, $link + $this->agree(['recording_agreed_on' => '2099-01-01']))->assertSessionHasErrors('recording_agreed_on');
        $this->assertSame(1, ConferenceAbstractAgreement::count());
    }

    public function test_content_saves_publish_and_hide_add_no_history_rows(): void
    {
        $abstract = $this->recorded();

        $this->actingAs($this->team)->put($this->url($abstract), [
            'title' => 'A changed invented title', 'byline' => 'Invented Author, Example University (example)', 'format' => 'talk', 'position' => '3',
            'sections' => [['heading' => 'Introduction', 'text' => 'An invented text.']],
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->team)->post($this->url($abstract, '/hide'));
        $this->actingAs($this->team)->post($this->url($abstract, '/publish'));

        $this->assertSame(0, ConferenceAbstractAgreement::count());
    }

    public function test_the_history_shows_on_the_editor_newest_first_without_names_and_nowhere_public(): void
    {
        $abstract = $this->make();
        $link = ['recording_url' => 'https://youtu.be/'.self::ID];
        $this->save($abstract, $link + $this->agree(['recording_agreed_source' => 'registration', 'recording_agreed_on' => '2026-12-01']));
        $this->travelTo('2026-12-13 12:00');
        $this->save($abstract, $link);

        $html = $this->actingAs($this->team)->get($this->url($abstract))->assertOk()->assertSee('Earlier agreements')->getContent();

        $withdrawn = strpos($html, 'Withdrawn, recorded 13 December 2026');
        $agreed = strpos($html, 'Agreed at registration on 1 December 2026, recorded 12 December 2026');
        $this->assertNotFalse($withdrawn);
        $this->assertNotFalse($agreed);
        $this->assertLessThan($agreed, $withdrawn);
        $this->assertStringNotContainsString($this->team->first_name.' '.$this->team->last_name, substr($html, (int) $withdrawn - 400, 900));

        $this->actingAs($this->team)->get($this->url($this->make()))->assertDontSee('Earlier agreements');
        $this->post('/logout');
        foreach (['/conferences/ernc26', '/conferences/ernc26/abstracts'] as $public) {
            $this->get($public)->assertDontSee('Earlier agreements')->assertDontSee('Withdrawn, recorded');
        }
    }

    public function test_the_history_goes_with_the_abstract_and_never_exists_for_a_withheld_one(): void
    {
        $abstract = $this->make();
        $this->save($abstract, $this->agree());
        $this->assertSame(1, ConferenceAbstractAgreement::count());

        $abstract->delete();

        $this->assertSame(0, ConferenceAbstractAgreement::count());
        $withheld = $this->withheld();
        $this->save($withheld, $this->agree());
        $this->assertSame(0, ConferenceAbstractAgreement::count());
    }

    public function test_the_history_table_and_its_rollback(): void
    {
        $columns = ['id', 'conference_abstract_id', 'agreed', 'source', 'agreed_on', 'changed_by', 'created_at'];
        $this->assertEqualsCanonicalizing($columns, Schema::getColumnListing('conference_abstract_agreements'));

        $migration = require base_path('database/migrations/2027_01_05_100000_create_conference_abstract_agreements_table.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('conference_abstract_agreements'));
        $migration->up();
        $this->assertTrue(Schema::hasTable('conference_abstract_agreements'));
    }

    public function test_when_a_membership_ends_the_history_keeps_its_rows_and_loses_the_link(): void
    {
        $this->assertSame('unlink', AnonymizeMember::REFERENCES['conference_abstract_agreements.changed_by']);
        $member = User::factory()->withRoles(Role::ConferenceTeam)->create();
        $abstract = $this->make();
        $this->save($abstract, $this->agree(), by: $member);
        $this->assertSame($member->id, ConferenceAbstractAgreement::first()->changed_by);

        app(AnonymizeMember::class)($member, now());

        $row = ConferenceAbstractAgreement::firstOrFail();
        $this->assertNull($row->changed_by);
        $this->assertTrue($row->agreed);
        $this->assertSame('writing', $row->source);
    }

    public function test_the_withheld_talk_titles_stay_withheld_in_the_model_as_the_last_layer(): void
    {
        $abstract = $this->withheld();

        $this->expectException(WithheldTalkException::class);
        $abstract->forceFill(['recording_agreed' => true])->save();
    }
}
