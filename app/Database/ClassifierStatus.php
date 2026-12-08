<?php

namespace App\Database;

use App\Models\SystemValue;

/**
 * What the article check (R2-18) remembers, in `system_values`. The only place that reads or
 * writes the keys `classifier.*`. Values are a date, a number, a time or one fixed message.
 */
final class ClassifierStatus
{
    private static function get(string $field): ?string
    {
        $value = SystemValue::query()->find('classifier.'.$field)?->value;

        return is_string($value) ? $value : null;
    }

    private static function put(string $field, string $value): void
    {
        SystemValue::put('classifier.'.$field, mb_substr($value, 0, 255));
    }

    /** Requests sent today (UTC). A new day starts at 0. */
    public static function callsToday(): int
    {
        return self::get('day') === now('UTC')->toDateString() ? max(0, (int) self::get('calls')) : 0;
    }

    public static function countCall(): void
    {
        $today = now('UTC')->toDateString();
        $calls = self::callsToday() + 1;
        self::put('day', $today);
        self::put('calls', (string) $calls);
    }

    public static function lastError(): ?string
    {
        return self::get('last_error');
    }

    public static function setError(?string $error): void
    {
        if ($error === null) {
            SystemValue::query()->whereKey('classifier.last_error')->delete();
        } else {
            self::put('last_error', $error);
        }
    }

    public static function markRun(): void
    {
        self::put('last_run', now('UTC')->toIso8601String());
    }

    /**
     * For the Database tab.
     *
     * @return array{enabled: bool, calls: int, limit: int, error: ?string}
     */
    public static function forAdmin(): array
    {
        return [
            'enabled' => Classifier::enabled(),
            'calls' => self::callsToday(),
            'limit' => Classifier::dailyLimit(),
            'error' => self::lastError(),
        ];
    }
}
