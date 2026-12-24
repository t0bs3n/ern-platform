<?php

namespace App\Atlas;

/**
 * The 20 topics of esports research and the themes below them (R9-01). The database and shared addresses hold the
 * keys, never the names, so a name can be reworded. A key never changes.
 */
final class Topics
{
    /** How many topics and themes one work can have. */
    public const MAX_PER_WORK = 3;

    public const MAX_THEMES_PER_WORK = 12;

    /**
     * The six topics the database had before (the column `topic`), each as a group of new ones. Saved searches and feed
     * addresses keep the earlier names and find these.
     */
    public const EARLIER = [
        'Business and management' => ['marketing-and-sponsors', 'business-and-economics', 'careers-and-work', 'events-and-places'],
        'Health and performance' => ['health-and-exercise', 'cognition-and-performance', 'teams-and-coaching'],
        'Law and governance' => ['law-and-regulation', 'integrity', 'governance-and-politics'],
        'Media and culture' => ['audiences-and-streaming', 'gender-and-inclusion', 'toxicity', 'community-and-culture'],
        'Methods and foundations' => ['is-it-a-sport', 'education', 'analytics-and-ai', 'technology-and-design'],
        'Psychology' => ['mental-health', 'disorder-and-gambling', 'cognition-and-performance'],
    ];

    /** @var array<string, array{name: string, short: string, about: string, themes: list<string>}>|null */
    private static ?array $topics = null;

    /** @var array<string, array{name: string, topic: ?string}>|null */
    private static ?array $themes = null;

    /** @var array<string, string> The keys of the pre-alpha, before the change to US spelling. */
    private static array $earlierKeys = [];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::topics());
    }

    public static function exists(string $key): bool
    {
        return isset(self::topics()[$key]);
    }

    /** The full name, for example "Mental health, stress and well-being". */
    public static function label(string $key): ?string
    {
        return self::topics()[$key]['name'] ?? null;
    }

    /** The name for narrow places, for example "Mental health". */
    public static function short(string $key): ?string
    {
        return self::topics()[$key]['short'] ?? null;
    }

    /** One sentence on what belongs to the topic. */
    public static function about(string $key): ?string
    {
        return self::topics()[$key]['about'] ?? null;
    }

    /** @return list<string> The keys of the themes below a topic. */
    public static function themesOf(string $key): array
    {
        return self::topics()[$key]['themes'] ?? [];
    }

    /** @return list<string> */
    public static function themeKeys(): array
    {
        return array_keys(self::themes());
    }

    public static function themeExists(string $key): bool
    {
        return isset(self::themes()[$key]);
    }

    public static function themeLabel(string $key): ?string
    {
        return self::themes()[$key]['name'] ?? null;
    }

    /** The topic a theme stands under; null for games and genres, and for an unknown theme. */
    public static function topicOfTheme(string $key): ?string
    {
        return self::themes()[$key]['topic'] ?? null;
    }

    /** The key of today for a key from a shared address of the pre-alpha. */
    public static function themeByEarlierKey(string $key): ?string
    {
        self::themes();

        return self::$earlierKeys[$key] ?? null;
    }

    /** @return array<string, string> Every key of the pre-alpha that has changed, with the key of today. */
    public static function earlierThemeKeys(): array
    {
        self::themes();

        return self::$earlierKeys;
    }

    /** @return list<array{width: int, height: int, topics: array<string, array{float, float, float}>}> The places of the circles, wide and narrow. */
    public static function layouts(): array
    {
        return FixedList::read('map.json')['layouts'];
    }

    /** @return list<string> The new topics that one of the six earlier topics stands for. */
    public static function ofEarlier(string $name): array
    {
        return self::EARLIER[$name] ?? [];
    }

    /** @return array<string, array{name: string, short: string, about: string, themes: list<string>}> */
    private static function topics(): array
    {
        return self::$topics ??= collect(FixedList::read('topics.json')['topics'])->mapWithKeys(fn (array $topic) => [$topic['key'] => [
            'name' => $topic['name'], 'short' => $topic['short'], 'about' => $topic['about'], 'themes' => array_column($topic['themes'], 'key'),
        ]])->all();
    }

    /** @return array<string, array{name: string, topic: ?string}> */
    private static function themes(): array
    {
        if (self::$themes !== null) {
            return self::$themes;
        }
        $list = FixedList::read('topics.json');
        $themes = [];
        foreach ([...$list['topics'], ['key' => null, 'themes' => $list['themes_without_topic']]] as $topic) {
            foreach ($topic['themes'] as $theme) {
                $themes[$theme['key']] = ['name' => $theme['name'], 'topic' => $topic['key']];
                if (isset($theme['earlier'])) {
                    self::$earlierKeys[$theme['earlier']] = $theme['key'];
                }
            }
        }

        return self::$themes = $themes;
    }
}
