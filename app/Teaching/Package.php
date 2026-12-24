<?php

namespace App\Teaching;

use App\Database\Citation;
use App\Models\Publication;
use App\Models\TeachingUnit;
use App\Support\PlainText;
use Illuminate\Support\Collection;

/**
 * The teaching package of a unit (R3-09): the files, their texts and their names. The texts follow the mockup's
 * `pkgFiles` (js/27-talk.js) without its "sample" sentences. Every value that comes from the database passes
 * `PlainText::withoutTags()` before it goes into a file: tags are taken out as far as they are recognized. The names of the files are a
 * fixed list: nothing a speaker typed or uploaded ever becomes a name. Nothing is stored.
 *
 * The real slides are only a matter of the published columns (`permission_slides_share`, `slides_ext`). Whether the
 * file exists is checked by the controller on every download and passed in; this class never reads the draft or a path.
 */
final class Package
{
    public const README = 'README.md';

    /** The names a download may ask for (the route allows exactly these, plus `slides.<ext>`). */
    public const FILE_PATTERN = 'teacher-guide\.md|student-handout\.md|worksheet\.md|slides\.(?:md|pdf|pptx|odp)|transcript\.txt|reading-list\.txt';

    /** The columns the unit page reads for the materials. Never `slides_path` and never `draft`. */
    public const PAGE_COLUMNS = ['id', 'slug', 'title', 'speaker_line', 'level', 'prerequisites', 'outcomes', 'questions_before', 'questions_seminar', 'activity', 'brief_start', 'brief_purpose', 'brief_conclusion', 'recording_minutes', 'transcript', 'status', 'version_minor', 'published_at', 'permission_recording', 'permission_slides_share', 'permission_slides_adapt', 'slides_ext'];

    /** The columns a download reads: the page columns and the path of the published slides. Never `draft`. */
    public const DOWNLOAD_COLUMNS = [...self::PAGE_COLUMNS, 'slides_path'];

    public const REFLECT = [
        'What did you take for granted before this lecture, and has that changed?',
        'Which claim convinced you least, and what evidence would change your mind?',
        'Where could you use one idea of the lecture in your own studies or work?',
    ];

    public const REFLECT_SERIES = [
        'Where does this lecture agree or disagree with another lecture of the series?',
        'Which idea could you use in your essay, and what would you need to read for it?',
    ];

    /** The number of rows the page counts "of": guide, handout, worksheet, slides, transcript, reading list. */
    public const ROWS = 6;

    /** The folder name inside the zip and the start of every download name: `ern-unit-` and 30 characters of the slug. */
    public static function folder(string $slug): string
    {
        return 'ern-unit-'.rtrim(substr($slug, 0, 30), '-');
    }

    /** Real slides are offered: the permission to share and a known type. (The file itself is checked by the controller.) */
    public static function sharesSlides(TeachingUnit $unit): bool
    {
        return $unit->permission_slides_share === true
            && is_string($unit->slides_ext) && isset(UnitSlides::LABELS[$unit->slides_ext]);
    }

    /**
     * The files of the unit in the order of the page. README.md comes first and has no row (`listed` false).
     * A file with `ready` false is "in preparation": it has no text and cannot be downloaded.
     *
     * @param  bool|null  $slidesFile  Whether a real slides file is there. Null: decided from the permission and the type alone (the page).
     * @return list<array{name: string, label: string, type: string, ready: bool, listed: bool, text: string|null, slides: bool}>
     */
    public static function files(TeachingUnit $unit, ?bool $slidesFile = null): array
    {
        $ready = $unit->status === TeachingUnit::READY;
        $real = self::sharesSlides($unit) && ($slidesFile ?? true);
        $ext = $real ? (string) $unit->slides_ext : null;
        $transcript = Transcript::passages($unit->transcript);
        $readings = self::readings($unit);

        $files = [];
        $files[] = self::row(self::README, 'README', 'Text', true, false, self::readme($unit, $ext, $transcript !== []));
        $files[] = self::row('teacher-guide.md', 'Teacher guide', 'Text', $ready, true, $ready ? self::teacherGuide($unit, $readings->count(), $ext) : null);
        $files[] = self::row('student-handout.md', 'Student handout with questions and prompts', 'Text', $ready, true, $ready ? self::handout($unit) : null);
        $files[] = self::row('worksheet.md', 'Worksheet for the activity', 'Text', $ready, true, $ready ? self::worksheet($unit) : null);
        if ($ext !== null) {
            $files[] = ['name' => 'slides.'.$ext, 'label' => 'Slides of the speaker', 'type' => UnitSlides::LABELS[$ext], 'ready' => $ready, 'listed' => true, 'text' => null, 'slides' => true];
        } else {
            $files[] = self::row('slides.md', 'Slides of the speaker', 'Not part of this unit', $ready, true, $ready ? self::slidesNote($unit) : null);
        }
        if ($transcript !== []) {
            $files[] = self::row('transcript.txt', 'Transcript', 'Text', true, true, self::transcript($unit, $transcript));
        }
        $files[] = self::row('reading-list.txt', 'Reading list', 'Text and BibTeX', true, true, self::readingList($unit, $readings));

        return $files;
    }

