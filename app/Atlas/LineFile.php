<?php

namespace App\Atlas;

/** A JSON list with one entry per line (R9-15), so that it can be written and read back without holding all of it. */
final class LineFile
{
    /** @var resource */
    private $file;

    private bool $first = true;

    public function __construct(string $path)
    {
        $file = @fopen($path, 'xb');
        if ($file === false) {
            throw new BuildFailed('disk');
        }
        $this->file = $file;
        AtlasFiles::put($this->file, '[');
    }

    /** @param  list<mixed>  $entry */
    public function add(array $entry): void
    {
        AtlasFiles::put($this->file, ($this->first ? "\n" : ",\n").self::json($entry));
        $this->first = false;
    }

    public function end(): void
    {
        AtlasFiles::put($this->file, "\n]\n");
        if (! fflush($this->file) || ! fclose($this->file)) {
            throw new BuildFailed('disk');
        }
    }

    /** Broken bytes in an old title become a sign for "unknown" and do not stop the build. */
    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    /** @return \Generator<list<mixed>> */
    public static function read(string $path): \Generator
    {
        $file = @fopen($path, 'rb');
        if ($file === false || fgets($file) !== "[\n") {
            throw new BuildFailed('check');
        }
        try {
            while (($line = fgets($file)) !== false && $line !== "]\n") {
                $entry = json_decode(rtrim($line, ",\n"), true);
                if (! is_array($entry)) {
                    throw new BuildFailed('check');
                }
                yield $entry;
            }
            if ($line === false || fgets($file) !== false) {
                throw new BuildFailed('check');
            }
        } finally {
            fclose($file);
        }
    }
}
