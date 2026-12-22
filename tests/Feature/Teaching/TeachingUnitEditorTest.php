<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use App\Models\User;
use App\Teaching\UnitDraft;
use App\Teaching\WithheldTalks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R3-02: the editor, drafts and the preview. */
class TeachingUnitEditorTest extends TestCase
{
    use RefreshDatabase;

    private User $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->team = User::factory()->withRoles(Role::LectureTeam)->create();
    }

    private function ready(): TeachingUnit
    {
        $unit = TeachingUnit::factory()->create([
            'title' => 'A published invented lecture', 'speaker_line' => 'A. Speaker, Example University (example)',
            'topic' => 'Research methods', 'level' => 'Master', 'outcomes' => "First published outcome\nSecond published outcome",
            'brief_start' => 'Published start',
        ]);
        $unit->forceFill([
            'status' => TeachingUnit::READY, 'permission_recording' => true, 'version_minor' => 2, 'published_at' => now()->subDay(),
            'recording_id' => 'exampleA01', 'recording_minutes' => 40,
        ])->save();

        return $unit;
    }

    /** @param  array<string, mixed>  $over @return array<string, mixed> */
    private function form(TeachingUnit $unit, array $over = []): array
    {
        return $over + [
            'title' => 'A new draft title', 'speaker_line' => 'B. Speaker, Draft University (example)', 'topic' => 'Governance',
            'level' => 'Doctoral', 'prerequisites' => 'Basic statistics', 'brief_start' => 'Draft start', 'brief_purpose' => 'Draft purpose',
            'brief_conclusion' => 'Draft conclusion', 'outcomes' => "Draft outcome one\nDraft outcome two", 'questions_before' => 'Before one',
            'questions_seminar' => 'Seminar one', 'activity' => 'Draft activity',
            'draft_saved_at' => (string) UnitDraft::stamp($unit->fresh()),
        ];
    }

    private function save(TeachingUnit $unit, array $over = []): TestResponse
    {
        return $this->actingAs($this->team)->from('/admin/teaching/units/'.$unit->id)->put('/admin/teaching/units/'.$unit->id, $this->form($unit, $over));
    }

    public function test_the_editor_shows_published_values_without_a_draft_and_draft_values_with_one(): void
    {
        $unit = $this->ready();

        $this->actingAs($this->team)->get('/admin/teaching/units/'.$unit->id)->assertOk()
            ->assertSee('Edit teaching unit · published version 1.2', false)
            ->assertSee('A published invented lecture')->assertSee('First published outcome')->assertSee('Published start')
            ->assertSee('One per line. Shown on the unit page and in the teacher guide.')
            ->assertSee('Save the draft')->assertSee('Preview')->assertSee('Back to the teaching library')
            ->assertDontSee('draft for 1.');

        $this->save($unit)->assertRedirect('/admin/teaching/units/'.$unit->id)->assertSessionHas('status', 'Draft saved. Nothing is public until you publish.');

        $this->actingAs($this->team)->get('/admin/teaching/units/'.$unit->id)
            ->assertSee('A new draft title')->assertSee('Draft outcome one')->assertSee('Draft start')
            ->assertSee('draft for 1.3 saved')->assertSee('(Oslo time)')->assertDontSee('First published outcome');
    }

    public function test_a_new_unit_reads_not_published_yet(): void
    {
        $unit = TeachingUnit::factory()->create();

        $this->actingAs($this->team)->get('/admin/teaching/units/'.$unit->id)->assertSee('not published yet');
    }

    public function test_saving_a_draft_keeps_the_published_columns_and_public_unchanged(): void
    {
        $unit = $this->ready();
        $before = TeachingUnit::query()->findOrFail($unit->id)->getAttributes();
        $publicBefore = TeachingUnit::public()->pluck('title')->all();

        $this->save($unit)->assertSessionHasNoErrors();

        $after = TeachingUnit::findOrFail($unit->id);
        foreach (['title', 'slug', 'speaker_line', 'topic', 'level', 'prerequisites', 'brief_start', 'outcomes', 'status', 'version_minor', 'permission_recording', 'recording_id', 'recording_minutes', 'published_at'] as $column) {
            $this->assertSame($before[$column], $after->getAttributes()[$column], $column);
        }
        $this->assertSame($publicBefore, TeachingUnit::public()->pluck('title')->all());
        $this->assertTrue($after->isPublic());
        $this->assertSame('A new draft title', $after->draft['title']);
        $this->assertSame($this->team->id, $after->draft_saved_by);
        $this->assertNotNull($after->draft_saved_at);
    }

    public function test_saving_a_draft_logs_draft_saved_with_the_actor_id_and_no_title(): void
    {
        $unit = $this->ready();

        $this->save($unit);

        $log = TeachingLog::firstOrFail();
        $this->assertSame(TeachingLog::DRAFT_SAVED, $log->action);
        $this->assertSame($this->team->id, $log->actor_id);
        $this->assertSame($unit->id, $log->teaching_unit_id);
        $this->assertNull($log->detail);
    }

    public function test_the_draft_keeps_keys_of_later_tasks(): void
    {
        $unit = $this->ready();
        $unit->forceFill(['draft' => ['title' => 'Old', 'publication_ids' => [3, 4], 'slides_path' => 'x/y.pdf'], 'draft_saved_at' => now()->subHour()])->save();

        $this->save($unit)->assertSessionHasNoErrors();

        $draft = $unit->fresh()->draft;
        $this->assertSame([3, 4], $draft['publication_ids']);
        $this->assertSame('x/y.pdf', $draft['slides_path']);
        $this->assertSame('A new draft title', $draft['title']);
    }

    public function test_a_first_draft_starts_from_every_content_column(): void
    {
        $unit = $this->ready();

        $this->save($unit, ['title' => 'Only the title changes'] + $this->form($unit));

        $draft = $unit->fresh()->draft;
        $this->assertSame('exampleA01', $draft['recording_id']);
        $this->assertSame(40, $draft['recording_minutes']);
    }

    public function test_line_fields_are_normalized_and_limited(): void
    {
        $unit = $this->ready();

        $this->save($unit, ['outcomes' => "  One  \r\n\r\n Two \n"]);
        $this->assertSame("One\nTwo", $unit->fresh()->draft['outcomes']);

        $stamp = $unit->fresh()->draft_saved_at->getTimestamp();
        foreach (['outcomes', 'questions_before', 'questions_seminar'] as $field) {
            $this->save($unit, [$field => implode("\n", array_fill(0, 11, 'x')), 'draft_saved_at' => (string) $stamp])
                ->assertSessionHasErrors([$field => 'At most 10 lines of 300 characters each.']);
            $this->save($unit, [$field => str_repeat('é', 301), 'draft_saved_at' => (string) $stamp])
                ->assertSessionHasErrors([$field => 'At most 10 lines of 300 characters each.']);
        }
        $this->save($unit, ['outcomes' => str_repeat('é', 300), 'draft_saved_at' => (string) $stamp])->assertSessionHasNoErrors();
    }

    public function test_empty_fields_are_stored_as_none_or_null(): void
    {
        $unit = $this->ready();

        $this->save($unit, ['prerequisites' => '', 'activity' => '', 'brief_start' => '']);

        $draft = $unit->fresh()->draft;
        $this->assertSame('None', $draft['prerequisites']);
        $this->assertNull($draft['activity']);
        $this->assertNull($draft['brief_start']);
    }

    public function test_level_outside_the_list_is_refused(): void
    {
        $unit = $this->ready();

        $this->save($unit, ['level' => 'Kindergarten'])->assertSessionHasErrors('level');
        $this->assertNull($unit->fresh()->draft);
    }

    public function test_the_title_is_required_and_limited_but_nothing_else_is(): void
    {
        $unit = $this->ready();

        $this->save($unit, ['title' => ''])->assertSessionHasErrors(['title' => 'Enter a title.']);
        $this->save($unit, ['title' => str_repeat('a', 251)])->assertSessionHasErrors('title');
        $this->save($unit, ['speaker_line' => str_repeat('a', 501)])->assertSessionHasErrors('speaker_line');
        $this->save($unit, ['topic' => str_repeat('a', 61)])->assertSessionHasErrors('topic');
        $this->save($unit, ['prerequisites' => str_repeat('a', 201)])->assertSessionHasErrors('prerequisites');
        $this->save($unit, ['brief_purpose' => str_repeat('a', 601)])->assertSessionHasErrors('brief_purpose');
        $this->save($unit, ['activity' => str_repeat('a', 1501)])->assertSessionHasErrors('activity');
        $this->assertNull($unit->fresh()->draft);

        $this->save($unit, ['speaker_line' => '', 'topic' => '', 'level' => '', 'outcomes' => ''])->assertSessionHasNoErrors();
    }

    /** @return array<string, array{string}> */
    public static function fields(): array
    {
        return array_map(fn (string $f) => [$f], ['title', 'speaker_line', 'topic', 'level', 'prerequisites', 'brief_start', 'brief_purpose', 'brief_conclusion', 'outcomes', 'questions_before', 'questions_seminar', 'activity', 'draft_saved_at', 'recording_url', 'recording_minutes', 'recorded_on', 'recorded_where', 'chapters', 'transcript', 'transcript_checked']);
    }

    #[DataProvider('fields')]
    public function test_forged_lists_give_field_errors_not_500(string $field): void
    {
        $unit = $this->ready();

        $this->save($unit, [$field => ['a', 'b']])->assertSessionHasErrors($field)->assertRedirect();
        // The editor opens again with the refused input, whatever was forged.
        $this->actingAs($this->team)->followingRedirects()->from('/admin/teaching/units/'.$unit->id)
            ->put('/admin/teaching/units/'.$unit->id, $this->form($unit, [$field => ['a', 'b']]))->assertOk();
        $this->assertNull($unit->fresh()->draft);
    }

    public function test_a_missing_stamp_field_is_refused(): void
    {
        $unit = $this->ready();
        $data = $this->form($unit);
        unset($data['draft_saved_at']);

        $this->actingAs($this->team)->put('/admin/teaching/units/'.$unit->id, $data)->assertSessionHasErrors('draft_saved_at');
        $this->assertNull($unit->fresh()->draft);
    }

    public function test_invalid_utf8_is_refused(): void
    {
        $unit = $this->ready();

        foreach (['title', 'outcomes', 'activity'] as $field) {
            $this->save($unit, [$field => "bad \xB1\x31 text"])->assertSessionHasErrors([$field => 'Use plain text.']);
        }
        $this->assertNull($unit->fresh()->draft);
        $this->assertSame(0, TeachingLog::count());
    }

    /** @return array<string, array{string}> */
    public static function withheldTitles(): array
    {
        return [
            'first' => ['Being an Esports Fan Across Borders'],
            'second' => ['Equality Work in Esports'],
            'full title with subtitle' => ['Being an Esports Fan Across Borders: An IPA Exploration of Transnational LCK Fandom'],
            'other case' => ['equality WORK in e-sports'],
        ];
    }

    #[DataProvider('withheldTitles')]
    public function test_a_withheld_title_is_refused_on_save(string $title): void
    {
        $unit = $this->ready();

        $this->save($unit, ['title' => $title])->assertSessionHasErrors(['title' => WithheldTalks::MESSAGE]);

        $this->assertNull($unit->fresh()->draft);
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_a_withheld_stored_title_shows_only_the_message_and_cannot_be_saved(): void
    {
        $id = DB::table('teaching_units')->insertGetId([
            'slug' => 'raw-row', 'title' => 'Equality Work in Esports', 'speaker_line' => 'X (example)', 'topic' => 'T', 'level' => 'Master',
            'prerequisites' => 'None', 'status' => 'draft', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($this->team)->get('/admin/teaching/units/'.$id)->assertOk()->assertSee(e(WithheldTalks::MESSAGE), false)
            ->assertDontSee('Save the draft')->assertDontSee('Equality Work in Esports');
        $this->actingAs($this->team)->get('/admin/teaching/units/'.$id.'/preview')->assertOk()->assertSee(e(WithheldTalks::MESSAGE), false)
            ->assertDontSee('Equality Work in Esports');

        $this->actingAs($this->team)->from('/admin/teaching/units/'.$id)->put('/admin/teaching/units/'.$id, $this->form(TeachingUnit::findOrFail($id), ['draft_saved_at' => '']))
            ->assertSessionHasErrors(['title' => WithheldTalks::MESSAGE]);
        $this->assertNull(DB::table('teaching_units')->where('id', $id)->value('draft'));
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_a_save_over_a_newer_draft_is_refused(): void
    {
        $unit = $this->ready();
        $this->save($unit, ['title' => 'First person title']);
        $first = $unit->fresh();
        $stale = (string) $first->draft_saved_at->getTimestamp();
        $logs = TeachingLog::count();

        // Another person saves, the first form is now old.
        $this->save($unit, ['title' => 'Second person title', 'draft_saved_at' => $stale])->assertSessionHasNoErrors();
        $response = $this->save($unit, ['title' => 'Third person text to keep', 'draft_saved_at' => $stale]);

        $response->assertSessionHasErrors(['draft_saved_at' => 'Someone else saved this draft in the meantime. Reload the page.']);
        $this->assertSame('Second person title', $unit->fresh()->draft['title']);
        $this->assertSame($logs + 1, TeachingLog::count());

        // The refused text stays on the page so that it can be copied, and the notice shows the message.
        $this->actingAs($this->team)->followingRedirects()->from('/admin/teaching/units/'.$unit->id)
            ->put('/admin/teaching/units/'.$unit->id, $this->form($unit, ['title' => 'Third person text to keep', 'draft_saved_at' => $stale]))
            ->assertSee('Not saved.')->assertSee('Someone else saved this draft in the meantime. Reload the page.')->assertSee('Third person text to keep');
    }

    public function test_a_save_from_a_form_without_a_draft_is_refused_after_someone_saved(): void
    {
        $unit = $this->ready();
        $this->save($unit, ['title' => 'Someone was faster']);

        $this->save($unit, ['title' => 'Too late', 'draft_saved_at' => ''])->assertSessionHasErrors('draft_saved_at');

        $this->assertSame('Someone was faster', $unit->fresh()->draft['title']);
    }

    public function test_two_saves_in_the_same_second_still_conflict(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 13:00:00'));
        try {
            $unit = $this->ready();
            $this->save($unit, ['title' => 'First save']);
            $formStamp = (string) $unit->fresh()->draft_saved_at->getTimestamp();

            $this->save($unit, ['title' => 'Second save', 'draft_saved_at' => $formStamp])->assertSessionHasNoErrors();
            $this->assertGreaterThan((int) $formStamp, $unit->fresh()->draft_saved_at->getTimestamp());

            $this->save($unit, ['title' => 'Stale save', 'draft_saved_at' => $formStamp])->assertSessionHasErrors('draft_saved_at');
            $this->assertSame('Second save', $unit->fresh()->draft['title']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_the_stale_stamp_survives_a_refused_save(): void
    {
        $unit = $this->ready();
        $this->save($unit);
        $stale = (string) $unit->fresh()->draft_saved_at->getTimestamp();
        $this->save($unit, ['title' => 'Newer', 'draft_saved_at' => $stale]);

        // A refused form is shown again with the old stamp, so pressing Save once more is refused too.
        $this->actingAs($this->team)->from('/admin/teaching/units/'.$unit->id)
            ->put('/admin/teaching/units/'.$unit->id, $this->form($unit, ['title' => 'Mine', 'draft_saved_at' => $stale]))->assertSessionHasErrors('draft_saved_at');
        $page = $this->actingAs($this->team)->withSession(['_old_input' => ['draft_saved_at' => $stale, 'title' => 'Mine']])->get('/admin/teaching/units/'.$unit->id);
        $page->assertSee('name="draft_saved_at" value="'.$stale.'"', false);
        $this->save($unit, ['title' => 'Mine again', 'draft_saved_at' => $stale])->assertSessionHasErrors('draft_saved_at');
        $this->assertSame('Newer', $unit->fresh()->draft['title']);
    }

    public function test_the_preview_shows_the_draft_and_the_banner(): void
    {
        $unit = $this->ready();
        $this->save($unit);

        $this->actingAs($this->team)->get('/admin/teaching/units/'.$unit->id.'/preview')->assertOk()
            ->assertSee('Preview: what teachers will see after publishing')->assertSee('Back to the editor')
            ->assertSee('A new draft title')->assertSee('Draft outcome two')->assertSee('Students will be able to')
            ->assertSee('Before the lecture')->assertSee('In the seminar')->assertSee('Draft activity')->assertSee('Version 1.3')
            ->assertSee('Draft start')->assertDontSee('First published outcome');
    }

    public function test_the_preview_without_a_draft_shows_the_published_values(): void
    {
        $unit = $this->ready();

        $this->actingAs($this->team)->get('/admin/teaching/units/'.$unit->id.'/preview')->assertOk()
            ->assertSee('A published invented lecture')->assertSee('First published outcome')->assertSee('Version 1.3')
            ->assertDontSee('In the seminar');
    }

    public function test_the_preview_writes_nothing(): void
    {
        $unit = $this->ready();
        $before = $unit->fresh()->getAttributes();

        $this->actingAs($this->team)->get('/admin/teaching/units/'.$unit->id.'/preview')->assertOk();

        $this->assertSame($before, $unit->fresh()->getAttributes());
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_the_preview_escapes_text(): void
    {
        $unit = $this->ready();
        $this->save($unit, ['title' => '<b>bold</b> title', 'outcomes' => '<script>alert(1)</script>']);

        $this->actingAs($this->team)->get('/admin/teaching/units/'.$unit->id.'/preview')
            ->assertDontSee('<script>alert(1)</script>', false)->assertDontSee('<b>bold</b>', false)->assertSee('&lt;script&gt;', false);
    }

    public function test_times_are_shown_in_oslo_time_with_the_zone_named(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 13:03:00', 'UTC'));
        try {
            $unit = $this->ready();
            $this->save($unit);

            $this->actingAs($this->team)->get('/admin/teaching/units/'.$unit->id)->assertSee('saved 8 December 2026, 14:03 (Oslo time)');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_the_topics_of_all_units_are_offered(): void
    {
        TeachingUnit::factory()->create(['topic' => 'Topic Alpha invented']);
        $unit = TeachingUnit::factory()->create(['topic' => 'Topic Beta invented']);

        $this->actingAs($this->team)->get('/admin/teaching/units/'.$unit->id)
            ->assertSee('<option value="Topic Alpha invented">', false)->assertSee('<option value="Topic Beta invented">', false);
    }
}
