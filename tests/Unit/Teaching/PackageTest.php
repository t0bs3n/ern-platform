<?php

namespace Tests\Unit\Teaching;

use App\Database\Citation;
use App\Models\Publication;
use App\Teaching\ClassPlan;
use App\Teaching\Package;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Teaching\MakesPackageUnits;
use Tests\TestCase;

/** R3-09: the files of the package and their texts. All people and texts are invented. */
class PackageTest extends TestCase
{
    use MakesPackageUnits;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    /** @param  list<array<string, mixed>>  $files @return array<string, array<string, mixed>> */
    private function byName(array $files): array
    {
        return array_column($files, null, 'name');
    }

    public function test_files_at_ready_with_transcript_and_shared_slides(): void
    {
        $unit = $this->unit();
        $this->withSlides($unit, 'pptx');
        $files = $this->byName(Package::files($unit->fresh()));

        $this->assertSame(['README.md', 'teacher-guide.md', 'student-handout.md', 'worksheet.md', 'slides.pptx', 'transcript.txt', 'reading-list.txt'], array_keys($files));
        $this->assertFalse($files['README.md']['listed']);
        foreach (array_slice($files, 1) as $file) {
            $this->assertTrue($file['listed']);
            $this->assertTrue($file['ready']);
        }
        $this->assertTrue($files['slides.pptx']['slides']);
        $this->assertNull($files['slides.pptx']['text']);
        $this->assertSame('PowerPoint', $files['slides.pptx']['type']);
        $this->assertStringContainsString('slides.pptx: the slides of the speaker', (string) $files['README.md']['text']);
        $this->assertStringContainsString('transcript.txt: the lecture as text', (string) $files['README.md']['text']);
    }

    public function test_files_at_ready_without_transcript(): void
    {
        $files = $this->byName(Package::files($this->unit(['transcript' => null])));

        $this->assertSame(['README.md', 'teacher-guide.md', 'student-handout.md', 'worksheet.md', 'slides.md', 'reading-list.txt'], array_keys($files));
        $this->assertStringNotContainsString('transcript.txt', (string) $files['README.md']['text']);
    }

    public function test_files_at_recording_only_transcript_and_reading_list_are_ready(): void
    {
        $files = $this->byName(Package::files($this->unit([], false)));

        foreach (['teacher-guide.md', 'student-handout.md', 'worksheet.md', 'slides.md'] as $name) {
            $this->assertFalse($files[$name]['ready'], $name);
            $this->assertNull($files[$name]['text'], $name);
        }
        $this->assertTrue($files['transcript.txt']['ready']);
        $this->assertTrue($files['reading-list.txt']['ready']);
        $this->assertSame('3 of 6 files ready: recording, transcript, reading list', Package::summary($this->unit([], false), Package::files($this->unit([], false))));
    }

    public function test_the_summary_at_recording_without_transcript_and_at_ready(): void
    {
        $unit = $this->unit(['transcript' => null], false);
        $this->assertSame('2 of 6 files ready: recording, reading list', Package::summary($unit, Package::files($unit)));

        $ready = $this->unit(['version_minor' => 2]);
        $this->assertSame('6 files: guide, handout, worksheet, slides, transcript, reading list · Version 1.2 · The ERN guide, handout and worksheet may be adapted. For slides and recording, see the permissions in the teacher guide.', Package::summary($ready, Package::files($ready)));

        $this->withSlides($ready, 'odp');
        $shared = $ready->fresh();
        $this->assertStringStartsWith('6 files: guide, handout, worksheet, slides, transcript, reading list', Package::summary($shared, Package::files($shared)));
    }

    public function test_the_slides_note_when_the_share_is_off(): void
    {
        $unit = $this->unit();
        $this->withSlides($unit, 'pdf', share: false);
        $files = $this->byName(Package::files($unit->fresh()));

        $this->assertArrayHasKey('slides.md', $files);
        $this->assertArrayNotHasKey('slides.pdf', $files);
        $this->assertStringContainsString('The slides of the speaker are not part of this unit.', (string) $files['slides.md']['text']);
        $this->assertStringContainsString('Slides: The slides of the speaker are not part of this unit.', (string) $files['README.md']['text']);
    }

    public function test_the_slides_note_when_the_share_is_on_but_there_is_no_file(): void
    {
        $unit = $this->unit(['permission_slides_share' => true]);
        $this->assertArrayHasKey('slides.md', $this->byName(Package::files($unit)));

        // The type is known but the controller found no file.
        $this->withSlides($unit, 'pdf');
        $this->assertArrayHasKey('slides.md', $this->byName(Package::files($unit->fresh(), false)));
        $this->assertArrayHasKey('slides.pdf', $this->byName(Package::files($unit->fresh(), true)));
    }

