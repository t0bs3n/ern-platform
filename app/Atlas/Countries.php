<?php

namespace App\Atlas;

/** The countries of the atlas with their places on the dotted world map (R9-01), by ISO 3166-1 code. */
final class Countries
{
    /** How many countries of authors one work can have. */
    public const MAX_PER_WORK = 20;

    /** @var array<string, array{name: string, x: float, y: float}>|null */
    private static ?array $all = null;

    /** @return list<string> */
    public static function codes(): array
    {
        return array_keys(self::all());
    }

    public static function exists(string $code): bool
    {
        return isset(self::all()[$code]);
    }

    public static function label(string $code): ?string
    {
        return self::all()[$code]['name'] ?? null;
    }

    /** @return array{float, float}|null The place on the map. */
    public static function place(string $code): ?array
    {
        $country = self::all()[$code] ?? null;

        return $country === null ? null : [$country['x'], $country['y']];
    }

    /** @return array<string, array{name: string, x: float, y: float}> */
    private static function all(): array
    {
        return self::$all ??= collect(FixedList::read('map.json')['countries'])->mapWithKeys(fn (array $country) => [
            $country['code'] => ['name' => $country['name'], 'x' => (float) $country['x'], 'y' => (float) $country['y']],
        ])->all();
    }
}
