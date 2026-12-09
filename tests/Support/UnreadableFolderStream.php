<?php

namespace Tests\Support;

/**
 * A stream wrapper for tests that stands for a folder or file that exists but cannot be read (a permission problem).
 * The tests run as a user who can read everything, so chmod cannot make this happen. Register it as "unreadable".
 * Mode "folder": the folder exists but cannot be listed. Mode "file": the folder lists one month file that cannot be opened.
 */
final class UnreadableFolderStream
{
    public static string $mode = 'folder';

    /** @var resource|null */
    public $context;

    private int $position = 0;

    public static function register(string $mode): void
    {
        self::$mode = $mode;
        if (! in_array('unreadable', stream_get_wrappers(), true)) {
            stream_wrapper_register('unreadable', self::class);
        }
    }

    public static function unregister(): void
    {
        if (in_array('unreadable', stream_get_wrappers(), true)) {
            stream_wrapper_unregister('unreadable');
        }
    }

    /** @return array<string, int> */
    public function url_stat(string $path, int $flags): array|false
    {
        $isFile = str_ends_with($path, '.txt');

        return ['mode' => $isFile ? 0100000 : 040000, 'size' => 10, 'mtime' => 0, 'ctime' => 0, 'atime' => 0];
    }

    public function dir_opendir(string $path, int $options): bool
    {
        $this->position = 0;

        return self::$mode === 'file';
    }

    public function dir_readdir(): string|false
    {
        return $this->position++ === 0 ? 'withdrawals-2026-12.txt' : false;
    }

    public function dir_closedir(): bool
    {
        return true;
    }

    public function dir_rewinddir(): bool
    {
        $this->position = 0;

        return true;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        return false;
    }
}
