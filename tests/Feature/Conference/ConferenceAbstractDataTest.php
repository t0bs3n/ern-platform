<?php

namespace Tests\Feature\Conference;

use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Teaching\WithheldTalkException;
use App\Teaching\WithheldTalks;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Unit\Teaching\WithheldTalksTest;

/** R4-03: the abstracts table, the model rules and the two withheld talks. All data is invented. */
class ConferenceAbstractDataTest extends TestCase
{
    use RefreshDatabase;

    /** One value per guarded field, each of which counts as "set". */
    private const GUARDED_VALUES = [
        'recording_provider' => 'youtube',
        'recording_id' => 'abcdefghijk',
        'transcript' => '0:00 An invented line.',
        'recording_agreed' => true,
        'recording_soon' => true,
        'recording_agreed_source' => 'writing',
        'recording_agreed_on' => '2026-01-01',
    ];

    private function conference(string $state = 'past'): Conference
    {
        return match ($state) {
            'draft' => Conference::factory()->draft()->create(),
            'upcoming' => Conference::factory()->upcoming()->create(),
            default => Conference::factory()->create(),
        };
    }

    /** @param  array<string, mixed>  $attributes */
    private function abstract(Conference $conference, array $attributes = [], string $status = 'published'): ConferenceAbstract
    {
        $abstract = new ConferenceAbstract($attributes + ['title' => 'An invented abstract', 'byline' => 'A. Writer (example)', 'format' => 'talk']);
        $abstract->forceFill(['status' => $status]);
        $abstract->conference()->associate($conference);
        $abstract->save();

        return $abstract;
    }

