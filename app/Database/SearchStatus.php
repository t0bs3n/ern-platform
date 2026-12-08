<?php

namespace App\Database;

use App\Database\Sources\Crossref;
use App\Database\Sources\OpenAlex;
use App\Database\Sources\PubMed;
use App\Database\Sources\Source;
use App\Models\SystemValue;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * What the nightly search (R2-16) remembers about each source, in `system_values`. The only place
 * that reads or writes the keys `db_fetch.<source>.*`. Values are short plain text: a time, a
 * number, or one of the fixed messages of the search. Never an address, a key or a person.
 */
final class SearchStatus
{
    /** The sources of the nightly search, in the order they are asked when nothing else decides. */
    public const SOURCES = ['crossref' => Crossref::class, 'openalex' => OpenAlex::class, 'pubmed' => PubMed::class];

    /** A source that has failed this many days in a row is shown on the admin overview. */
    public const WARN_AFTER_DAYS = 3;

    private static function key(string $source, string $field): string
    {
        return 'db_fetch.'.$source.'.'.$field;
    }

    public static function get(string $source, string $field): ?string
    {
        $value = SystemValue::query()->find(self::key($source, $field))?->value;

        return is_string($value) ? $value : null;
    }

    public static function put(string $source, string $field, string $value): void
    {
        SystemValue::put(self::key($source, $field), mb_substr($value, 0, 255));
    }

    public static function forget(string $source, string $field): void
    {
        SystemValue::query()->whereKey(self::key($source, $field))->delete();
    }

    public static function time(string $source, string $field): ?CarbonImmutable
    {
        $value = self::get($source, $field);
        if ($value === null) {
            return null;
        }
        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    public static function failures(string $source): int
    {
        return max(0, (int) self::get($source, 'failures'));
    }

    /** Days in a row of the source that fails most often. */
    public static function longestFailure(): int
    {
        $days = 0;
        foreach (array_keys(self::SOURCES) as $source) {
            $days = max($days, self::failures($source));
        }

        return $days;
    }

    /**
     * For the status card of the Database tab.
     *
     * @return list<array{name: string, configured: bool, lastSuccess: ?CarbonImmutable, found: ?int, error: ?string}>
     */
    public static function all(): array
    {
        $rows = [];
        foreach (self::SOURCES as $key => $class) {
            /** @var Source $source */
            $source = app($class);
            $found = self::get($key, 'last_found');
            $rows[] = [
                'name' => $source->name(),
                'configured' => $source->isConfigured(),
                'lastSuccess' => self::time($key, 'last_success'),
                'found' => $found === null ? null : (int) $found,
                'error' => self::get($key, 'last_error'),
            ];
        }

        return $rows;
    }
}
