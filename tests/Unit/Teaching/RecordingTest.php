<?php

namespace Tests\Unit\Teaching;

use App\Teaching\Recording;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R3-04: the recording address. All ids are invented. */
class RecordingTest extends TestCase
{
    private const ID = 'AbC_dEf-123';

    /** @return array<string, array{string, string, string}> */
    public static function accepted(): array
    {
        $id = self::ID;

        return [
            'watch' => ["https://www.youtube.com/watch?v=$id", 'youtube', $id],
            'watch, v not first' => ["https://www.youtube.com/watch?feature=share&v=$id", 'youtube', $id],
            'watch with extra parts' => ["https://www.youtube.com/watch?v=$id&si=abc_DEF&t=90s&list=PLabc123", 'youtube', $id],
            'short address' => ["https://youtu.be/$id", 'youtube', $id],
            'short address with si' => ["https://youtu.be/$id?si=abcDEF", 'youtube', $id],
            'live' => ["https://www.youtube.com/live/$id", 'youtube', $id],
            'live with si' => ["https://www.youtube.com/live/$id?si=x1", 'youtube', $id],
            'twitch' => ['https://www.twitch.tv/videos/123456789', 'twitch', '123456789'],
            'twitch with time' => ['https://www.twitch.tv/videos/42?t=1h2m3s', 'twitch', '42'],
            'outer spaces' => ["  https://youtu.be/$id ", 'youtube', $id],
        ];
    }

    #[DataProvider('accepted')]
    public function test_each_address_form_is_accepted(string $address, string $provider, string $id): void
    {
        $recording = Recording::parse($address);

        $this->assertNotNull($recording);
        $this->assertSame($provider, $recording->provider);
        $this->assertSame($id, $recording->id);
    }

    public function test_only_provider_and_id_are_kept(): void
    {
        $recording = Recording::parse('https://www.youtube.com/watch?v='.self::ID.'&list=PLabc&t=5s');

        $this->assertSame(['provider' => 'youtube', 'id' => self::ID], get_object_vars($recording));
        $this->assertSame('https://www.youtube.com/watch?v='.self::ID, $recording->canonicalUrl());
    }

    /** @return array<string, array{string}> */
    public static function refused(): array
    {
        $id = self::ID;

        return [
            'http' => ["http://www.youtube.com/watch?v=$id"],
            'other host' => ["https://vimeo.com/watch?v=$id"],
            'lookalike host' => ["https://www.youtube.com.example.org/watch?v=$id"],
            'lookalike youtu.be' => ["https://youtu.be.example.org/$id"],
            'user part' => ["https://x@www.youtube.com/watch?v=$id"],
            'user part twitch' => ['https://user:pw@www.twitch.tv/videos/123'],
            'backslash' => ["https://www.youtube.com/watch?v=$id\\x"],
            'percent encoded id' => ['https://www.youtube.com/watch?v=AbC%5FdEf-123'],
            'percent encoded line break' => ["https://www.youtube.com/watch?v=$id%0A"],
            'line break' => ["https://www.youtube.com/watch?v=$id\nhttps://evil.example"],
            'carriage return' => ["https://www.youtube.com/watch?v=$id\r"],
            'space inside' => ["https://www.youtube.com/watch?v=$id x"],
            'tab' => ["https://www.youtube.com/watch?v=$id\t"],
            'playlist page' => ['https://www.youtube.com/playlist?list=PLabc123'],
            'two v' => ["https://www.youtube.com/watch?v=$id&v=ZZZZZZZZZZZ"],
            'no v' => ['https://www.youtube.com/watch?list=PLabc123'],
            'javascript' => ['javascript:alert(1)'],
            'data' => ['data:text/html,<script>alert(1)</script>'],
            'protocol relative' => ["//www.youtube.com/watch?v=$id"],
            'port' => ["https://www.youtube.com:8443/watch?v=$id"],
            'fragment' => ["https://youtu.be/$id#t=5"],
            'cyrillic lookalike host' => ["https://www.youtub\u{0435}.com/watch?v=$id"],
            'no www' => ["https://youtube.com/watch?v=$id"],
            'phone host' => ["https://m.youtube.com/watch?v=$id"],
            'id of 10' => ['https://youtu.be/AbC_dEf-12'],
            'id of 12' => ['https://youtu.be/AbC_dEf-1234'],
            'id with dollar' => ['https://youtu.be/AbC_dEf-12$'],
            'id with dot' => ['https://youtu.be/AbC_dEf-12.'],
            'twitch 13 digits' => ['https://www.twitch.tv/videos/1234567890123'],
            'twitch letters' => ['https://www.twitch.tv/videos/12ab'],
            'twitch channel page' => ['https://www.twitch.tv/somechannel'],
            'extra path' => ["https://youtu.be/$id/extra"],
            'query with markup' => ["https://youtu.be/$id?x=<b>"],
            'empty' => [''],
            'only spaces' => ['   '],
            'too long' => ['https://www.youtube.com/watch?v='.self::ID.'&x='.str_repeat('a', 300)],
        ];
    }