    /** A row written past the model, as a raw query or an old backup would. */
    private function rawRow(int $conferenceId, string $title, array $values = []): int
    {
        return DB::table('conference_abstracts')->insertGetId($values + [
            'conference_id' => $conferenceId, 'title' => $title, 'byline' => 'X (example)', 'authors' => '[]',
            'sections' => '[]', 'keywords' => '[]', 'references' => '[]', 'format' => 'talk', 'status' => 'published',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    private function allGuardedRaw(): array
    {
        return [
            'recording_provider' => 'youtube', 'recording_id' => 'abcdefghijk', 'recording_minutes' => 20, 'recording_soon' => true,
            'transcript' => "0:00 An invented line.\n0:20 Another.", 'recording_agreed' => true,
            'recording_agreed_source' => 'writing', 'recording_agreed_on' => '2026-01-01',
        ];
    }

    /** @return array<string, array{string}> */
    public static function withheldTitles(): array
    {
        return WithheldTalksTest::withheldTitles();
    }

    /** @return array<string, array{string}> */
    public static function allowedTitles(): array
    {
        return WithheldTalksTest::allowedTitles();
    }

    public function test_the_table_has_every_column_of_the_data_model(): void
    {
        $this->assertEqualsCanonicalizing([
            'id', 'conference_id', 'ref', 'position', 'title', 'byline', 'authors', 'sections', 'keywords', 'references',
            'format', 'book_page', 'status', 'recording_provider', 'recording_id', 'recording_minutes', 'recording_soon',
            'transcript', 'transcript_checked', 'recording_agreed', 'recording_agreed_source', 'recording_agreed_on',
            'literature_id', 'method', 'people_by_hand', 'created_at', 'updated_at',
        ], Schema::getColumnListing('conference_abstracts'));
    }

    public function test_the_table_has_no_email_review_or_user_column(): void
    {
        foreach (Schema::getColumnListing('conference_abstracts') as $column) {
            $this->assertDoesNotMatchRegularExpression('/mail|review|score|decision|user|reviewer/i', $column);
        }
    }

    public function test_the_constants_are_the_decided_ones(): void
    {
        $this->assertSame(['draft', 'published', 'hidden'], ConferenceAbstract::STATUSES);
        $this->assertSame(
            ['talk' => 'Presentation', 'online' => 'Pre-recorded talk', 'panel' => 'Panel', 'poster' => 'Poster', 'workshop' => 'Workshop'],
            ConferenceAbstract::FORMATS,
        );
        $this->assertSame(['registration' => 'At registration', 'writing' => 'In writing'], ConferenceAbstract::AGREEMENT_SOURCES);
        $this->assertSame(400, ConferenceAbstract::TITLE_MAX);
        $this->assertSame(1000, ConferenceAbstract::BYLINE_MAX);
        $this->assertEqualsCanonicalizing(array_keys(self::GUARDED_VALUES), ConferenceAbstract::RECORDING_FIELDS);
        $this->assertSame('This talk must never show a recording or a transcript: its presenters asked not to be uploaded.', WithheldTalks::RECORDING_MESSAGE);
    }

    public function test_a_new_abstract_is_a_draft_with_empty_lists_and_nothing_recorded(): void
    {
        $abstract = new ConferenceAbstract(['title' => 'An invented abstract', 'byline' => 'A (example)', 'format' => 'talk']);
        $abstract->conference()->associate($this->conference());
        $abstract->save();
        $abstract = $abstract->fresh();

        $this->assertSame('draft', $abstract->status);
        foreach (['authors', 'sections', 'keywords', 'references'] as $list) {
            $this->assertSame([], $abstract->{$list}, $list);
        }
        $this->assertSame(0, $abstract->position);
        foreach (['recording_provider', 'recording_id', 'recording_minutes', 'transcript', 'recording_agreed_source', 'recording_agreed_on', 'book_page', 'ref'] as $field) {
            $this->assertNull($abstract->{$field}, $field);
        }
        foreach (['recording_soon', 'transcript_checked', 'recording_agreed'] as $field) {
            $this->assertFalse($abstract->{$field}, $field);
        }
    }

    public function test_the_lists_round_trip_as_lists(): void
    {
        $sections = [['heading' => 'Intro', 'text' => "One\n\nTwo"], ['heading' => '', 'text' => 'Three']];
        $abstract = $this->abstract($this->conference(), [
            'authors' => ['A One', 'B Two'], 'sections' => $sections, 'keywords' => ['x', 'y'],
            'references' => ['A line (2020). https://doi.org/10.9999/x'],
        ])->fresh();

        $this->assertSame(['A One', 'B Two'], $abstract->authors);
        $this->assertSame($sections, $abstract->sections);
        $this->assertSame(['x', 'y'], $abstract->keywords);
        $this->assertSame(['A line (2020). https://doi.org/10.9999/x'], $abstract->references);
    }

    public function test_ref_is_unique_per_conference_repeats_across_conferences_and_may_be_empty_many_times(): void
    {
        $one = $this->conference();
        $two = $this->conference();

        $this->abstract($one, ['ref' => 'A-01']);
        $this->abstract($two, ['ref' => 'A-01']);
        $this->abstract($one);
        $this->abstract($one);
        $this->assertSame(4, ConferenceAbstract::count());

        $this->expectException(UniqueConstraintViolationException::class);
        $this->abstract($one, ['ref' => 'A-01']);
    }

    public function test_deleting_a_conference_row_deletes_its_abstracts(): void
    {
        $conference = $this->conference();
        $other = $this->conference();
        $this->abstract($conference);
        $this->abstract($other);

        $conference->delete();

        $this->assertSame(1, ConferenceAbstract::count());
        $this->assertSame($other->id, ConferenceAbstract::first()->conference_id);
    }

    #[DataProvider('withheldTitles')]
    public function test_a_withheld_title_with_any_recording_field_is_refused_on_create(string $title): void
    {
        $conference = $this->conference();

        foreach (self::GUARDED_VALUES as $field => $value) {
            $abstract = new ConferenceAbstract(['title' => $title, 'byline' => 'A (example)', 'format' => 'talk']);
            $abstract->forceFill([$field => $value]);
            $abstract->conference()->associate($conference);
            try {
                $abstract->save();
                $this->fail('Saved a withheld title with '.$field);
            } catch (WithheldTalkException) {
                $this->assertSame(0, ConferenceAbstract::count(), $field);
            }
        }
    }

    #[DataProvider('withheldTitles')]
    public function test_a_withheld_title_with_any_recording_field_is_refused_on_update(string $title): void
    {
        $abstract = $this->abstract($this->conference(), ['title' => $title]);

        foreach (self::GUARDED_VALUES as $field => $value) {
            $abstract->forceFill([$field => $value]);
            try {
                $abstract->save();
                $this->fail('Saved a withheld title with '.$field);
            } catch (WithheldTalkException) {
                $stored = DB::table('conference_abstracts')->where('id', $abstract->id)->first();
                $this->assertEmpty($stored->{$field}, $field);
            }
            $abstract = $abstract->fresh();
        }
    }

    #[DataProvider('withheldTitles')]
    public function test_renaming_a_recorded_abstract_to_a_withheld_title_is_refused(string $title): void
    {
        $abstract = $this->abstract($this->conference(), ['title' => 'A neutral invented title']);
        $abstract->forceFill(self::GUARDED_VALUES)->save();

        try {
            $abstract->update(['title' => $title]);
            $this->fail('Renamed a recorded abstract to a withheld title.');
        } catch (WithheldTalkException) {
            $this->assertSame('A neutral invented title', $abstract->fresh()->title);
        }
    }

    public function test_the_refusal_carries_the_recording_message(): void
    {
        $abstract = $this->abstract($this->conference(), ['title' => WithheldTalks::TITLES[0]]);

        try {
            $abstract->forceFill(['recording_soon' => true])->save();
            $this->fail('Saved.');
        } catch (WithheldTalkException $e) {
            $this->assertSame(WithheldTalks::RECORDING_MESSAGE, $e->getMessage());
        }
    }

    #[DataProvider('withheldTitles')]
    public function test_a_withheld_title_without_recording_fields_is_saved_and_published(string $title): void
    {
        $abstract = $this->abstract($this->conference(), ['title' => $title]);
        $abstract->forceFill(['recording_agreed' => false, 'recording_soon' => false, 'recording_provider' => '  ', 'transcript' => ''])->save();

        $this->assertSame(1, ConferenceAbstract::public()->count());
        $this->assertTrue($abstract->fresh()->isPublic());
    }

    public function test_clearing_the_fields_of_a_withheld_raw_row_is_allowed(): void
    {
        $id = $this->rawRow($this->conference()->id, WithheldTalks::TITLES[1], $this->allGuardedRaw());
        $abstract = ConferenceAbstract::findOrFail($id);

        $abstract->forceFill([
            'recording_provider' => null, 'recording_id' => null, 'transcript' => null, 'recording_agreed' => false,
            'recording_soon' => false, 'recording_agreed_source' => null, 'recording_agreed_on' => null,
        ])->save();

        $stored = $abstract->fresh();
        $this->assertNull($stored->recording_id);
        $this->assertFalse($stored->recording_agreed);
    }

    #[DataProvider('allowedTitles')]
    public function test_similar_allowed_titles_may_have_a_recording(string $title): void
    {
        $abstract = $this->abstract($this->conference(), ['title' => $title]);
        $abstract->forceFill(self::GUARDED_VALUES)->save();

        $this->assertSame('abcdefghijk', $abstract->fresh()->recording_id);
    }

    public function test_public_includes_published_abstracts_of_upcoming_and_past_conferences(): void
    {
        $past = $this->abstract($this->conference('past'));
        $upcoming = $this->abstract($this->conference('upcoming'));

        $this->assertEqualsCanonicalizing([$past->id, $upcoming->id], ConferenceAbstract::public()->pluck('id')->all());
    }

    public function test_public_leaves_out_drafts_and_hidden_abstracts(): void
    {
        $conference = $this->conference();
        $this->abstract($conference, [], 'draft');
        $this->abstract($conference, [], 'hidden');
        $shown = $this->abstract($conference);

        $this->assertSame([$shown->id], ConferenceAbstract::public()->pluck('id')->all());
    }

    public function test_public_leaves_out_abstracts_of_a_draft_conference(): void
    {
        $this->abstract($this->conference('draft'));
        $this->abstract($this->conference('past'), [], 'draft');

        $this->assertSame(0, ConferenceAbstract::public()->count());

        // An unknown conference status is not public either.
        $odd = Conference::factory()->create(['status' => 'something-else']);
        $this->abstract($odd);
        $this->assertSame(0, ConferenceAbstract::public()->count());
    }

    public function test_public_keeps_the_abstract_of_a_withheld_talk(): void
    {
        $conference = $this->conference();
        foreach (WithheldTalks::TITLES as $title) {
            $this->abstract($conference, ['title' => $title]);
        }

        $this->assertSame(2, ConferenceAbstract::public()->count());
    }

    public function test_is_public_agrees_with_the_scope(): void
    {
        $rows = [
            $this->abstract($this->conference('past')),
            $this->abstract($this->conference('upcoming')),
            $this->abstract($this->conference('draft')),
            $this->abstract($this->conference('past'), [], 'draft'),
            $this->abstract($this->conference('past'), [], 'hidden'),
            $this->abstract(Conference::factory()->create(['status' => 'odd'])),
        ];
        $public = ConferenceAbstract::public()->pluck('id')->all();

        foreach ($rows as $row) {
            $this->assertSame(in_array($row->id, $public, true), $row->fresh()->isPublic(), 'row '.$row->id);
        }
    }

    public function test_shows_recording_needs_a_valid_stored_id_and_the_agreement(): void
    {
        $make = fn (array $values) => (new ConferenceAbstract(['title' => 'An invented abstract']))->forceFill($values);
        $good = ['recording_provider' => 'youtube', 'recording_id' => 'abcdefghijk', 'recording_agreed' => true];

        $this->assertTrue($make($good)->showsRecording());
        $this->assertSame('abcdefghijk', $make($good)->recording()?->id);
        $this->assertTrue($make(['recording_provider' => 'twitch', 'recording_id' => '123456789'] + $good)->showsRecording());

        $this->assertFalse($make(['recording_agreed' => false] + $good)->showsRecording());
        $this->assertNull($make(['recording_agreed' => false] + $good)->recording());
        $this->assertFalse($make(['recording_id' => 'short'] + $good)->showsRecording());
        $this->assertFalse($make(['recording_id' => 'abcdefghijk!'] + $good)->showsRecording());
        $this->assertFalse($make(['recording_provider' => 'vimeo'] + $good)->showsRecording());
        $this->assertFalse($make(['recording_provider' => null] + $good)->showsRecording());
        $this->assertFalse($make(['recording_id' => null] + $good)->showsRecording());
        $this->assertFalse($make(['recording_provider' => 'twitch', 'recording_id' => 'abcdefghijk'] + $good)->showsRecording());
    }

    public function test_shows_transcript_needs_the_recording_and_a_transcript(): void
    {
        $make = fn (array $values) => (new ConferenceAbstract(['title' => 'An invented abstract']))->forceFill($values);
        $good = ['recording_provider' => 'youtube', 'recording_id' => 'abcdefghijk', 'recording_agreed' => true, 'transcript' => '0:00 Line'];

        $this->assertTrue($make($good)->showsTranscript());
        $this->assertFalse($make(['transcript' => null] + $good)->showsTranscript());
        $this->assertFalse($make(['transcript' => ''] + $good)->showsTranscript());
        $this->assertFalse($make(['recording_agreed' => false] + $good)->showsTranscript());
        $this->assertFalse($make(['recording_id' => null] + $good)->showsTranscript());
    }

    public function test_shows_recording_soon_needs_the_agreement_and_no_recording(): void
    {
        $make = fn (array $values) => (new ConferenceAbstract(['title' => 'An invented abstract']))->forceFill($values);

        $this->assertTrue($make(['recording_soon' => true, 'recording_agreed' => true])->showsRecordingSoon());
        $this->assertFalse($make(['recording_soon' => true, 'recording_agreed' => false])->showsRecordingSoon());
        $this->assertFalse($make(['recording_soon' => false, 'recording_agreed' => true])->showsRecordingSoon());
        // Once the recording shows, "in preparation" is gone.
        $this->assertFalse($make(['recording_soon' => true, 'recording_agreed' => true, 'recording_provider' => 'youtube', 'recording_id' => 'abcdefghijk'])->showsRecordingSoon());
    }

    public function test_a_withheld_row_written_with_a_raw_query_shows_no_recording_transcript_or_preparation(): void
    {
        $conference = $this->conference();
        $titles = [...WithheldTalks::TITLES, 'Equality Work in Esports: A Study of Something', 'BEING AN ESPORTS FAN ACROSS BORDERS - a subtitle'];

        foreach ($titles as $title) {
            $full = ConferenceAbstract::findOrFail($this->rawRow($conference->id, $title, $this->allGuardedRaw()));
            $soon = ConferenceAbstract::findOrFail($this->rawRow($conference->id, $title, ['recording_soon' => true, 'recording_agreed' => true]));

            $this->assertFalse($full->showsRecording(), $title);
            $this->assertNull($full->recording(), $title);
            $this->assertFalse($full->showsTranscript(), $title);
            $this->assertFalse($full->showsRecordingSoon(), $title);
            $this->assertFalse($soon->showsRecordingSoon(), $title);
            // The abstract itself stays public.
            $this->assertTrue($full->isPublic(), $title);
        }

        // The control rows with a neutral title and the same fields show everything, so the test cannot pass empty.
        $control = ConferenceAbstract::findOrFail($this->rawRow($conference->id, 'A neutral invented title', $this->allGuardedRaw()));
        $this->assertTrue($control->showsRecording());
        $this->assertNotNull($control->recording());
        $this->assertTrue($control->showsTranscript());
        $controlSoon = ConferenceAbstract::findOrFail($this->rawRow($conference->id, 'A neutral invented title', ['recording_soon' => true, 'recording_agreed' => true]));
        $this->assertTrue($controlSoon->showsRecordingSoon());
    }

    public function test_a_withheld_raw_row_can_still_be_deleted(): void
    {
        $id = $this->rawRow($this->conference()->id, WithheldTalks::TITLES[0], $this->allGuardedRaw());

        ConferenceAbstract::findOrFail($id)->delete();

        $this->assertSame(0, ConferenceAbstract::count());
    }

    public function test_unticking_the_agreement_keeps_link_source_and_date_and_shows_nothing(): void
    {
        $abstract = $this->abstract($this->conference());
        $abstract->forceFill(self::GUARDED_VALUES)->save();
        $this->assertTrue($abstract->fresh()->showsRecording());

        $abstract->forceFill(['recording_agreed' => false])->save();

        $stored = $abstract->fresh();
        $this->assertSame('abcdefghijk', $stored->recording_id);
        $this->assertSame('writing', $stored->recording_agreed_source);
        $this->assertSame('2026-01-01', $stored->recording_agreed_on->toDateString());
        $this->assertFalse($stored->showsRecording());
        $this->assertFalse($stored->showsTranscript());
        $this->assertFalse($stored->showsRecordingSoon());
    }

    public function test_application_code_never_writes_abstracts_past_the_model(): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS));
        $checked = 0;
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            if (! str_contains($code, 'ConferenceAbstract') && ! str_contains($code, 'conference_abstracts')) {
                continue;
            }
            $checked++;
            $name = $file->getPathname();
            foreach (['saveQuietly', 'updateQuietly', 'withoutEvents', 'unsetEventDispatcher', 'getConnection()', '->toBase()'] as $word) {
                $this->assertStringNotContainsString($word, $code, $name);
            }
            $this->assertDoesNotMatchRegularExpression('/DB::table\(\s*[\'"]conference_abstracts[\'"]\s*\)[^;]*->(insert|update|upsert)/s', $code, $name);
            $this->assertDoesNotMatchRegularExpression('/ConferenceAbstract::(insert|upsert|insertOrIgnore|insertGetId|insertUsing)\b/', $code, $name);
            $this->assertDoesNotMatchRegularExpression('/ConferenceAbstract::[^;]*->(update|upsert|insert|insertOrIgnore|increment|decrement)\(/s', $code, $name);
            $this->assertDoesNotMatchRegularExpression('/abstracts\(\)[^;]*->(update|upsert|insert|insertOrIgnore|increment|decrement)\(/s', $code, $name);
            $this->assertDoesNotMatchRegularExpression('/DB::(update|insert|statement|unprepared)\([^;]*conference_abstracts/s', $code, $name);
        }
        $this->assertGreaterThan(0, $checked);
    }

    public function test_the_format_label_of_each_format(): void
    {
        foreach (ConferenceAbstract::FORMATS as $format => $label) {
            $this->assertSame($label, (new ConferenceAbstract(['format' => $format]))->formatLabel());
        }
        $this->assertSame('something', (new ConferenceAbstract(['format' => 'something']))->formatLabel());
    }

    public function test_the_factories_make_invented_rows(): void
    {
        $abstract = ConferenceAbstract::factory()->published()->withRecording()->agreed()->withTranscript()->create();

        $this->assertStringStartsWith('An invented abstract about ', $abstract->title);
        $this->assertStringEndsWith('(example)', $abstract->byline);
        $this->assertSame(6, count($abstract->sections));
        $this->assertTrue($abstract->fresh()->showsTranscript());
        $this->assertSame(Conference::PAST, $abstract->conference->status);
        $this->assertStringStartsWith('exconf', $abstract->conference->slug);
        $this->assertSame(Conference::DRAFT, Conference::factory()->draft()->make()->status);
        $this->assertSame(Conference::UPCOMING, Conference::factory()->upcoming()->make()->status);
        $this->assertSame('hidden', ConferenceAbstract::factory()->hidden()->create()->status);
        $this->assertSame('draft', ConferenceAbstract::factory()->create()->status);
    }
}