    /**
     * The line under the buttons in the unit header: the mockup's `x-pkgsum`.
     *
     * @param  list<array{name: string, label: string, type: string, ready: bool, listed: bool, text: string|null, slides: bool}>  $files
     */
    public static function summary(TeachingUnit $unit, array $files): string
    {
        $rows = array_values(array_filter($files, fn (array $f): bool => $f['listed'] && $f['ready']));
        $names = array_column($rows, 'name');
        $hasTranscript = in_array('transcript.txt', $names, true);

        if ($unit->status !== TeachingUnit::READY) {
            return (count($rows) + 1).' of '.self::ROWS.' files ready: recording, '.($hasTranscript ? 'transcript, ' : '').'reading list';
        }

        // The slides row is always counted (the real file or the note about it), so it is always named, as in the mockup.
        $listed = ['guide', 'handout', 'worksheet', 'slides'];
        if ($hasTranscript) {
            $listed[] = 'transcript';
        }
        $listed[] = 'reading list';

        return count($rows).' files: '.implode(', ', $listed).' · Version 1.'.(int) $unit->version_minor
            .' · The ERN guide, handout and worksheet may be adapted. For slides and recording, see the permissions in the teacher guide.';
    }

    /**
     * What the "Copy questions and prompts" button copies: the mockup's `qText`.
     */
    public static function questionsText(TeachingUnit $unit): string
    {
        $list = fn (array $lines): string => implode("\n", array_map(fn (string $l): string => '- '.self::one($l), $lines));

        return self::one($unit->title)."\n\nBefore the lecture\n".$list($unit->questionsBeforeLines())
            ."\n\nIn the seminar\n".$list($unit->questionsSeminarLines())
            ."\n\nReflection\n".$list(self::REFLECT);
    }

    /** "Version 1.N" and, when the unit was published, ", last reviewed <Month Year>" in Oslo time. */
    public static function versionLine(TeachingUnit $unit): string
    {
        $line = 'Version 1.'.(int) $unit->version_minor;
        if ($unit->published_at !== null) {
            $line .= ', last reviewed '.$unit->published_at->copy()->setTimezone('Europe/Oslo')->format('F Y');
        }

        return $line;
    }

    /**
     * @return array{name: string, label: string, type: string, ready: bool, listed: bool, text: string|null, slides: bool}
     */
    private static function row(string $name, string $label, string $type, bool $ready, bool $listed, ?string $text): array
    {
        return ['name' => $name, 'label' => $label, 'type' => $type, 'ready' => $ready, 'listed' => $listed, 'text' => $text, 'slides' => false];
    }

    /** One line of text from the database: tags removed, white space collapsed. */
    private static function one(?string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', PlainText::withoutTags((string) $value)));
    }

