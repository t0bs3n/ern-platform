<?php

namespace App\Support;

/**
 * The PHP limits the platform needs, and whether this web request has enough (R4-38).
 * The values come from ini_get unless a test hands in its own.
 */
class PhpLimits
{
    /** What the platform needs, as written in public/.user.ini. */
    public const NEEDED = [
        'upload_max_filesize' => '41M',
        'post_max_size' => '42M',
        'max_input_time' => '300',
        'memory_limit' => '256M',
    ];

    /** @param  array<string, string|false>|null  $actual  Setting name to value, or null to ask PHP. */
    public function __construct(private ?array $actual = null) {}

    /** @return list<array{name: string, actual: string, needed: string, enough: bool}> */
    public function rows(): array
    {
        $rows = [];
        foreach (self::NEEDED as $name => $needed) {
            $value = $this->actual[$name] ?? ($this->actual === null ? ini_get($name) : false);
            $value = $value === false ? '' : trim((string) $value);
            if ($name === 'max_input_time' && $value === '-1') {
                // PHP reads -1 here as "use max_execution_time", where 0 means no limit.
                $execution = $this->actual['max_execution_time'] ?? ($this->actual === null ? ini_get('max_execution_time') : false);
                $execution = $execution === false ? '' : trim((string) $execution);
                $rows[] = ['name' => $name, 'actual' => '-1 (max_execution_time '.($execution === '' ? 'unknown' : $execution).')', 'needed' => $needed, 'enough' => self::enough($execution, $needed, true)];

                continue;
            }
            $rows[] = ['name' => $name, 'actual' => $value === '' ? 'unknown' : $value, 'needed' => $needed, 'enough' => self::enough($value, $needed, in_array($name, self::ZERO_IS_UNLIMITED, true))];
        }

        return $rows;
    }

    /** For these two settings PHP reads 0 as no limit. */
    public const ZERO_IS_UNLIMITED = ['post_max_size', 'max_input_time'];

    /** Is the value at least as large as the needed one? -1 (and 0 where PHP says so) means no limit; an empty or unreadable value is too low. */
    public static function enough(string $value, string $needed, bool $zeroIsUnlimited = false): bool
    {
        $have = self::bytes($value);
        if ($zeroIsUnlimited && $have === 0) {
            return true;
        }
        if ($have === null) {
            return false;
        }

        return $have === -1 || $have >= (self::bytes($needed) ?? PHP_INT_MAX);
    }

    /** Bytes of a PHP shorthand value (K, M, G), -1 for no limit, null if it cannot be read. */
    public static function bytes(string $value): ?int
    {
        $value = strtoupper(trim($value));
        if (! preg_match('/^(-?\d+)\s*([KMG]?)B?$/', $value, $m)) {
            return null;
        }
        $number = (int) $m[1];
        if ($number < 0) {
            return -1;
        }

        return $number * match ($m[2]) {
            'K' => 1024,
            'M' => 1024 ** 2,
            'G' => 1024 ** 3,
            default => 1,
        };
    }
}
