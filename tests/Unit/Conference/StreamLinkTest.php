<?php

namespace Tests\Unit\Conference;

use App\Conference\StreamLink;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R4-11: the public stream link of a session. Only https YouTube, Twitch and ERN Live; meeting links never. */
class StreamLinkTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://staging.example.test']);
    }

    /** @return array<string, array{string, string}> */
    public static function accepted(): array
    {
        return [
            'youtube watch' => ['https://www.youtube.com/watch?v=abcdefghijk', 'https://www.youtube.com/watch?v=abcdefghijk'],
            'youtube live' => ['https://www.youtube.com/live/abcdefghijk', 'https://www.youtube.com/watch?v=abcdefghijk'],
            'youtu.be' => ['https://youtu.be/abcdefghijk', 'https://www.youtube.com/watch?v=abcdefghijk'],
            'twitch video' => ['https://www.twitch.tv/videos/123456', 'https://www.twitch.tv/videos/123456'],
            'twitch channel' => ['https://www.twitch.tv/ernexample', 'https://www.twitch.tv/ernexample'],
            'twitch channel with slash' => ['  https://www.twitch.tv/ernexample/ ', 'https://www.twitch.tv/ernexample'],
            'youtube channel live' => ['https://www.youtube.com/channel/UCabcdefghijklmnopqrstuv/live', 'https://www.youtube.com/channel/UCabcdefghijklmnopqrstuv/live'],
            'ern live' => ['https://staging.example.test/live', 'https://staging.example.test/live'],
        ];
    }

    #[DataProvider('accepted')]
    public function test_accepted_addresses_are_stored_in_their_plain_form(string $typed, string $stored): void
    {
        $this->assertSame($stored, StreamLink::parse($typed));
    }

    /** @return array<string, array{string}> */
    public static function meetings(): array
    {
        return [
            ['https://zoom.us/j/123456789'],
            ['https://us02web.zoom.us/j/123456789?pwd=abc123'],
            ['https://teams.microsoft.com/l/meetup-join/abc'],
            ['https://meet.google.com/abc-defg-hij'],
            ['https://example.webex.com/meet/room'],
            ['https://www.youtube.com/watch?v=abcdefghijk&pwd=secret'],
            ['https://www.twitch.tv/videos/123456?passcode=1'],
            ['https://staging.example.test/live?password=x'],
        ];
    }

    #[DataProvider('meetings')]
    public function test_meeting_links_are_refused_with_the_meeting_message(string $typed): void
    {
        $this->assertNull(StreamLink::parse($typed));
        $this->assertSame('Only public stream links. Meeting links go to registered people from the host.', StreamLink::refusal($typed));
    }

    /** @return array<string, array{string}> */
    public static function others(): array
    {
        return [
            'http' => ['http://www.youtube.com/watch?v=abcdefghijk'],
            'other host' => ['https://example.org/live'],
            'ern live on another host' => ['https://evil.example.test/live'],
            'lookalike host' => ['https://www.youtube.com.evil.test/watch?v=abcdefghijk'],
            'user part' => ['https://user@www.youtube.com/watch?v=abcdefghijk'],
            'fragment' => ['https://www.twitch.tv/ernexample#x'],
            'twitch reserved page' => ['https://www.twitch.tv/directory'],
            'twitch videos root' => ['https://www.twitch.tv/videos'],
            'ern live subpage' => ['https://staging.example.test/live/x'],
            'javascript' => ['javascript:alert(1)'],
            'not an address' => ['watch it online'],
            'non ASCII' => ["https://www.twitch.tv/ern\u{e9}xample"],
        ];
    }

    #[DataProvider('others')]
    public function test_other_addresses_are_refused_with_the_general_message(string $typed): void
    {
        $this->assertNull(StreamLink::parse($typed));
        $this->assertSame('Enter a link to a YouTube or Twitch stream, or to the ERN Live page.', StreamLink::refusal($typed));
    }

    public function test_nothing_is_nothing(): void
    {
        $this->assertNull(StreamLink::parse(null));
        $this->assertNull(StreamLink::parse(''));
    }
}
