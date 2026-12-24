<?php

namespace App\Atlas;

/** The seven methods of the atlas (R9-01). A work has one of them or none ("not known"). */
final class Methods
{
    /** @return list<string> */
    public static function keys(): array
    {
        return array_column(FixedList::read('topics.json')['methods'], 'key');
    }

    public static function exists(string $key): bool
    {
        return self::find($key) !== null;
    }

    /** For example "Survey and statistics". */
    public static function label(string $key): ?string
    {
        return self::find($key)['name'] ?? null;
    }

    /** For narrow places, for example "Surveys". */
    public static function short(string $key): ?string
    {
        return self::find($key)['short'] ?? null;
    }

    /** Inside a sentence, for example "with surveys". */
    public static function phrase(string $key): ?string
    {
        return self::find($key)['phrase'] ?? null;
    }

    /** @return array{key: string, name: string, short: string, phrase: string}|null */
    private static function find(string $key): ?array
    {
        return collect(FixedList::read('topics.json')['methods'])->firstWhere('key', $key);
    }
}
