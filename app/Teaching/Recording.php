<?php

namespace App\Teaching;

/**
 * The recording of a teaching unit (R3-04): a provider and a video id, never the address that was typed.
 * The parser is strict on purpose: a fixed list of hosts over https, printable ASCII only, and nothing is
 * ever decoded (no percent-decoding, no query parsing by the framework). Everything else is refused.
 */
final readonly class Recording
{
    public const YOUTUBE = 'youtube';

    public const TWITCH = 'twitch';

    public const MESSAGE = 'Enter a link to a video on YouTube or Twitch.';

    private function __construct(public string $provider, public string $id) {}

    public static function parse(?string $address): ?self
    {
        if ($address === null) {
            return null;
        }
        $address = trim($address, ' ');
        if (preg_match('/\A[\x21-\x7E]{1,300}\z/', $address) !== 1 || preg_match('/[\\\\%#@]/', $address) === 1) {
            return null;
        }

        if (preg_match('#\Ahttps://www\.youtube\.com/watch\?(.+)\z#', $address, $m) === 1) {
            $id = self::watchId($m[1]);

            return $id === null ? null : self::fromStored(self::YOUTUBE, $id);
        }
        if (preg_match('#\Ahttps://(?:youtu\.be|www\.youtube\.com/live)/([A-Za-z0-9_-]+)(?:\?(.*))?\z#', $address, $m) === 1) {
            return self::validQuery($m[2] ?? '') ? self::fromStored(self::YOUTUBE, $m[1]) : null;
        }
        if (preg_match('#\Ahttps://www\.twitch\.tv/videos/([0-9]+)(?:\?(.*))?\z#', $address, $m) === 1) {
            return self::validQuery($m[2] ?? '') ? self::fromStored(self::TWITCH, $m[1]) : null;
        }

        return null;
    }

    /** The stored pair, checked again: null unless the id has the right shape for its provider. */
    public static function fromStored(?string $provider, ?string $id): ?self
    {
        if (! is_string($provider) || ! is_string($id)) {
            return null;
        }
        $ok = match ($provider) {
            self::YOUTUBE => preg_match('/\A[A-Za-z0-9_-]{11}\z/', $id) === 1,
            self::TWITCH => preg_match('/\A[0-9]{1,12}\z/', $id) === 1,
            default => false,
        };

        return $ok ? new self($provider, $id) : null;
    }

    public function watchUrl(int $seconds = 0): string
    {
        $seconds = max(0, $seconds);
        if ($this->provider === self::YOUTUBE) {
            return 'https://www.youtube.com/watch?v='.$this->id.($seconds > 0 ? '&t='.$seconds.'s' : '');
        }

        return 'https://www.twitch.tv/videos/'.$this->id.($seconds > 0 ? '?t='.self::twitchTime($seconds) : '');
    }

    /** The address shown back in the editor, so the team can check it is the right video. */
    public function canonicalUrl(): string
    {
        return $this->watchUrl(0);
    }

    /** The player address. The Twitch parent is the host of APP_URL, never the host of the request. */
    public function embedUrl(int $seconds = 0): string
    {
        $seconds = max(0, $seconds);
        if ($this->provider === self::YOUTUBE) {
            return 'https://www.youtube-nocookie.com/embed/'.$this->id.'?start='.$seconds;
        }

        return 'https://player.twitch.tv/?'.http_build_query([
            'video' => 'v'.$this->id,
            'parent' => (string) parse_url((string) config('app.url'), PHP_URL_HOST),
            'time' => self::twitchTime($seconds),
            'autoplay' => 'false',
        ]);
    }

    private static function twitchTime(int $seconds): string
    {
        $h = intdiv($seconds, 3600);
        $m = intdiv($seconds % 3600, 60);
        $s = $seconds % 60;

        return $h > 0 ? $h.'h'.$m.'m'.$s.'s' : ($m > 0 ? $m.'m'.$s.'s' : $s.'s');
    }

    /** The video id of a YouTube watch query: exactly one "v", and every other part must have a plain shape. */
    private static function watchId(string $query): ?string
    {
        $id = null;
        foreach (explode('&', $query) as $part) {
            if (preg_match('/\A([A-Za-z_]+)=([A-Za-z0-9_.~-]*)\z/', $part, $m) !== 1) {
                return null;
            }
            if ($m[1] === 'v') {
                if ($id !== null) {
                    return null;
                }
                $id = $m[2];
            }
        }

        return $id;
    }

    private static function validQuery(string $query): bool
    {
        if ($query === '') {
            return true;
        }
        foreach (explode('&', $query) as $part) {
            if (preg_match('/\A[A-Za-z_]+=[A-Za-z0-9_.~-]*\z/', $part) !== 1) {
                return false;
            }
        }

        return true;
    }
}
