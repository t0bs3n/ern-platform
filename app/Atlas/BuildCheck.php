<?php

namespace App\Atlas;

/**
 * Reads a finished build back before it opens (R9-15). A number that points to the wrong place would put a person under
 * the work of somebody else, so every number is looked at and the tallies must fit.
 */
final class BuildCheck
{
    /**
     * @param  array<string, mixed>  $meta
     * @param  list<int>  $publicWorks  How many works each person must have, counted by the database.
     */
    public static function run(string $build, array $meta, array $publicWorks): void
    {
        $path = fn (string $name): string => AtlasFiles::path($build, $name);
        self::that((string) @file_get_contents($path('meta.json')) === LineFile::json($meta));

        $lists = [10 => count($meta['topics']), 11 => count($meta['themes']), 13 => count($meta['countries']), 14 => count($meta['people'])];
        $tally = array_map(fn (int $size) => array_fill(0, $size, 0), $lists);
        $works = $reviewed = 0;
        foreach (LineFile::read($path('works.json')) as $work) {
            self::that(count($work) === count(AtlasBuilder::FIELDS) && isset($meta['types'][$work[7]]) && ($work[12] === -1 || isset($meta['methods'][$work[12]])));
            foreach ($lists as $field => $size) {
                foreach ($work[$field] as $place) {
                    self::that(isset($tally[$field][$place]));
                    $tally[$field][$place]++;
                }
            }
            $works++;
            $reviewed += $work[8];
        }
        self::that($works === $meta['counts']['works'] && $reviewed === $meta['counts']['reviewed']);
        self::that($tally[10] === array_column($meta['topics'], 4) && $tally[13] === array_column($meta['countries'], 4));
        self::that($tally[14] === $publicWorks && ($publicWorks === [] || min($publicWorks) >= People::MIN_WORKS));

        $linked = 0;
        foreach (LineFile::read($path('links.json')) as $links) {
            self::that(count($links) === 2 && count($links[1]) <= WorkLinks::MAX_SIMILAR);
            foreach ([...$links[0], ...$links[1]] as $to) {
                self::that(is_int($to) && $to >= 0 && $to < $works && $to !== $linked);
            }
            $linked++;
        }
        self::that($linked === $works);

        foreach (AtlasFiles::NAMES as $name) {
            self::that(@hash_file('sha256', $path($name)) === @hash_file('sha256', 'compress.zlib://'.$path($name.'.gz')));
        }
    }

    private static function that(bool $fits): void
    {
        if (! $fits) {
            throw new BuildFailed('check');
        }
    }
}
