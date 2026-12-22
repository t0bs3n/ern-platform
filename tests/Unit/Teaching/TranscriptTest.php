<?php

namespace Tests\Unit\Teaching;

use App\Teaching\TeachingInputException;
use App\Teaching\Transcript;
use PHPUnit\Framework\TestCase;

/** R3-04: the transcript of a recording. All text is invented. */
class TranscriptTest extends TestCase
{
    private function fails(string $text, string $message): void
    {
        try {
            Transcript::parse($text);
            $this->fail('Expected a refusal.');
        } catch (TeachingInputException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }

    public function test_webvtt_is_normalized(): void
    {
        $vtt = "WEBVTT\n\nNOTE written by a tool\n\nSTYLE\n::cue { color: red }\n\n1\n00:00:01.000 --> 00:00:04.000\nWelcome to the example talk.\n\n00:00:05.500 --> 00:00:09.000\nToday we look at\ninvented data.\n\n01:02:03.000 --> 01:02:05.000\nA late sentence.\n";

        $this->assertSame("0:01 Welcome to the example talk.\n0:05 Today we look at invented data.\n62:03 A late sentence.", Transcript::parse($vtt));
    }

    public function test_webvtt_settings_voice_and_class_tags_are_removed(): void
    {
        $vtt = "WEBVTT\n\ncue-one\n00:01.000 --> 00:03.000 align:start position:10%\n<v Speaker One>Hello <c.yellow>there</c> <i>friends</i></v>\n";

        $this->assertSame('0:01 Hello there friends', Transcript::parse($vtt));
    }

    public function test_automatic_captions_repeated_lines_are_merged(): void
    {
        $vtt = "WEBVTT\nKind: captions\n\n00:00:00.000 --> 00:00:02.000\nwe start with\n\n00:00:02.000 --> 00:00:02.010\nwe start with\n\n00:00:02.010 --> 00:00:04.000\nwe start with\nthe <00:00:02.500><c>first</c><00:00:03.000><c> point</c>\n\n00:00:04.000 --> 00:00:04.010\nwe start with\nthe first point\n\n00:00:04.010 --> 00:00:06.000\nthe first point\nand then the second\n";

        $this->assertSame("0:00 we start with\n0:02 the first point\n0:04 and then the second", Transcript::parse($vtt));
    }

    public function test_repeated_lines_leave_one_passage_per_new_text(): void
    {
        $vtt = "WEBVTT\n\n00:00:00.000 --> 00:00:02.000\nline A\n\n00:00:02.000 --> 00:00:04.000\nline A\nline B\n\n00:00:04.000 --> 00:00:06.000\nline B\nline C\n\n00:00:06.000 --> 00:00:08.000\nline B\nline C\n";

        $this->assertSame("0:00 line A\n0:02 line B\n0:04 line C", Transcript::parse($vtt));
    }

    public function test_srt_is_normalized(): void
    {
        $srt = "1\n00:00:01,000 --> 00:00:03,500\n{\\an8}First <i>line</i>\n\n2\n00:00:04,000 --> 00:00:06,000\nSecond line\nwraps here\n";

        $this->assertSame("0:01 First line\n0:04 Second line wraps here", Transcript::parse($srt));
    }

    public function test_plain_lines_are_normalized_and_hours_become_minutes(): void
    {
        $this->assertSame("0:12 Welcome\n75:30 Late words\n80:00 Hours", Transcript::parse("0:12 Welcome\n\n  75:30   Late   words  \n1:20:00 Hours\n"));
    }

    public function test_crlf_and_bom(): void
    {
        $this->assertSame("0:01 One\n0:02 Two", Transcript::parse("\u{FEFF}0:01 One\r\n0:02 Two\r\n"));
        $this->assertSame('0:01 One', Transcript::parse("\u{FEFF}WEBVTT\r\n\r\n00:01.000 --> 00:02.000\r\nOne\r\n"));
        // Only a whole byte order mark is removed, never the first byte of a character such as U+FF01.
        $this->assertSame("0:01 \u{FF01}wow", Transcript::parse("\u{FEFF}0:01 \u{FF01}wow"));
        $this->assertSame("\u{FF01}", mb_substr(Transcript::parse("0:01 \u{FF01}"), 5));
    }

    public function test_seconds_and_minutes_above_59_are_refused_in_vtt_times(): void
    {
        $this->expectException(TeachingInputException::class);
        Transcript::parse("WEBVTT\n\n00:00:99.000 --> 00:01:00.000\nOne\n");
    }

    public function test_entities_decode_to_text_not_markup(): void
    {
        $text = Transcript::parse("0:01 Tom &amp; Jerry &lt;b&gt;bold&lt;/b&gt; &quot;quoted&quot;\n0:02 <script>alert(1)</script>Plain");

        $this->assertSame("0:01 Tom & Jerry <b>bold</b> \"quoted\"\n0:02 alert(1)Plain", $text);
    }

    public function test_bidi_controls_are_removed(): void
    {
        $this->assertSame('0:01 abc def', Transcript::parse("0:01 a\u{202E}bc\u{2066} d\u{200B}ef\u{202C}"));
    }

    public function test_garbage_is_refused(): void
    {
        $this->fails('This is just prose, with no times at all.', 'Line 1: write a time and the text, for example 0:12 Welcome.');
        $this->fails("<!DOCTYPE html>\n<html><body>Hi</body></html>", 'Line 1: write a time and the text, for example 0:12 Welcome.');
        $this->fails('{"a": [1, 2, 3]}', 'Line 1: write a time and the text, for example 0:12 Welcome.');
        $this->fails("WEBVTT\n\nnothing here is a cue\nnor here\nnor here", 'Line 4: this is not a time line of WebVTT or SRT.');
        $this->fails("WEBVTT\n\n00:00:01.000 --> 00:00:02.000\n\n00:00:03.000 --> 00:00:04.000\n", 'The transcript has no text with times.');
        $this->fails("0:01 <b></b>\n", 'The transcript has no text with times.');
        $this->fails("\xC3\x28 0:01 broken", 'Use plain text.');
    }

    public function test_plain_line_without_time_names_the_line(): void
    {
        $this->fails("0:01 One\n\nTwo without a time\n", 'Line 3: write a time and the text, for example 0:12 Welcome.');
        $this->fails("0:01 One\n0:75 Two\n", 'Line 2: write a time and the text, for example 0:12 Welcome.');
    }

    public function test_times_going_down_refused(): void
    {
        $this->fails("0:10 One\n0:05 Two", 'Line 2: the times must go up from line to line.');
        $this->fails("WEBVTT\n\n00:10.000 --> 00:11.000\nOne\n\n00:05.000 --> 00:06.000\nTwo", 'Line 6: the times must go up from line to line.');
        $this->assertSame("0:10 One\n0:10 Two", Transcript::parse("0:10 One\n0:10 Two"));
    }

    public function test_150000_characters_pass_one_more_is_refused(): void
    {
        $fits = '0:00 '.str_repeat('a', Transcript::MAX - 5);
        $this->assertSame(Transcript::MAX, mb_strlen((string) Transcript::parse($fits)));

        $this->fails($fits.'a', 'The transcript is too long: at most 150,000 characters.');
        $this->fails(str_repeat("0:00 a\n", 300000), 'The transcript is too long: at most 150,000 characters.');
    }

    public function test_empty_gives_null(): void
    {
        $this->assertNull(Transcript::parse(null));
        $this->assertNull(Transcript::parse(''));
        $this->assertNull(Transcript::parse(" \n\r\n "));
    }

    public function test_passages_reads_the_stored_form(): void
    {
        $this->assertSame([[1, 'One'], [62 * 60 + 3, 'Late words here']], Transcript::passages("0:01 One\nnot a passage\n62:03 Late words here"));
        $this->assertSame([], Transcript::passages(null));
    }

    public function test_a_less_than_sign_does_not_cut_a_line(): void
    {
        $vtt = "WEBVTT\n\n00:01.000 --> 00:03.000\n<v Speaker One>The groups had n<30 players</v> <c.yellow.bold>each</c> <lang en>today</lang>\n";

        $this->assertSame('0:01 The groups had n<30 players each today', Transcript::parse($vtt));
    }
}
