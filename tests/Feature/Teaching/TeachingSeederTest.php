<?php

namespace Tests\Feature\Teaching;

use App\Models\Publication;
use App\Models\TeachingUnit;
use App\Teaching\WithheldTalks;
use Database\Seeders\ContentSeeder;
use Database\Seeders\PublicationSeeder;
use Database\Seeders\TeachingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R3-01: the three invented example units. */
class TeachingSeederTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, mixed> */
    private function mockup(): array
    {
        return json_decode((string) file_get_contents(base_path('docs/mockup/data.json')), true);
    }

    public function test_the_seeder_creates_three_units_two_ready_one_recording(): void
    {
        $this->seed(PublicationSeeder::class);
        $this->seed(TeachingSeeder::class);

        $this->assertSame(3, TeachingUnit::count());
        $this->assertSame(2, TeachingUnit::where('status', 'ready')->count());
        $this->assertSame(1, TeachingUnit::where('status', 'recording')->count());
        foreach (TeachingUnit::all() as $unit) {
            $this->assertGreaterThanOrEqual(2, $unit->publications()->count(), $unit->title);
        }
    }

    public function test_seeded_units_are_public_with_paper_permission(): void
    {
        $this->seed(TeachingSeeder::class);

        $this->assertSame(3, TeachingUnit::public()->count());
        foreach (TeachingUnit::all() as $unit) {
            $this->assertSame(TeachingUnit::SOURCE_PAPER, $unit->permissions_source);
            $this->assertTrue($unit->permission_recording);
            $this->assertFalse($unit->permission_slides_share);
            $this->assertFalse(WithheldTalks::isWithheld($unit->title));
            $this->assertMatchesRegularExpression('/^example[A-Z]\d{2}$/', $unit->recording_id);
            $this->assertSame(10, strlen($unit->recording_id));
        }
    }

    public function test_no_seeded_title_or_speaker_line_comes_from_the_mockup(): void
    {
        $this->seed(TeachingSeeder::class);
        $data = $this->mockup();

        $titles = array_merge(array_column($data['abstracts'], 'title'), array_column($data['pubs'], 't'));
        $names = [];
        foreach ($data['abstracts'] as $abstract) {
            $names[] = $abstract['aus'];
            array_push($names, ...$abstract['au']);
        }
        foreach ($data['people'] as $person) {
            $names[] = is_array($person) ? ($person['n'] ?? $person['name'] ?? '') : $person;
        }
        $names = array_filter(array_unique(array_map('trim', $names)), fn ($n) => mb_strlen($n) > 3);
        $this->assertNotEmpty($names);

        foreach (TeachingUnit::all() as $unit) {
            $title = WithheldTalks::fold($unit->title);
            foreach ($titles as $other) {
                $folded = WithheldTalks::fold((string) $other);
                $this->assertNotSame('', $folded);
                $this->assertFalse(str_contains($title, $folded) || str_contains($folded, $title), $unit->title.' / '.$other);
            }
            foreach ($names as $name) {
                $this->assertStringNotContainsStringIgnoringCase($name, $unit->speaker_line);
            }
            foreach ($data['abstracts'] as $abstract) {
                $this->assertStringNotContainsString(substr($abstract['by'], 0, 25), $unit->speaker_line);
            }
        }
    }

    public function test_every_seeded_speaker_institution_ends_with_example(): void
    {
        $this->seed(TeachingSeeder::class);
        foreach (TeachingUnit::all() as $unit) {
            $this->assertStringEndsWith('(example)', $unit->speaker_line);
        }
    }

    public function test_seeded_texts_use_us_spelling_and_no_em_dash(): void
    {
        $this->seed(TeachingSeeder::class);
        foreach (TeachingUnit::all() as $unit) {
            $text = implode("\n", array_filter($unit->only([
                'title', 'speaker_line', 'topic', 'prerequisites', 'brief_start', 'brief_purpose', 'brief_conclusion',
                'outcomes', 'questions_before', 'questions_seminar', 'activity', 'transcript', 'recorded_where',
            ])));
            $text .= "\n".implode("\n", array_column($unit->chapters ?? [], 1));
            $this->assertDoesNotMatchRegularExpression('/behaviour|recognis|programme|analys[ei]|organis|labour|colour|centre/i', $text, $unit->title);
            $this->assertStringNotContainsString("\u{2014}", $text);
        }
    }

    public function test_seeding_twice_makes_no_duplicates(): void
    {
        $this->seed(PublicationSeeder::class);
        $this->seed(TeachingSeeder::class);
        $this->seed(TeachingSeeder::class);

        $this->assertSame(3, TeachingUnit::count());
        $this->assertSame(Publication::count(), Publication::distinct()->count('title'));
    }

    public function test_the_content_seeder_makes_no_teaching_unit(): void
    {
        $this->seed(ContentSeeder::class);
        $this->assertSame(0, TeachingUnit::count());
    }
}