    /** A text of several lines from the database: tags removed, line breaks kept. */
    private static function block(?string $value): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", PlainText::withoutTags((string) $value)));
    }

    /** @param  list<string>  $lines */
    private static function bullets(array $lines): string
    {
        return implode("\n", array_map(fn (string $l): string => '- '.$l, $lines));
    }

    /** @param  list<string>  $lines @return list<string> */
    private static function clean(array $lines): array
    {
        return array_values(array_filter(array_map(fn (string $l): string => self::one($l), $lines), fn (string $l): bool => $l !== ''));
    }

    private static function head(TeachingUnit $unit): string
    {
        return '# '.self::one($unit->title)."\n\n".self::one($unit->speaker_line)."\n\nERN Teaching library, teaching unit, ".lcfirst(self::versionLine($unit))."\n\n";
    }

    /** The one slides line for the site and the package: the published type and the permissions decide, nothing else. */
    public static function slidesText(TeachingUnit $unit): string
    {
        return self::slidesLine($unit, self::sharesSlides($unit) ? (string) $unit->slides_ext : null);
    }

    private static function slidesLine(TeachingUnit $unit, ?string $ext): string
    {
        if ($ext === null) {
            return 'The slides of the speaker are not part of this unit.';
        }

        return $unit->permission_slides_adapt === true
            ? 'You may adapt them for your class.'
            : 'Use them in class. Changes need the consent of the speaker.';
    }

    /** The slides line inside a list: "you may adapt them ...", or the plain sentence when there are no slides. */
    private static function slidesFact(TeachingUnit $unit, ?string $ext): string
    {
        $line = self::slidesLine($unit, $ext);

        return $ext === null ? $line : lcfirst($line);
    }

    private static function readme(TeachingUnit $unit, ?string $ext, bool $hasTranscript): string
    {
        $contents = [
            'teacher-guide.md: class plans, checklist, activity, tips',
            'student-handout.md: summary, questions, reflection prompts',
            'worksheet.md: the activity, to print or share',
            $ext !== null ? 'slides.'.$ext.': the slides of the speaker' : 'slides.md: a note on the slides of the speaker',
        ];
        if ($hasTranscript) {
            $contents[] = 'transcript.txt: the lecture as text, with times';
        }
        $contents[] = 'reading-list.txt: essential reading, with APA lines and BibTeX';

        return '# Teaching unit: '.self::one($unit->title)."\n\n".self::versionLine($unit).". From the ERN Teaching library.\n\n## What is in this package\n"
            .self::bullets($contents)
            ."\n\n## What you may do\n"
            .self::bullets([
                'Recording: show it or link to it. Do not upload it elsewhere.',
                'Slides: '.self::slidesFact($unit, $ext),
                'Questions, worksheet, guide: free to adapt, with a reference to the ERN Teaching library.',
            ])."\n";
    }

    private static function plan(string $length, int $minutes): string
    {
        $plan = ClassPlan::for($length, $minutes);

        return '### '.$length." minutes\nBefore class: ".implode('. ', $plan['before']).".\n"
            .implode("\n", array_map(fn (array $r): string => '- '.$r[0].': '.$r[1], $plan['rows']));
    }

    private static function teacherGuide(TeachingUnit $unit, int $readings, ?string $ext): string
    {
        $minutes = $unit->recording_minutes === null ? 0 : (int) $unit->recording_minutes;
        $glance = array_filter([
            'Level: '.self::one($unit->level),
            filled($unit->prerequisites) ? 'Prerequisites: '.self::one($unit->prerequisites) : null,
            $minutes > 0 ? 'Recording: '.$minutes.' minutes, used in full' : null,
            'Class time: 45, 60 or 90 minutes',
        ]);
        $checks = array_values(array_filter([
            $minutes > 0 ? 'Watch the recording once ('.$minutes.' minutes)' : 'Watch the recording once',
            $readings > 0 ? 'Read the '.$readings.' essential reading'.($readings === 1 ? '' : 's') : null,
            'Send students the readings and the two questions to prepare',
            'Choose the seminar questions you want to use',
            'For 90 minutes: print or share the worksheet',
        ]));
        $outcomes = self::clean($unit->outcomeLines());

        $text = self::head($unit).'## At a glance'."\n".self::bullets(array_values($glance));
        if ($outcomes !== []) {
            $text .= "\n\n## Students will be able to\n".self::bullets($outcomes);
        }
        $text .= "\n\n## Class plans\n".implode("\n\n", array_map(fn (string $l): string => self::plan($l, $minutes), ClassPlan::LENGTHS))
            ."\n\nThe recording is used in full. To show only a passage, jump to it with the chapters or through the transcript on the student page.\n\n## Before the class\n".self::bullets($checks);
        if (filled($unit->activity)) {
            $text .= "\n\n## Activity\n".self::block($unit->activity);
        }

        return $text."\n\n## Tips for the discussion\n".self::bullets([
            'Start with what students wrote down before the lecture. It shows what changed.',
            'Ask for the evidence behind a claim before asking for opinions.',
            'Close with one open question the lecture did not answer.',
        ])."\n\n## Optional assessment\nA reflection note of about 200 words, or a written answer to one seminar question.\n\n## What you may do with the materials\n"
            .self::bullets([
                'Recording: show it or link to it. Do not upload it elsewhere.',
                'Slides: '.self::slidesFact($unit, $ext),
                'Questions, worksheet, guide: free to adapt, with a reference to the ERN Teaching library.',
            ])."\n";
    }

    private static function handout(TeachingUnit $unit): string
    {
        $brief = [];
        foreach (['Starting point' => $unit->brief_start, 'Purpose' => $unit->brief_purpose, 'Conclusion' => $unit->brief_conclusion] as $label => $value) {
            if (filled($value)) {
                $brief[] = '**'.$label.':** '.self::one($value);
            }
        }
        $text = self::head($unit);
        if ($brief !== []) {
            $text .= "## In brief\n".implode("\n\n", $brief)."\n\n";
        }

        return $text."## Before the lecture\n".self::bullets(self::clean($unit->questionsBeforeLines()))
            ."\n\n## In the seminar\n".self::bullets(self::clean($unit->questionsSeminarLines()))
            ."\n\n## Reflection\nAnswer one prompt in about 200 words.\n".self::bullets(self::REFLECT)."\n";
    }

    private static function worksheet(TeachingUnit $unit): string
    {
        return self::head($unit).'## Activity'."\n".(filled($unit->activity) ? self::block($unit->activity) : 'The activity follows.')
            ."\n\n## Your group\nNames:\n\n## Step 1: your question\n\n\n## Step 2: your design or your answer\n\n\n## Step 3: what remains open\n\n";
    }

    private static function slidesNote(TeachingUnit $unit): string
    {
        return self::head($unit).'The slides of the speaker are not part of this unit.'."\n";
    }

    /** @param  list<array{int, string}>  $passages */
    private static function transcript(TeachingUnit $unit, array $passages): string
    {
        $lines = array_map(fn (array $p): string => Time::mmss($p[0]).'  '.self::one($p[1]), $passages);

        return self::one($unit->title)."\n\n".implode("\n", $lines)."\n";
    }

    /** @return Collection<int, Publication> */
    private static function readings(TeachingUnit $unit)
    {
        return $unit->publications()->published()
            ->get(['publications.id', 'publications.slug', 'publications.type', 'publications.title', 'publications.authors', 'publications.year', 'publications.venue', 'publications.doi', 'publications.url', 'publications.review'])
            ->map(function (Publication $p): Publication {
                // The citation helpers get the same values with tags removed.
                $copy = $p->replicate(['id']);
                foreach (['title', 'authors', 'venue', 'doi'] as $field) {
                    $copy->setAttribute($field, $p->{$field} === null ? null : self::one((string) $p->{$field}));
                }

                return $copy;
            });
    }

    /** @param  Collection<int, Publication>  $readings */
    private static function readingList(TeachingUnit $unit, $readings): string
    {
        return self::one($unit->title)."\n\nEssential\n"
            .($readings->isEmpty() ? 'None set.' : $readings->map(fn (Publication $p): string => '- '.Citation::apa($p).($p->awaitsReview() ? "\n  (Not reviewed yet: found by machine, expect mistakes.)" : ''))->implode("\n"))
            ."\n\nBibTeX of the essential readings\n\n"
            .($readings->isEmpty() ? 'None set.' : $readings->map(fn (Publication $p): string => Citation::bibtex($p))->implode("\n\n"))."\n";
    }
}
