<?php

namespace App\Teaching;

use App\Support\PlainText;

/**
 * The transcript of a recording (R3-04). It accepts WebVTT, SRT or plain "m:ss text" lines and stores
 * one normalized "m:ss text" line per passage. Tags, cue settings and the repeated lines of automatic
 * captions are removed. The parser reads line by line, with no pattern over the whole text.
 */
final class Transcript
{
    /** The longest normalized transcript. */
    public const MAX = 150000;

    /** The longest pasted text that is looked at at all. */
    public const INPUT_MAX = 2000000;

    /**
     * @throws TeachingInputException with the message for the field
     */
    public static function parse(?string $text): ?string
    {
        if ($text === null || trim($text) === '') {
            return null;
        }
        if (! mb_check_encoding($text, 'UTF-8')) {
            throw new TeachingInputException('Use plain text.');
        }
        if (mb_strlen($text) > self::INPUT_MAX) {
            throw self::tooLong();
        }

        $text = str_replace(["\r\n", "\r"], "\n", (str_starts_with($text, "\u{FEFF}") ? substr($text, 3) : $text));
        $lines = explode("\n", $text);

        $passages = match (self::format($lines)) {
            'vtt', 'srt' => self::cues($lines),
            default => self::plain($lines),
        };
        if ($passages === []) {
            throw new TeachingInputException('The transcript has no text with times.');
        }

        $out = [];
        foreach ($passages as [$seconds, $words]) {
            $out[] = Time::mmss($seconds).' '.$words;
        }
        $result = implode("\n", $out);
        if (mb_strlen($result) > self::MAX) {
            throw self::tooLong();
        }

        return $result;
    }

    /**
     * The passages of a stored transcript, for the unit page (R3-07). Lines that do not read as
     * "m:ss text" are left out.
     *
     * @return list<array{int, string}>
     */
    public static function passages(?string $stored): array
    {
        $out = [];
        foreach (explode("\n", (string) $stored) as $line) {
            if (preg_match('/\A(\d{1,6}):([0-5]\d) (.+)\z/u', $line, $m) === 1) {
                $out[] = [Time::seconds($m[1], $m[2]), $m[3]];
            }
        }

        return $out;
    }

    /** @param  list<string>  $lines */
    private static function format(array $lines): string
    {
        $first = null;
        foreach ($lines as $index => $line) {
            if (trim($line) !== '') {
                $first = $index;
                break;
            }
        }
        if ($first === null) {
            return 'plain';
        }
        if (str_starts_with(trim($lines[$first]), 'WEBVTT')) {
            return 'vtt';
        }
        if (preg_match('/\A\d+\z/', trim($lines[$first])) === 1 && str_contains($lines[$first + 1] ?? '', '-->')) {
            return 'srt';
        }

        return 'plain';
    }

    /**
     * @param  list<string>  $lines
     * @return list<array{int, string}>
     */
    private static function cues(array $lines): array
    {
        $blocks = [];
        $current = [];
        foreach ($lines as $index => $line) {
            if (trim($line) === '') {
                if ($current !== []) {
                    $blocks[] = $current;
                    $current = [];
                }

                continue;
            }
            $current[] = [$index + 1, $line];
        }
        if ($current !== []) {
            $blocks[] = $current;
        }

        $passages = [];
        $previousLines = [];
        $lastTime = 0;
        foreach ($blocks as $block) {
            $head = trim($block[0][1]);
            if (str_starts_with($head, 'WEBVTT') || preg_match('/\A(NOTE|STYLE|REGION)(\s|\z)/', $head) === 1) {
                continue;
            }
            $at = null;
            foreach ($block as $position => [, $line]) {
                if (str_contains($line, '-->')) {
                    $at = $position;
                    break;
                }
            }
            if ($at === null || $at > 1) {
                throw new TeachingInputException('Line '.($block[min(1, count($block) - 1)][0]).': this is not a time line of WebVTT or SRT.');
            }
            [$number, $timing] = $block[$at];
            if (preg_match('/\A\s*(?:(\d{1,3}):)?(\d{1,2}):([0-5]\d)[.,]\d{1,3}\s+-->/', $timing, $m) !== 1) {
                throw new TeachingInputException("Line {$number}: this is not a time line of WebVTT or SRT.");
            }
            $seconds = $m[1] === '' ? Time::seconds($m[2], $m[3]) : Time::seconds($m[1], $m[2], $m[3]);
            if ($seconds < $lastTime) {
                throw new TeachingInputException("Line {$number}: the times must go up from line to line.");
            }
            $lastTime = $seconds;

            $cue = [];
            foreach (array_slice($block, $at + 1) as [, $line]) {
                $clean = self::clean($line);
                if ($clean !== '') {
                    $cue[] = $clean;
                }
            }
            // Automatic captions repeat the lines of the cue before: keep only the lines that are new.
            $fresh = array_values(array_filter($cue, fn (string $line): bool => ! in_array($line, $previousLines, true)));
            $previousLines = $cue;
            self::add($passages, $seconds, implode(' ', $fresh));
        }

        return $passages;
    }

    /**
     * @param  list<string>  $lines
     * @return list<array{int, string}>
     */
    private static function plain(array $lines): array
    {
        $passages = [];
        $lastTime = 0;
        foreach ($lines as $index => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $number = $index + 1;
            if (preg_match('/\A(\d{1,3}):([0-5]\d)\s+(.+)\z/u', $line, $m) === 1) {
                $seconds = Time::seconds($m[1], $m[2]);
            } elseif (preg_match('/\A(\d{1,2}):([0-5]\d):([0-5]\d)\s+(.+)\z/u', $line, $m) === 1) {
                $seconds = Time::seconds($m[1], $m[2], $m[3]);
                $m[3] = $m[4];
            } else {
                throw new TeachingInputException("Line {$number}: write a time and the text, for example 0:12 Welcome.");
            }
            if ($seconds < $lastTime) {
                throw new TeachingInputException("Line {$number}: the times must go up from line to line.");
            }
            $lastTime = $seconds;
            self::add($passages, $seconds, self::clean($m[3]));
        }

        return $passages;
    }

    /** @param  list<array{int, string}>  $passages */
    private static function add(array &$passages, int $seconds, string $words): void
    {
        if ($words === '') {
            return;
        }
        $last = $passages[count($passages) - 1] ?? null;
        if ($last !== null && $last[1] === $words) {
            return;
        }
        $passages[] = [$seconds, $words];
    }

    /** One line of cue text as plain text: no tags, no entities left as markup, no control or direction characters. */
    private static function clean(string $line): string
    {
        $line = (string) preg_replace('/<\d{1,3}:\d{2}(?::\d{2})?[.,]\d{1,3}>/', '', $line);
        // The tags of a subtitle file: <v Speaker>, <c.yellow>, <i>, <lang en>. Then every other real tag.
        $line = (string) preg_replace('/<\/?(?:c|i|b|u|v|ruby|rt|lang)(?:[.\s][^<>]*)?>/i', '', $line);
        $line = PlainText::withoutTags($line);
        $line = (string) preg_replace('/\{\\\\[^}]*\}/', '', $line);
        $line = html_entity_decode($line, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
        $line = (string) preg_replace('/\p{Cf}/u', '', $line);
        $line = (string) preg_replace('/[\p{Cc}\s]+/u', ' ', $line);

        return trim($line);
    }

    private static function tooLong(): TeachingInputException
    {
        return new TeachingInputException('The transcript is too long: at most 150,000 characters.');
    }
}