    public function test_the_slides_line_follows_the_adapt_permission(): void
    {
        $unit = $this->unit();
        $this->withSlides($unit);
        $this->assertStringContainsString('Slides: use them in class. Changes need the consent of the speaker.', (string) $this->byName(Package::files($unit->fresh()))['README.md']['text']);

        $unit->forceFill(['permission_slides_adapt' => true])->save();
        $this->assertStringContainsString('Slides: you may adapt them for your class.', (string) $this->byName(Package::files($unit->fresh()))['README.md']['text']);
    }

    public function test_texts_contain_outcomes_and_questions(): void
    {
        $files = $this->byName(Package::files($this->unit(['speaker_line' => 'Ada Invented, Example University (example)', 'prerequisites' => 'None', 'brief_purpose' => 'To show an invented point.'])));
        $guide = (string) $files['teacher-guide.md']['text'];
        $handout = (string) $files['student-handout.md']['text'];
        $worksheet = (string) $files['worksheet.md']['text'];

        $this->assertStringContainsString('# A lecture on invented things', $guide);
        $this->assertStringContainsString('Ada Invented, Example University (example)', $guide);
        $this->assertStringContainsString("- Explain an invented idea\n- Compare two invented cases", $guide);
        $this->assertStringContainsString('Recording: 15 minutes, used in full', $guide);
        $this->assertStringContainsString('## Activity'."\nSort ten invented cards.", $guide);
        $this->assertStringContainsString("### 60 minutes\nBefore class: ".implode('. ', ClassPlan::for('60', 15)['before']).'.', $guide);
        $this->assertStringContainsString('- Watch the recording once (15 minutes)', $guide);

        $this->assertStringContainsString("## Before the lecture\n- Which invented claim is strongest?\n- What would change your mind?", $handout);
        $this->assertStringContainsString("## In the seminar\n- How would you test the invented claim?", $handout);
        $this->assertStringContainsString('**Purpose:** To show an invented point.', $handout);
        foreach (Package::REFLECT as $prompt) {
            $this->assertStringContainsString('- '.$prompt, $handout);
        }
        $this->assertStringContainsString('Sort ten invented cards.', $worksheet);
        $this->assertStringContainsString('## Your group', $worksheet);
    }

    public function test_the_transcript_file_has_times_and_passages(): void
    {
        $text = (string) $this->byName(Package::files($this->unit()))['transcript.txt']['text'];

        $this->assertStringStartsWith("A lecture on invented things\n\n", $text);
        $this->assertStringContainsString("0:05  Welcome to the invented talk.\n1:10  The second invented passage.", $text);
    }

    public function test_the_reading_list_matches_citation_apa_and_bibtex(): void
    {
        $unit = $this->unit();
        $one = Publication::factory()->create();
        $two = Publication::factory()->create(['type' => 'book']);
        $unit->publications()->attach($one->id, ['position' => 1]);
        $unit->publications()->attach($two->id, ['position' => 2]);

        $text = (string) $this->byName(Package::files($unit))['reading-list.txt']['text'];

        $this->assertStringContainsString("Essential\n- ".Citation::apa($one)."\n- ".Citation::apa($two), $text);
        $this->assertStringContainsString("BibTeX of the essential readings\n\n".Citation::bibtex($one)."\n\n".Citation::bibtex($two), $text);
        $this->assertStringContainsString('- Watch the recording once', (string) $this->byName(Package::files($unit))['teacher-guide.md']['text']);
        $this->assertStringContainsString('- Read the 2 essential readings', (string) $this->byName(Package::files($unit))['teacher-guide.md']['text']);
    }

    public function test_an_empty_reading_list_says_none_set(): void
    {
        $text = (string) $this->byName(Package::files($this->unit()))['reading-list.txt']['text'];

        $this->assertStringContainsString("Essential\nNone set.", $text);
        $this->assertStringNotContainsString('All references of the abstract', $text);
    }

    public function test_a_hidden_publication_is_left_out(): void
    {
        $unit = $this->unit();
        $hidden = Publication::factory()->hidden()->create(['title' => 'A hidden invented study']);
        $unit->publications()->attach($hidden->id, ['position' => 1]);

        $text = (string) $this->byName(Package::files($unit))['reading-list.txt']['text'];

        $this->assertStringNotContainsString('hidden invented study', $text);
        $this->assertStringContainsString("Essential\nNone set.", $text);
    }

