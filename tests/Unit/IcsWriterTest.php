<?php

namespace Tests\Unit;

use App\Calendar\CalendarEntry;
use App\Calendar\IcsWriter;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/** R3-13: what the calendar writer does with text and with the calendar name. Nothing here touches the database. */
class IcsWriterTest extends TestCase
{
    private function ics(string $title, ?string $name = 'ERN: Test'): string
    {
        $entry = new CalendarEntry('x-1', $title, 'Lecture', false, CarbonImmutable::parse('2027-09-08 14:00:00', 'UTC'),
            CarbonImmutable::parse('2027-09-08 15:15:00', 'UTC'), 'Europe/Oslo', null, null);

        return (new IcsWriter)->write(collect([$entry]), $name, 'example.test');
    }

    public function test_text_values_lose_control_characters_and_keep_tabs(): void
    {
        $ics = $this->ics("A\x00B\x07C\x0BD\x0CE\x1FF\x7FG\u{0085}H\u{009F}I\tJ,K;L\\M\r\nN\rO");

        $this->assertStringContainsString("SUMMARY:ABCDEFGHI\tJ\\,K\;L\\\\M\\nN\\nO\r\n", $ics);
        $this->assertSame(0, preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', str_replace("\r\n", '', $ics)));
        $this->assertStringNotContainsString("\u{0085}", $ics);
    }

    public function test_invalid_utf8_is_replaced(): void
    {
        $ics = $this->ics("Bad \xC3\x28 bytes");

        $this->assertTrue(mb_check_encoding($ics, 'UTF-8'));
        // The broken byte is replaced; the rest of the title stays.
        $this->assertMatchesRegularExpression('/SUMMARY:Bad [^\r\n]* bytes\r\n/u', $ics);
    }

    public function test_no_calendar_name_when_none_is_given(): void
    {
        $this->assertStringNotContainsString('X-WR-CALNAME', $this->ics('Title', null));
        $this->assertStringContainsString("X-WR-CALNAME:ERN: Test\r\n", $this->ics('Title'));
    }
}
