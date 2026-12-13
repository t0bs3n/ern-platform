<?php

namespace Tests\Support;

/** A small structural check of a calendar file (RFC 5545), used by the calendar file tests. */
trait ChecksIcs
{
    protected function assertValidIcs(string $ics): void
    {
        $this->assertStringEndsWith("\r\n", $ics);
        $this->assertStringNotContainsString("\n", str_replace("\r\n", '', $ics), 'A line break that is not CRLF.');
        $this->assertSame(0, preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $ics), 'A control character.');

        $physical = explode("\r\n", substr($ics, 0, -2));
        foreach ($physical as $line) {
            $this->assertLessThanOrEqual(75, strlen($line), 'A line over 75 octets: '.$line);
            $this->assertTrue(mb_check_encoding($line, 'UTF-8'), 'A line that is not valid UTF-8 (a character was split).');
        }

        $lines = [];
        foreach ($physical as $line) {
            if (str_starts_with($line, ' ') && $lines !== []) {
                $lines[count($lines) - 1] .= substr($line, 1);
            } else {
                $lines[] = $line;
            }
        }
        foreach ($lines as $line) {
            $this->assertMatchesRegularExpression('/^[A-Z-]+(;[A-Z-]+=[^:;]+)*:/', $line);
        }

        $stack = [];
        foreach ($lines as $line) {
            if (str_starts_with($line, 'BEGIN:')) {
                $stack[] = substr($line, 6);
            } elseif (str_starts_with($line, 'END:')) {
                $this->assertSame(array_pop($stack), substr($line, 4), 'BEGIN and END do not match.');
            }
        }
        $this->assertSame([], $stack);
        $this->assertSame('BEGIN:VCALENDAR', $lines[0]);
        $this->assertSame('END:VCALENDAR', end($lines));

        $events = [];
        $current = null;
        $zones = [];
        $used = [];
        foreach ($lines as $line) {
            if ($line === 'BEGIN:VEVENT') {
                $current = [];
            } elseif ($line === 'END:VEVENT') {
                $events[] = $current;
                $current = null;
            } elseif ($current !== null) {
                $current[] = $line;
            }
            if (str_starts_with($line, 'TZID:')) {
                $zones[] = substr($line, 5);
            }
            if (preg_match('/^DT(?:START|END);TZID=([^:]+):/', $line, $m)) {
                $used[] = $m[1];
            }
        }
        foreach ($events as $event) {
            foreach (['UID', 'DTSTAMP', 'DTSTART', 'DTEND', 'SUMMARY'] as $name) {
                $count = count(array_filter($event, fn (string $line) => preg_match('/^'.$name.'[;:]/', $line) === 1));
                $this->assertSame(1, $count, 'Each event has exactly one '.$name.'.');
            }
        }
        foreach (array_unique($used) as $zone) {
            $this->assertContains($zone, $zones, 'A TZID without a VTIMEZONE.');
        }
    }

    /** The unfolded content lines of a file. @return list<string> */
    protected function icsLines(string $ics): array
    {
        return explode("\r\n", rtrim(str_replace("\r\n ", '', $ics), "\r\n"));
    }
}
