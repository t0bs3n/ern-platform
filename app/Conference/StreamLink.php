<?php

namespace App\Conference;

use App\Teaching\Recording;

/**
 * The public stream a program session may link (R4-11, decided by Tobi on 12 December 2026): an https address of YouTube,
 * Twitch or the ERN Live page, and nothing else. Meeting links (Zoom, Teams and the like, or any address with a passcode)
 * never go on the site. The check is as strict as Recording::parse (printable ASCII, a fixed list of hosts, no decoding),
 * and the address that is stored is the one this class builds, never the one that was typed.
 */
final class StreamLink
{
    public const MEETING_MESSAGE = 'Only public stream links. Meeting links go to registered people from the host.';

    public const MESSAGE = 'Enter a link to a YouTube or Twitch stream, or to the ERN Live page.';

    /** Hosts of meeting tools. A longer host that ends in one of them (us02web.zoom.us) counts too. */
    private const MEETING_HOSTS = [
        'zoom.us', 'zoom.com', 'zoomgov.com', 'teams.microsoft.com', 'teams.live.com', 'meet.google.com', 'webex.com',
        'whereby.com', 'gotomeeting.com', 'goto.com', 'bluejeans.com', 'meet.jit.si', 'jitsi.org', 'discord.com', 'discord.gg',
        'skype.com', 'join.me', 'chime.aws', 'bigbluebutton.org', 'slack.com',
    ];

    /** The address to store, or null when the text is not an accepted stream link. */
    public static function parse(?string $address): ?string
    {
        if ($address === null) {
            return null;
        }
        $address = trim($address, ' ');
        if (self::isMeeting($address)) {
            return null;
        }

        $recording = Recording::parse($address);
        if ($recording !== null) {
            return $recording->canonicalUrl();
        }
        if (preg_match('/\A[\x21-\x7E]{1,300}\z/', $address) !== 1 || preg_match('/[\\\\%#@?]/', $address) === 1) {
            return null;
        }
        // A channel on Twitch (a stream that is on now), not a reserved page of the site.
        if (preg_match('#\Ahttps://www\.twitch\.tv/([A-Za-z0-9_]{4,25})/?\z#', $address, $m) === 1
            && ! in_array(strtolower($m[1]), ['videos', 'directory', 'settings', 'downloads', 'turbo', 'jobs', 'store'], true)) {
            return 'https://www.twitch.tv/'.$m[1];
        }
        // The live page of a YouTube channel.
        if (preg_match('#\Ahttps://www\.youtube\.com/channel/(UC[A-Za-z0-9_-]{22})/live/?\z#', $address, $m) === 1) {
            return 'https://www.youtube.com/channel/'.$m[1].'/live';
        }
        // The ERN Live page: the host of the platform's own address.
        $own = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        if ($own !== '' && preg_match('#\Ahttps://([A-Za-z0-9.-]+)/live/?\z#', $address, $m) === 1 && strtolower($m[1]) === $own) {
            return 'https://'.$own.'/live';
        }

        return null;
    }

    /** The message for a refused address: the meeting message for a meeting link, else the general one. */
    public static function refusal(?string $address): string
    {
        return self::isMeeting(trim((string) $address)) ? self::MEETING_MESSAGE : self::MESSAGE;
    }

    /** A meeting tool's host, or any address that carries a passcode. */
    public static function isMeeting(string $address): bool
    {
        if (preg_match('/(?:^|[?&;\/])(?:pwd|passcode|password|pass|pw|token)=|passcode|password/i', $address) === 1) {
            return true;
        }
        $host = strtolower((string) parse_url($address, PHP_URL_HOST));
        foreach (self::MEETING_HOSTS as $meeting) {
            if ($host === $meeting || str_ends_with($host, '.'.$meeting)) {
                return true;
            }
        }

        return false;
    }
}
