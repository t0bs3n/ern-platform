<?php

namespace Tests\Feature\Teaching;

use App\Models\Publication;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use App\Models\User;
use App\Teaching\WithheldTalkException;
use App\Teaching\WithheldTalks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Unit\Teaching\WithheldTalksTest;

/** R3-01: teaching units, the readings, the slug and the two withheld talks. */
class TeachingUnitDataTest extends TestCase
{
    use RefreshDatabase;

    private function unit(array $attributes = [], array $forced = []): TeachingUnit
    {
        return TeachingUnit::createWithUniqueSlug($attributes + [
            'title' => 'An invented lecture', 'speaker_line' => 'A. Speaker, Example University (example)',
            'topic' => 'Research methods', 'level' => 'Master',
        ], $forced);
    }

    /** A row written past the model, as a raw query or an old backup would. */
    private function rawRow(string $title, array $values = []): int
    {
        return DB::table('teaching_units')->insertGetId($values + [
            'slug' => 'raw-'.bin2hex(random_bytes(4)), 'title' => $title, 'speaker_line' => 'X (example)',
            'topic' => 'T', 'level' => 'Master', 'prerequisites' => 'None', 'status' => 'ready',
            'permission_recording' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_the_three_tables_have_every_column_of_the_data_model(): void
    {
        $this->assertEqualsCanonicalizing([
            'id', 'slug', 'title', 'speaker_line', 'topic', 'level', 'prerequisites', 'brief_start', 'brief_purpose',
            'brief_conclusion', 'outcomes', 'questions_before', 'questions_seminar', 'activity', 'recording_provider',
            'recording_id', 'recording_minutes', 'chapters', 'recorded_on', 'recorded_where', 'transcript',
            'transcript_checked', 'slides_path', 'slides_ext', 'permission_recording', 'permission_slides_share',
            'permission_slides_adapt', 'permissions_at', 'permissions_text_version', 'permission_withdrawn_at',
            'permissions_source', 'status', 'version_minor', 'published_at', 'draft', 'draft_saved_at',
            'draft_saved_by', 'created_at', 'updated_at', 'lecture_proposal_id', 'conference_abstract_id',
        ], Schema::getColumnListing('teaching_units'));
        $this->assertEqualsCanonicalizing(['teaching_unit_id', 'publication_id', 'position'], Schema::getColumnListing('teaching_unit_publication'));
        $this->assertEqualsCanonicalizing(
            ['id', 'actor_id', 'action', 'lecture_proposal_id', 'teaching_unit_id', 'detail', 'created_at'],
            Schema::getColumnListing('teaching_log'),
        );
    }

    public function test_lecture_proposal_id_is_there_nullable_with_its_foreign_key(): void
    {
        // R3-14 added the column with its foreign key, once lecture_proposals existed.
        $this->assertTrue(Schema::hasColumn('teaching_units', 'lecture_proposal_id'));
        $column = collect(Schema::getColumns('teaching_units'))->firstWhere('name', 'lecture_proposal_id');
        $this->assertTrue($column['nullable']);
        $foreign = collect(Schema::getForeignKeys('teaching_units'))->first(fn ($key) => $key['columns'] === ['lecture_proposal_id']);
        $this->assertNotNull($foreign);
        $this->assertSame('lecture_proposals', $foreign['foreign_table']);
    }

    public function test_the_constants_are_the_decided_ones(): void
    {
        $this->assertSame(['Bachelor', 'Master', 'Bachelor and Master', 'Doctoral'], TeachingUnit::LEVELS);
        $this->assertSame(['draft', 'recording', 'ready'], TeachingUnit::STATUSES);
        $this->assertSame(['guide', 'propose', 'my-lectures', 'series'], TeachingUnit::RESERVED_SLUGS);
    }

    public function test_a_new_unit_is_a_draft_without_permissions(): void
    {
        $unit = $this->unit()->fresh();
        $this->assertSame('draft', $unit->status);
        $this->assertFalse($unit->permission_recording);
        $this->assertSame('None', $unit->prerequisites);
    }

    public function test_a_slug_is_made_from_the_title(): void
    {
        $this->assertSame('an-invented-lecture', $this->unit()->slug);
        $this->assertSame('cafe-und-ubung', $this->unit(['title' => 'Caf'."\u{00E9}".' und '."\u{00DC}".'bung'])->slug);
    }

    public function test_a_slug_clash_gets_2_then_3(): void
    {
        $this->assertSame('an-invented-lecture', $this->unit()->slug);
        $this->assertSame('an-invented-lecture-2', $this->unit()->slug);
        $this->assertSame('an-invented-lecture-3', $this->unit()->slug);
    }

    public function test_a_long_title_gives_a_slug_of_at_most_80_characters_without_a_trailing_dash(): void
    {
        $slug = $this->unit(['title' => str_repeat('word ', 40)])->slug;
        $this->assertLessThanOrEqual(80, strlen($slug));
        $this->assertStringEndsNotWith('-', $slug);

        $slug = $this->unit(['title' => str_repeat('a', 79).' b'])->slug;
        $this->assertSame(str_repeat('a', 79), $slug);
    }

    public function test_reserved_slugs_are_never_given(): void
    {
        foreach (['Guide' => 'guide-2', 'Propose' => 'propose-2', 'My lectures' => 'my-lectures-2', 'Series' => 'series-2'] as $title => $slug) {
            $this->assertSame($slug, $this->unit(['title' => $title])->slug);
        }
    }

    public function test_a_title_without_latin_letters_gets_the_slug_unit(): void
    {
        $this->assertSame('unit', $this->unit(['title' => '!!!'])->slug);
        $this->assertSame('unit-2', $this->unit(['title' => '???'])->slug);
    }

    public function test_the_slug_never_changes_when_the_title_changes(): void
    {
        $unit = $this->unit();
        $unit->update(['title' => 'A completely different title']);
        $this->assertSame('an-invented-lecture', $unit->fresh()->slug);
    }

    public function test_changing_the_slug_by_hand_is_refused(): void
    {
        $unit = $this->unit();
        $this->expectException(LogicException::class);
        $unit->forceFill(['slug' => 'something-else'])->save();
    }

    /** @return array<string, array{string}> */
    public static function withheldTitles(): array
    {
        return WithheldTalksTest::withheldTitles();
    }

    #[DataProvider('withheldTitles')]
    public function test_a_withheld_title_is_refused_on_create(string $title): void
    {
        try {
            $this->unit(['title' => $title]);
            $this->fail('Saved a withheld title.');
        } catch (WithheldTalkException $e) {
            $this->assertSame(WithheldTalks::MESSAGE, $e->getMessage());
        }
        $this->assertSame(0, TeachingUnit::count());
    }

    #[DataProvider('withheldTitles')]
    public function test_a_withheld_title_is_refused_on_update(string $title): void
    {
        $unit = $this->unit();
        try {
            $unit->update(['title' => $title]);
            $this->fail('Saved a withheld title.');
        } catch (WithheldTalkException) {
            $this->assertSame('An invented lecture', $unit->fresh()->title);
        }
    }

    #[DataProvider('withheldTitles')]
    public function test_a_withheld_title_inside_the_draft_is_refused(string $title): void
    {
        try {
            $this->unit([], ['draft' => ['title' => $title]]);
            $this->fail('Created a unit with a withheld draft title.');
        } catch (WithheldTalkException) {
            $this->assertSame(0, TeachingUnit::count());
        }

        $unit = $this->unit();
        try {
            $unit->forceFill(['draft' => ['title' => $title]])->save();
            $this->fail('Saved a withheld draft title.');
        } catch (WithheldTalkException) {
            $this->assertNull($unit->fresh()->draft);
        }
    }

    public function test_a_refused_save_leaves_no_row_and_no_change(): void
    {
        $unit = $this->unit(['topic' => 'Before']);
        try {
            $unit->update(['title' => 'Equality Work in Esports', 'topic' => 'After']);
        } catch (WithheldTalkException) {
        }
        $this->assertSame('Before', $unit->fresh()->topic);
        $this->assertSame(1, TeachingUnit::count());
    }

    public function test_a_draft_without_a_title_or_with_a_non_text_title_is_saved(): void
    {
        $unit = $this->unit([], ['draft' => ['topic' => 'Only a topic']]);
        $this->assertSame('Only a topic', $unit->fresh()->draft['topic']);
        $unit->forceFill(['draft' => ['title' => ['Equality Work in Esports']]])->save();
        $unit->forceFill(['draft' => ['title' => 42]])->save();
        $this->assertSame(1, TeachingUnit::count());
    }

    public function test_public_includes_recording_and_ready_units_with_recording_permission(): void
    {
        $a = $this->unit(['title' => 'One'], ['status' => 'recording', 'permission_recording' => true]);
        $b = $this->unit(['title' => 'Two'], ['status' => 'ready', 'permission_recording' => true]);
        $this->assertEqualsCanonicalizing([$a->id, $b->id], TeachingUnit::public()->pluck('id')->all());
    }

    public function test_public_leaves_out_drafts(): void
    {
        $this->unit([], ['status' => 'draft', 'permission_recording' => true]);
        $this->assertSame(0, TeachingUnit::public()->count());
    }

    public function test_public_leaves_out_units_without_recording_permission(): void
    {
        $this->unit([], ['status' => 'ready', 'permission_recording' => false]);
        $this->assertSame(0, TeachingUnit::public()->count());
    }

    public function test_public_leaves_out_a_withheld_row_inserted_with_a_raw_query(): void
    {
        $good = $this->unit(['title' => 'A fine lecture'], ['status' => 'ready', 'permission_recording' => true]);
        foreach (WithheldTalks::TITLES as $title) {
            $this->rawRow($title.': a subtitle');
        }
        $this->assertSame(3, TeachingUnit::count());
        $this->assertSame([$good->id], TeachingUnit::public()->pluck('id')->all());
    }

    public function test_is_public_agrees_with_the_scope(): void
    {
        $cases = [
            $this->unit(['title' => 'One'], ['status' => 'recording', 'permission_recording' => true]),
            $this->unit(['title' => 'Two'], ['status' => 'draft', 'permission_recording' => true]),
            $this->unit(['title' => 'Three'], ['status' => 'ready', 'permission_recording' => false]),
            TeachingUnit::find($this->rawRow('Equality Work in Esports')),
        ];
        $public = TeachingUnit::public()->pluck('id')->all();
        foreach ($cases as $unit) {
            $this->assertSame(in_array($unit->id, $public, true), $unit->isPublic(), $unit->title);
        }
        $this->assertTrue($cases[0]->isPublic());
        $this->assertFalse($cases[3]->isPublic());
    }

    public function test_a_withheld_row_can_still_be_deleted(): void
    {
        $id = $this->rawRow('Being an Esports Fan Across Borders');
        TeachingUnit::findOrFail($id)->delete();
        $this->assertSame(0, TeachingUnit::count());
    }

    public function test_readings_keep_their_order(): void
    {
        $unit = $this->unit();
        [$a, $b, $c] = Publication::factory()->count(3)->create();
        $unit->publications()->attach($c->id, ['position' => 1]);
        $unit->publications()->attach($a->id, ['position' => 2]);
        $unit->publications()->attach($b->id, ['position' => 3]);
        $this->assertSame([$c->id, $a->id, $b->id], $unit->publications()->pluck('publications.id')->all());
    }

    public function test_deleting_a_publication_removes_its_pivot_row(): void
    {
        $unit = $this->unit();
        $publication = Publication::factory()->create();
        $unit->publications()->attach($publication->id, ['position' => 1]);
        $publication->delete();
        $this->assertSame(0, DB::table('teaching_unit_publication')->count());
        $this->assertSame(1, TeachingUnit::count());
    }

    public function test_deleting_a_unit_removes_its_pivot_rows_and_keeps_the_publication(): void
    {
        $unit = $this->unit();
        $publication = Publication::factory()->create();
        $unit->publications()->attach($publication->id, ['position' => 1]);
        $unit->delete();
        $this->assertSame(0, DB::table('teaching_unit_publication')->count());
        $this->assertSame(1, Publication::count());
    }

    public function test_deleting_a_user_empties_draft_saved_by_and_log_actor(): void
    {
        $user = User::factory()->create();
        $unit = $this->unit([], ['draft_saved_by' => $user->id]);
        TeachingLog::write(TeachingLog::DRAFT_SAVED, $user->id, $unit->id);
        $this->assertSame($user->id, $unit->draftSavedBy->id);

        $user->delete();

        $this->assertNull($unit->fresh()->draft_saved_by);
        $this->assertNull(TeachingLog::first()->actor_id);
    }

    public function test_the_line_accessors_split_the_text_fields(): void
    {
        $unit = $this->unit(['outcomes' => "One\r\n\r\n Two ", 'questions_before' => 'Q1', 'questions_seminar' => null]);
        $this->assertSame(['One', 'Two'], $unit->outcomeLines());
        $this->assertSame(['Q1'], $unit->questionsBeforeLines());
        $this->assertSame([], $unit->questionsSeminarLines());
    }

    public function test_application_code_never_writes_units_past_the_model(): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS));
        $checked = 0;
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            if (! str_contains($code, 'TeachingUnit') && ! str_contains($code, 'teaching_units')) {
                continue;
            }
            $checked++;
            foreach (['saveQuietly', 'updateQuietly', 'withoutEvents'] as $word) {
                $this->assertStringNotContainsString($word, $code, $file->getPathname());
            }
            $this->assertDoesNotMatchRegularExpression('/DB::table\(\s*[\'"]teaching_units[\'"]\s*\)[^;]*->(insert|update|upsert)/s', $code, $file->getPathname());
            $this->assertDoesNotMatchRegularExpression('/TeachingUnit::(insert|upsert|insertOrIgnore|insertGetId|insertUsing)\b/', $code, $file->getPathname());
            $this->assertDoesNotMatchRegularExpression('/TeachingUnit::[^;]*->(update|upsert|insert|insertOrIgnore|increment|decrement)\(/s', $code, $file->getPathname());
        }
        $this->assertGreaterThan(0, $checked);
    }

    public function test_the_factory_makes_invented_units(): void
    {
        $unit = TeachingUnit::factory()->create();
        $this->assertFalse(WithheldTalks::isWithheld($unit->title));
        $this->assertStringEndsWith('(example)', $unit->speaker_line);
        $this->assertContains($unit->level, TeachingUnit::LEVELS);
    }
}
