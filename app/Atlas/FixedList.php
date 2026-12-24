<?php

namespace App\Atlas;

use Illuminate\Support\Facades\File;

/** Reads the fixed lists of the atlas (R9-01), each file once per process: they change only with a new upload. */
final class FixedList
{
    /** @var array<string, array<string, mixed>> */
    private static array $read = [];

    /** @return array<string, mixed> */
    public static function read(string $file): array
    {
        return self::$read[$file] ??= File::json(resource_path('atlas/'.$file), JSON_THROW_ON_ERROR);
    }
}