    #[DataProvider('refused')]
    public function test_refused_addresses(string $address): void
    {
        $this->assertNull(Recording::parse($address));
    }

    public function test_null_is_refused(): void
    {
        $this->assertNull(Recording::parse(null));
    }

    public function test_watch_url_youtube(): void
    {
        $recording = Recording::fromStored('youtube', self::ID);

        $this->assertSame('https://www.youtube.com/watch?v='.self::ID, $recording->watchUrl());
        $this->assertSame('https://www.youtube.com/watch?v='.self::ID.'&t=570s', $recording->watchUrl(570));
    }

    public function test_watch_url_twitch(): void
    {
        $recording = Recording::fromStored('twitch', '123456');

        $this->assertSame('https://www.twitch.tv/videos/123456', $recording->watchUrl(0));
        $this->assertSame('https://www.twitch.tv/videos/123456?t=9m30s', $recording->watchUrl(570));
        $this->assertSame('https://www.twitch.tv/videos/123456?t=1h2m5s', $recording->watchUrl(3725));
        $this->assertSame('https://www.twitch.tv/videos/123456?t=45s', $recording->watchUrl(45));
    }

    public function test_embed_url_youtube_is_nocookie_with_start(): void
    {
        $recording = Recording::fromStored('youtube', self::ID);

        $this->assertSame('https://www.youtube-nocookie.com/embed/'.self::ID.'?start=0', $recording->embedUrl());
        $this->assertSame('https://www.youtube-nocookie.com/embed/'.self::ID.'?start=570', $recording->embedUrl(570));
    }

    public function test_embed_url_twitch_carries_the_app_url_host(): void
    {
        config(['app.url' => 'https://platform.example.org']);

        $this->assertSame(
            'https://player.twitch.tv/?video=v123456&parent=platform.example.org&time=9m30s&autoplay=false',
            Recording::fromStored('twitch', '123456')->embedUrl(570),
        );
    }

    public function test_the_twitch_parent_ignores_the_request_host(): void
    {
        config(['app.url' => 'https://platform.example.org']);
        $this->app->instance('request', Request::create('https://evil.example.net/teaching'));

        $url = Recording::fromStored('twitch', '123456')->embedUrl();

        $this->assertStringContainsString('parent=platform.example.org', $url);
        $this->assertStringNotContainsString('evil', $url);
    }

    /** @return array<string, array{?string, ?string}> */
    public static function wrongStored(): array
    {
        return [
            'seeded 10 characters' => ['youtube', 'exampleA01'],
            'unknown provider' => ['vimeo', self::ID],
            'twitch with letters' => ['twitch', 'abc'],
            'youtube with digits only 5' => ['youtube', '12345'],
            'twitch 13 digits' => ['twitch', '1234567890123'],
            'line break at the end' => ['youtube', self::ID."\n"],
            'no id' => ['youtube', null],
            'no provider' => [null, self::ID],
            'empty' => ['', ''],
        ];
    }

    #[DataProvider('wrongStored')]
    public function test_from_stored_refuses_wrong_shapes(?string $provider, ?string $id): void
    {
        $this->assertNull(Recording::fromStored($provider, $id));
    }
}