    public function test_markdown_values_have_tags_removed(): void
    {
        $unit = $this->unit([
            'title' => 'T <script>alert(1)</script> title',
            'speaker_line' => 'S <b>bold</b> (example)',
            'prerequisites' => 'P <i>x</i>',
            'outcomes' => "O <img src=x onerror=1> one\nO two",
            'questions_before' => 'B <a href="https://example.test">link</a>',
            'questions_seminar' => 'S <style>p{}</style>question',
            'activity' => 'A <iframe src=x></iframe>ctivity',
            'brief_purpose' => 'Br <u>x</u>',
            'transcript' => '0:05 Said <script>x</script> here.',
        ]);
        $publication = Publication::factory()->create(['title' => 'Study <script>z</script>', 'venue' => 'Venue <b>v</b>']);
        $unit->publications()->attach($publication->id, ['position' => 1]);

        foreach (Package::files($unit) as $file) {
            $this->assertNotNull($file['text']);
            $this->assertDoesNotMatchRegularExpression('/<\/?(script|b|i|u|img|a|style|iframe)\b/i', (string) $file['text'], $file['name']);
        }
        $this->assertDoesNotMatchRegularExpression('/<(script|b|i|u|img|a|style|iframe)\b/i', Package::questionsText($unit));
        $this->assertStringContainsString('# T alert(1) title', (string) $this->byName(Package::files($unit))['teacher-guide.md']['text']);
    }

    public function test_no_sample_sentences(): void
    {
        $unit = $this->unit();
        foreach (Package::files($unit) as $file) {
            $this->assertStringNotContainsStringIgnoringCase('sample', (string) $file['text'], $file['name']);
            $this->assertStringNotContainsStringIgnoringCase('stand-in', (string) $file['text'], $file['name']);
            $this->assertStringNotContainsString('In the finished library', (string) $file['text'], $file['name']);
        }
    }

    public function test_the_version_line_uses_the_month_in_oslo(): void
    {
        // 31 December 23:30 UTC is already January in Oslo.
        $unit = $this->unit(['published_at' => '2026-12-31 23:30:00', 'version_minor' => 3]);

        $this->assertSame('Version 1.3, last reviewed January 2027', Package::versionLine($unit));
        $this->assertStringContainsString('Version 1.3, last reviewed January 2027. From the ERN Teaching library.', (string) $this->byName(Package::files($unit))['README.md']['text']);
    }

    public function test_the_folder_name_cuts_the_slug_at_30_and_trailing_hyphens(): void
    {
        $this->assertSame('ern-unit-short-slug', Package::folder('short-slug'));
        $this->assertSame('ern-unit-'.str_repeat('a', 30), Package::folder(str_repeat('a', 40)));
        $this->assertSame('ern-unit-'.str_repeat('a', 29), Package::folder(str_repeat('a', 29).'-bbbbbbbb'));
        $this->assertSame('ern-unit-'.str_repeat('a', 29), Package::folder(str_repeat('a', 29).'---'));
    }

    public function test_the_questions_text_matches_the_mockup_form(): void
    {
        $text = Package::questionsText($this->unit());

        $this->assertSame("A lecture on invented things\n\nBefore the lecture\n- Which invented claim is strongest?\n- What would change your mind?\n\nIn the seminar\n- How would you test the invented claim?\n\nReflection\n- "
            .implode("\n- ", Package::REFLECT), $text);
    }

    public function test_a_less_than_sign_does_not_cut_a_text_and_a_thesis_keeps_its_address(): void
    {
        $unit = $this->unit(['title' => 'Groups with n<30 players']);
        $thesis = Publication::factory()->create(['type' => 'thesis', 'title' => 'An invented thesis', 'authors' => 'Example, A.', 'year' => 2024,
            'venue' => 'Doctoral dissertation, Example University', 'doi' => null, 'url' => 'https://repo.example.org/1']);
        DB::table('teaching_unit_publication')->insert(['teaching_unit_id' => $unit->id, 'publication_id' => $thesis->id, 'position' => 9]);

        $files = $this->byName(Package::files($unit->fresh()));

        $this->assertStringContainsString('Teaching unit: Groups with n<30 players', (string) $files['README.md']['text']);
        $this->assertStringContainsString(Citation::apa($thesis->fresh()), (string) $files['reading-list.txt']['text']);
        $this->assertStringContainsString('https://repo.example.org/1', (string) $files['reading-list.txt']['text']);
    }
}
