<?php

namespace App\Atlas;

use App\Conference\AbstractReading;
use App\Database\ApaAuthors;
use App\Models\Publication;

/** The authors of a work in few words, for the lists of the atlas (R9-15): "Example", "Example and Sample", "Example et al." */
final class ShortAuthors
{
    /** From the author line of an entry. An organization stays as it is. */
    public static function ofLine(string $line): string
    {
        $line = trim($line);
        if (! str_contains($line, ',')) {
            return $line;
        }
        $authors = ApaAuthors::problem($line) === null ? ApaAuthors::names($line) : null;
        if ($authors === null) {
            // An older line in another form: only its beginning is certain.
            return Publication::firstSurname($line).(preg_match('/[;&]|\bet al\b|\b(?:and|und)\b/u', $line) === 1 ? ' et al.' : '');
        }

        return self::join(array_map(Publication::firstSurname(...), $authors['names']), $authors['more']);
    }

    /** @param  array<mixed>  $names  "Alex Example", as an ERN abstract has them */
    public static function ofNames(array $names): string
    {
        return self::join(array_values(array_filter(array_map(fn ($name) => is_string($name) ? AbstractReading::surname($name) : '', $names), fn (string $name) => $name !== '')));
    }

    /** @param  list<string>  $surnames */
    private static function join(array $surnames, bool $more = false): string
    {
        return match (true) {
            $surnames === [] => '',
            $more || count($surnames) > 2 => $surnames[0].' et al.',
            default => implode(' and ', $surnames),
        };
    }
}
