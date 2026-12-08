<?php

namespace Tests\Feature\Teaching;

use App\Models\LectureSeries;
use App\Models\SeriesLecture;
use Database\Seeders\ContentSeeder;
use Database\Seeders\LectureSeriesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** R3-11: the tables and the example series. */
class LectureSeriesDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_proposal_columns_are_there_nullable_with_their_foreign_keys(): void
    {
        // R3-14 added them with their foreign keys, once lecture_proposals existed.
        $columns = collect(Schema::getColumns('series_lectures'))->keyBy('name');
        $keys = collect(Schema::getForeignKeys('series_lectures'));
        foreach (['proposal_id', 'public_proposal_id'] as $column) {
            $this->assertTrue(Schema::hasColumn('series_lectures', $column), $column);
            $this->assertTrue($columns[$column]['nullable'], $column);
            $foreign = $keys->first(fn ($key) => $key['columns'] === [$column]);
            $this->assertNotNull($foreign, $column);
            $this->assertSame('lecture_proposals', $foreign['foreign_table'], $column);
        }
        foreach (['lecture_series_id', 'number', 'starts_at', 'minutes', 'topic', 'topic_description', 'questions', 'public_title', 'public_speaker', 'public_description', 'public_level', 'teaching_unit_id'] as $column) {
            $this->assertTrue(Schema::hasColumn('series_lectures', $column), $column);
        }
    }

    public function test_deleting_a_series_removes_its_lectures(): void
    {
        $series = LectureSeries::factory()->create();
        SeriesLecture::factory()->create(['lecture_series_id' => $series->id, 'number' => 1]);
        SeriesLecture::factory()->create(['lecture_series_id' => $series->id, 'number' => 2]);

        $series->delete();
        $this->assertSame(0, SeriesLecture::count());
    }

    public function test_the_seeder_creates_the_2027_series(): void
    {
        $this->seed(LectureSeriesSeeder::class);
        $this->seed(LectureSeriesSeeder::class);

        $series = LectureSeries::where('year', 2027)->firstOrFail();
        $this->assertSame(1, LectureSeries::count());
        $this->assertSame('published', $series->status);
        $this->assertFalse($series->takes_proposals);
        $this->assertSame('2027-02-28', $series->call_closes_on->format('Y-m-d'));
        $this->assertSame('2027-04-15', $series->answer_by->format('Y-m-d'));
        $this->assertCount(6, $series->lectures);
        // 16:00 in Oslo: 14:00 UTC in summer time, 15:00 UTC after the clocks change on 31 October.
        $this->assertSame(
            ['2027-09-08 14:00:00', '2027-09-22 14:00:00', '2027-10-06 14:00:00', '2027-10-20 14:00:00', '2027-11-03 15:00:00', '2027-11-17 15:00:00'],
            DB::table('series_lectures')->orderBy('number')->pluck('starts_at')->all(),
        );
        $this->assertNull(SeriesLecture::whereNotNull('public_speaker')->first());
        $this->assertNull(SeriesLecture::whereNotNull('teaching_unit_id')->first());

        $text = json_encode([$series->toArray(), SeriesLecture::all()->toArray()]);
        foreach (['programme', 'organiser', 'Analyse', 'analyse'] as $word) {
            $this->assertStringNotContainsString($word, $text);
        }
        $this->assertStringContainsString('Collegiate esports: programs and structures', $text);
    }

    public function test_the_content_seeder_seeds_no_series(): void
    {
        $this->seed(ContentSeeder::class);

        $this->assertSame(0, LectureSeries::count());
        $this->assertSame(0, SeriesLecture::count());
    }
}
