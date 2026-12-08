<?php

namespace App\Teaching;

/**
 * The line fields of a teaching unit (outcomes, questions): one item per line, empty lines dropped,
 * at most 10 lines of 300 characters. The wording of a validation message belongs to the editor.
 */
final class Lines
{
    public const MAX_LINES = 10;

    public const MAX_LENGTH = 300;

    /** @return list<string> */
    public static function split(?string $text): array
    {
        if ($text === null) {
            return [];
        }
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        return self::clean(explode("\n", $text));
    }

    /** @param  array<int|string, mixed>  $lines */
    public static function join(array $lines): string
    {
        return implode("\n", self::clean($lines));
    }

    /**
     * @param  array<int|string, mixed>  $lines
     * @param  int  $maxLines  The unit editor allows 10; the questions of a series lecture allow 5 (R3-11).
     */
    public static function fits(array $lines, int $maxLines = self::MAX_LINES): bool
    {
        $lines = self::clean($lines);
        if (count($lines) > $maxLines) {
            return false;
        }
        foreach ($lines as $line) {
            if (mb_strlen($line) > self::MAX_LENGTH) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<int|string, mixed>  $lines
     * @return list<string>
     */
    private static function clean(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            $line = trim((string) $line);
            if ($line !== '') {
                $out[] = $line;
            }
        }

        return $out;
    }
}
