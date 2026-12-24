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

    /**
     * The codes a person typed: "de, KR; us". Capitals do not matter, a repeat counts once.
     *
     * @return array{codes: list<string>, unknown: list<string>}
     */
    public static function parse(string $text): array
    {
        $parts = preg_split('/[\s,;]+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if ($parts === false) {
            // Broken bytes are not "no countries": that would empty the saved ones.
            return ['codes' => [], 'unknown' => ['?']];
        }
        $typed = array_values(array_unique(array_map(mb_strtoupper(...), $parts)));

        return [
            'codes' => array_values(array_filter($typed, self::exists(...))),
            'unknown' => array_values(array_filter($typed, fn (string $code) => ! self::exists($code))),
        ];
    }

    /** @return array{float, float}|null The place on the map. */
    public static function place(string $code): ?array
    {
        $country = self::all()[$code] ?? null;

        return $country === null ? null : [$country['x'], $country['y']];
    }

    /** @return array{map: array<string, mixed>, dots: list<array{float, float}>} The dotted map itself. */
    public static function map(): array
    {
        $list = FixedList::read('map.json');

        return ['map' => $list['map'], 'dots' => $list['dots']];
    }

    /** @return array<string, array{name: string, x: float, y: float}> */
    private static function all(): array
    {
        return self::$all ??= collect(FixedList::read('map.json')['countries'])->mapWithKeys(fn (array $country) => [
            $country['code'] => ['name' => $country['name'], 'x' => (float) $country['x'], 'y' => (float) $country['y']],
        ])->all();
    }
}
