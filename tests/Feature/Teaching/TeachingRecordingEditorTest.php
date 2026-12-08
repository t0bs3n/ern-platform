<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use App\Models\User;
use App\Teaching\UnitDraft;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** R3-04: the recording, the chapters and the transcript in the editor. All data is invented. */
class TeachingRecordingEditorTest extends TestCase
{
    use RefreshDatabase;

    private const ID = 'AbC_dEf-123';

    private const LINK = 'https://www.youtube.com/watch?v=AbC_dEf-123&list=PLinvented&si=x1';

    private User $team;

    private TeachingUnit $unit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->team = User::factory()->withRoles(Role::LectureTeam)->create();
        $this->unit = TeachingUnit::factory()->create(['title' => 'An invented lecture', 'permission_recording' => true]);
    }

    private function address(string $tail = ''): string
    {
        return '/admin/teaching/units/'.$this->unit->id.$tail;
    }

    /** @param  array<string, mixed>  $over @return array<string, mixed> */
    private function form(array $over = []): array
    {
        return $over + [
            'title' => 'An invented lecture', 'speaker_line' => 'A. Speaker, Example University (example)', 'topic' => 'Governance',
            'level' => 'Master', 'prerequisites' => 'None', 'outcomes' => 'One outcome',
            'recording_url' => self::LINK, 'recording_minutes' => '45', 'recorded_on' => '2026-11-05', 'recorded_where' => 'at ERNC26',
            'chapters' => "0:00 Introduction\n9:30 Laboratory and field", 'transcript' => "0:12 Welcome\n0:20 Next point", 'transcript_checked' => '0',
            'draft_saved_at' => (string) ($this->unit->fresh()->draft_saved_at?->getTimestamp() ?? ''),
        ];
    }

    /** @param  array<string, mixed>  $over */
    private function save(array $over = [], ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->team)->from($this->address())->put($this->address(), $this->form($over));
    }

    /** The form of a save without the recording fields, as an older page would send it. */
    private function saveWithout(array $keys): TestResponse
    {
        $form = $this->form();
        foreach ($keys as $key) {
            unset($form[$key]);
        }

        return $this->actingAs($this->team)->from($this->address())->put($this->address(), $form);
    }

    /** @return array<string, mixed> */
    private function draft(): array
    {
        return $this->unit->fresh()->draft ?? [];
    }

    public function test_the_editor_shows_the_recording_fields_in_mockup_wording(): void
    {
        $this->actingAs($this->team)->get($this->address())->assertOk()
            ->assertSee('<legend>Recording</legend>', false)->assertSee('Link to the recording')->assertSee('Length in minutes')
            ->assertSee('The class plans and the unit page are built from this number.')
            ->assertSee('Recorded on')->assertSee('For example &quot;at ERNC26&quot;.', false)
            ->assertSee('placeholder="0:00 Introduction"', false)
            ->assertSee('One per line: a time and a title. They only help to jump. The recording is never cut.')
            ->assertSee('<legend>Transcript</legend>', false)->assertSee('A person has checked the transcript')
            ->assertSee('Paste WebVTT, SRT, or lines with a time and the text, for example 0:12 Welcome.')
            ->assertSee('min="1" max="180"', false)->assertDontSee('Open the recording');
    }

    public function test_saving_stores_provider_and_id_never_the_address(): void
    {
        $this->save()->assertRedirect($this->address())->assertSessionHas('status', 'Draft saved. Nothing is public until you publish.');

        $draft = $this->draft();
        $this->assertSame('youtube', $draft['recording_provider']);
        $this->assertSame(self::ID, $draft['recording_id']);
        $this->assertSame(45, $draft['recording_minutes']);
        $this->assertStringNotContainsString('youtube.com', (string) json_encode($draft));
        $this->assertStringNotContainsString('PLinvented', (string) json_encode($draft));

        $this->actingAs($this->team)->get($this->address())
            ->assertSee('value="https://www.youtube.com/watch?v=AbC_dEf-123"', false)
            ->assertDontSee('PLinvented')
            ->assertSee('Open the recording');
    }

    public function test_the_open_link_opens_a_new_tab_without_referrer(): void
    {
        $this->save();

        $this->actingAs($this->team)->get($this->address())
            ->assertSee('<a class="x-link" href="https://www.youtube.com/watch?v=AbC_dEf-123" target="_blank" rel="noopener noreferrer">Open the recording</a>', false);
    }

    public function test_a_refused_link_saves_nothing_and_shows_the_message(): void
    {
        foreach (['http://www.youtube.com/watch?v='.self::ID, 'https://www.youtube.com.example.org/watch?v='.self::ID, 'https://example.org/video', 'javascript:alert(1)', 'https://x@www.youtube.com/watch?v='.self::ID] as $link) {
            $this->save(['recording_url' => $link])->assertSessionHasErrors(['recording_url' => 'Enter a link to a video on YouTube or Twitch.']);
        }
        $this->assertNull($this->unit->fresh()->draft);

        $this->actingAs($this->team)->followingRedirects()->from($this->address())->put($this->address(), $this->form(['recording_url' => 'https://example.org/video']))
            ->assertOk()->assertSee('Enter a link to a video on YouTube or Twitch.')->assertSee('value="https://example.org/video"', false);
    }

    public function test_a_twitch_link_is_stored(): void
    {
        $this->save(['recording_url' => 'https://www.twitch.tv/videos/123456789?t=5s']);

        $this->assertSame('twitch', $this->draft()['recording_provider']);
        $this->assertSame('123456789', $this->draft()['recording_id']);
    }

    public function test_an_empty_link_clears_the_recording_in_the_draft(): void
    {
        $this->save();
        $this->save(['recording_url' => ''])->assertSessionHasNoErrors();

        $this->assertNull($this->draft()['recording_provider']);
        $this->assertNull($this->draft()['recording_id']);
    }

    public function test_length_limits(): void
    {
        foreach (['0', '181', 'abc', '-5', '4.5'] as $minutes) {
            $this->save(['recording_minutes' => $minutes])->assertSessionHasErrors(['recording_minutes' => 'Enter a number of minutes from 1 to 180.']);
        }
        $this->assertNull($this->unit->fresh()->draft);

        $this->save(['recording_minutes' => '180', 'chapters' => ''])->assertSessionHasNoErrors();
        $this->assertSame(180, $this->draft()['recording_minutes']);
        $this->save(['recording_minutes' => '', 'chapters' => ''])->assertSessionHasNoErrors();
        $this->assertNull($this->draft()['recording_minutes']);
    }

    public function test_chapters_are_stored_and_shown_back(): void
    {
        $this->save(['recording_minutes' => '120', 'chapters' => "0:00 Introduction\n\n9:30   Laboratory and field\n1:02:05 Late"])->assertSessionHasNoErrors();
        $this->assertSame([[0, 'Introduction'], [570, 'Laboratory and field'], [3725, 'Late']], $this->draft()['chapters']);
        $this->save(['recording_minutes' => '120', 'chapters' => "0:00 Introduction\n\n9:30   Laboratory and field\n1:02:05 Late"]);

        $this->actingAs($this->team)->get($this->address())->assertSee("0:00 Introduction\n9:30 Laboratory and field\n1:02:05 Late", false);

        $this->save(['recording_minutes' => '120', 'chapters' => ''])->assertSessionHasNoErrors();
        $this->assertNull($this->draft()['chapters']);
    }

    public function test_chapter_errors_name_the_line(): void
    {
        $this->save(['chapters' => "0:00 A\n1:00 B\nB without time"])
            ->assertSessionHasErrors(['chapters' => 'Line 3: write a time and a title, for example 9:30 Laboratory and field.']);
        $this->save(['chapters' => "5:00 A\n1:00 B"])->assertSessionHasErrors(['chapters' => 'Line 2: the times must go up from line to line.']);
        $this->save(['chapters' => '0:00 '.str_repeat('a', 81)])->assertSessionHasErrors(['chapters' => 'Line 1: the title is too long. At most 80 characters.']);
        $this->save(['recording_minutes' => '', 'chapters' => '0:00 A'])->assertSessionHasErrors(['chapters' => 'Enter the length in minutes first.']);
        $this->assertNull($this->unit->fresh()->draft);
    }

    public function test_a_chapter_after_the_end_is_refused(): void
    {
        $this->save(['recording_minutes' => '10', 'chapters' => '10:00 End'])
            ->assertSessionHasErrors(['chapters' => 'Line 1: this time is after the end of the recording.']);
        $this->save(['recording_minutes' => '10', 'chapters' => '9:59 Almost'])->assertSessionHasNoErrors();
    }

    public function test_chapters_without_a_sent_length_are_checked_against_the_stored_length(): void
    {
        $withoutLength = function (string $chapters): TestResponse {
            $form = $this->form(['chapters' => $chapters]);
            unset($form['recording_minutes']);

            return $this->actingAs($this->team)->from($this->address())->put($this->address(), $form);
        };

        $this->unit->forceFill(['recording_minutes' => null, 'draft' => null])->save();
        $withoutLength('0:00 A')->assertSessionHasErrors(['chapters' => 'Enter the length in minutes first.']);
        $this->assertNull($this->unit->fresh()->draft);

        $this->save(['recording_minutes' => '10', 'chapters' => '0:00 A'])->assertSessionHasNoErrors();
        $withoutLength('10:00 End')->assertSessionHasErrors(['chapters' => 'Line 1: this time is after the end of the recording.']);
        $withoutLength('9:59 Almost')->assertSessionHasNoErrors();
        $this->assertSame([[599, 'Almost']], $this->draft()['chapters']);
        $this->assertSame(10, $this->draft()['recording_minutes']);
    }

    public function test_control_characters_are_removed_from_where(): void
    {
        $this->save(['recorded_where' => "at\u{202E} ERNC26\u{200B}"])->assertSessionHasNoErrors();
        $this->assertSame('at ERNC26', $this->draft()['recorded_where']);
    }

    public function test_transcript_from_vtt_srt_and_plain_is_stored_normalized(): void
    {
        $this->save(['transcript' => "WEBVTT\n\n1\n00:00:01.000 --> 00:00:03.000 align:start\n<v A>Hello <i>there</i>\n\n00:00:04.000 --> 00:00:06.000\nSecond\n"]);
        $this->assertSame("0:01 Hello there\n0:04 Second", $this->draft()['transcript']);

        $this->save(['transcript' => "1\n00:00:01,000 --> 00:00:03,000\nOne\n\n2\n00:01:04,000 --> 00:01:06,000\nTwo\n"]);
        $this->assertSame("0:01 One\n1:04 Two", $this->draft()['transcript']);

        $this->save(['transcript' => "0:12   Welcome\r\n1:00:05 Late\r\n"]);
        $this->assertSame("0:12 Welcome\n60:05 Late", $this->draft()['transcript']);

        $this->actingAs($this->team)->get($this->address())->assertSee("0:12 Welcome\n60:05 Late", false);
    }

    public function test_a_garbage_transcript_is_refused(): void
    {
        $this->save(['transcript' => 'Just some prose without times.'])
            ->assertSessionHasErrors(['transcript' => 'Line 1: write a time and the text, for example 0:12 Welcome.']);
        $this->save(['transcript' => str_repeat("0:00 a\n", 300000)])->assertSessionHasErrors('transcript');
        $this->save(['transcript' => str_repeat('a', 2000001)])->assertSessionHasErrors('transcript');
        $this->assertNull($this->unit->fresh()->draft);
    }

    public function test_the_checked_box_is_stored_and_cleared_with_an_empty_transcript(): void
    {
        $this->save(['transcript_checked' => '1']);
        $this->assertTrue($this->draft()['transcript_checked']);

        $this->save(['transcript_checked' => '0']);
        $this->assertFalse($this->draft()['transcript_checked']);

        $this->save(['transcript_checked' => '1']);
        $this->save(['transcript' => '', 'transcript_checked' => '1']);
        $this->assertNull($this->draft()['transcript']);
        $this->assertFalse($this->draft()['transcript_checked']);

        $this->save(['transcript_checked' => 'maybe'])->assertSessionHasErrors(['transcript_checked' => 'Check the box or leave it empty.']);
    }

    public function test_recorded_on_and_where_are_saved_and_a_future_date_is_refused(): void
    {
        $this->save();
        $this->assertSame('2026-11-05', $this->draft()['recorded_on']);
        $this->assertSame('at ERNC26', $this->draft()['recorded_where']);

        $this->save(['recorded_on' => now()->addDays(2)->format('Y-m-d')])->assertSessionHasErrors(['recorded_on' => 'Enter a date that is not in the future.']);
        $this->save(['recorded_on' => '2026-13-45'])->assertSessionHasErrors(['recorded_on' => 'Enter a valid date.']);
        $this->save(['recorded_where' => str_repeat('w', 151)])->assertSessionHasErrors(['recorded_where' => 'This is too long.']);

        $this->save(['recorded_on' => '', 'recorded_where' => ''])->assertSessionHasNoErrors();
        $this->assertNull($this->draft()['recorded_on']);
        $this->assertNull($this->draft()['recorded_where']);
    }

    public function test_forged_lists_give_field_errors_not_500(): void
    {
        foreach (['recording_url', 'recording_minutes', 'recorded_on', 'recorded_where', 'chapters', 'transcript', 'transcript_checked'] as $field) {
            $this->save([$field => ['a', 'b']])->assertSessionHasErrors($field)->assertRedirect();
            $this->actingAs($this->team)->followingRedirects()->from($this->address())->put($this->address(), $this->form([$field => ['a', 'b']]))->assertOk();
        }
        $this->assertNull($this->unit->fresh()->draft);
    }

    public function test_saving_leaves_the_published_columns_and_public_unchanged(): void
    {
        $this->unit->forceFill(['status' => TeachingUnit::READY, 'version_minor' => 0, 'recording_provider' => 'youtube', 'recording_id' => 'zzzzzzzzzzz', 'recording_minutes' => 30, 'published_at' => now()])->save();
        $before = DB::table('teaching_units')->where('id', $this->unit->id)->first();

        $this->save()->assertSessionHasNoErrors();

        $after = DB::table('teaching_units')->where('id', $this->unit->id)->first();
        foreach (['recording_provider', 'recording_id', 'recording_minutes', 'chapters', 'recorded_on', 'recorded_where', 'transcript', 'transcript_checked', 'status', 'version_minor'] as $column) {
            $this->assertSame($before->$column, $after->$column, $column);
        }
        $this->get('/teaching')->assertOk();
    }

    public function test_a_form_without_the_recording_fields_keeps_the_draft_values(): void
    {
        $this->save(['transcript_checked' => '1']);
        $draft = $this->draft();

        $this->saveWithout(['recording_url', 'recording_minutes', 'recorded_on', 'recorded_where', 'chapters', 'transcript', 'transcript_checked'])->assertSessionHasNoErrors();

        $kept = $this->draft();
        foreach (UnitDraft::RECORDING_KEYS as $key) {
            $this->assertSame($draft[$key], $kept[$key], $key);
        }
    }

    public function test_a_stale_form_cannot_change_the_recording(): void
    {
        $this->save();
        $stale = (string) ($this->unit->fresh()->draft_saved_at->getTimestamp() - 5);

        $this->save(['recording_url' => 'https://youtu.be/ZZZZZZZZZZZ', 'draft_saved_at' => $stale])->assertSessionHasErrors('draft_saved_at');

        $this->assertSame(self::ID, $this->draft()['recording_id']);
    }

    public function test_publishing_copies_recording_chapters_and_transcript(): void
    {
        $this->save(['recording_minutes' => '45', 'transcript_checked' => '1']);
        $this->publish('recording')->assertSessionHasNoErrors();

        $unit = $this->unit->fresh();
        $this->assertSame(['youtube', self::ID, 45], [$unit->recording_provider, $unit->recording_id, $unit->recording_minutes]);
        $this->assertSame([[0, 'Introduction'], [570, 'Laboratory and field']], $unit->chapters);
        $this->assertSame("0:12 Welcome\n0:20 Next point", $unit->transcript);
        $this->assertTrue($unit->transcript_checked);
        $this->assertSame('2026-11-05', $unit->recorded_on->format('Y-m-d'));
        $this->assertSame('at ERNC26', $unit->recorded_where);
        $this->assertNull($unit->draft);
    }

    /** @param  array<string, mixed>  $draftChange */
    private function publish(string $status, array $draftChange = []): TestResponse
    {
        if ($draftChange !== []) {
            $unit = $this->unit->fresh();
            $unit->forceFill(['draft' => array_replace($unit->draft, $draftChange)])->save();
        }
        $stamp = (string) $this->unit->fresh()->draft_saved_at->getTimestamp();

        return $this->actingAs($this->team)->from($this->address())->post($this->address('/publish'), ['status' => $status, 'draft_saved_at' => $stamp]);
    }

    public function test_publishing_refuses_a_hand_edited_draft_with_a_bad_id_or_chapters(): void
    {
        $this->save();

        foreach ([['recording_id' => 'short'], ['recording_provider' => 'vimeo'], ['recording_id' => self::ID."\n"]] as $change) {
            $this->publish('recording', $change)->assertSessionHasErrors(['recording_url' => 'Enter a link to a video on YouTube or Twitch.']);
        }
        $this->save();
        $this->publish('draft', ['recording_id' => 'bad id'])->assertSessionHasErrors('recording_url');
        $this->save();
        $this->publish('recording', ['chapters' => [[3000, 'After the end']]])->assertSessionHasErrors('chapters');
        $this->publish('recording', ['chapters' => 'not a list'])->assertSessionHasErrors('chapters');
        $this->publish('recording', ['transcript' => str_repeat('a', 150001)])->assertSessionHasErrors('transcript');
        $this->publish('recording', ['recorded_on' => '2026-02-30'])->assertSessionHasErrors('recorded_on');

        $this->assertSame(TeachingUnit::DRAFT, $this->unit->fresh()->status);
        $this->assertNull($this->unit->fresh()->recording_id);
    }

    public function test_the_link_error_of_publishing_shows_on_the_link_field(): void
    {
        $this->save(['recording_url' => '']);

        $this->actingAs($this->team)->followingRedirects()->from($this->address())
            ->post($this->address('/publish'), ['status' => 'recording', 'draft_saved_at' => (string) $this->unit->fresh()->draft_saved_at->getTimestamp()])
            ->assertOk()->assertSee('<span class="x-err" id="f-recording_url-err">Add the link to the recording.</span>', false);
    }

    public function test_the_log_line_holds_no_address_and_no_text(): void
    {
        $this->save();

        $log = TeachingLog::firstOrFail();
        $this->assertSame(TeachingLog::DRAFT_SAVED, $log->action);
        $dump = json_encode($log->getAttributes());
        foreach (['youtube', self::ID, 'Welcome', 'Introduction', 'ERNC26'] as $text) {
            $this->assertStringNotContainsString($text, (string) $dump);
        }
    }

    public function test_the_preview_shows_minutes_and_chapter_count(): void
    {
        $this->actingAs($this->team)->get($this->address('/preview'))->assertOk()->assertDontSee('Recording: ');

        $this->save();

        $this->actingAs($this->team)->get($this->address('/preview'))->assertOk()->assertSee('Recording: 45 minutes, 2 chapters.');
        $this->save(['recording_minutes' => '1', 'chapters' => '0:00 Only']);
        $this->actingAs($this->team)->get($this->address('/preview'))->assertSee('Recording: 1 minute, 1 chapter.');
    }

    public function test_text_is_escaped(): void
    {
        $this->save(['chapters' => '0:00 <script>alert(1)</script> Title', 'transcript' => '0:01 &lt;script&gt;alert(2)&lt;/script&gt; words', 'recorded_where' => '<b>here</b>']);

        $this->actingAs($this->team)->get($this->address())->assertOk()
            ->assertDontSee('<script>alert', false)->assertDontSee('<b>here</b>', false)
            ->assertSee('&lt;script&gt;alert(2)&lt;/script&gt; words', false);
    }

    public function test_a_guest_saving_a_recording_is_sent_to_sign_in(): void
    {
        $this->put($this->address(), $this->form())->assertRedirect('/members/sign-in');
        $this->assertNull($this->unit->fresh()->draft);
    }

    public function test_members_editors_database_leads_and_reviewers_cannot_save_a_recording(): void
    {
        foreach ([[], [Role::Editor], [Role::DatabaseLead], [Role::Reviewer], [Role::ConferenceTeam], [Role::FinalEditor]] as $roles) {
            $this->save([], User::factory()->withRoles(...$roles)->create())->assertForbidden();
        }
        $this->assertNull($this->unit->fresh()->draft);
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_lecture_team_and_admin_can_save_a_recording(): void
    {
        $this->save([], User::factory()->withRoles(Role::LectureTeam)->create())->assertSessionHasNoErrors();
        $this->assertSame(self::ID, $this->draft()['recording_id']);

        $this->save([], User::factory()->withRoles(Role::Admin)->create())->assertSessionHasNoErrors();
        $this->assertSame(2, TeachingLog::count());
    }
}
