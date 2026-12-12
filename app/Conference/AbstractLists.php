<?php

namespace App\Conference;

/**
 * The stored lists of an abstract (R4-03): sections, authors, keywords and references. Pure helpers: they
 * clean what was typed and say whether it fits. The wording of a validation message belongs to the editor
 * (R4-04) and the import (R4-08); the model does not check limits on save. Lengths count characters.
 */
final class AbstractLists
{
    public const MAX_SECTIONS = 10;

    public const MAX_HEADING = 120;

    public const MAX_SECTION_TEXT = 6000;

    public const MAX_AUTHORS = 30;

    public const MAX_AUTHOR = 120;

    public const MAX_KEYWORDS = 10;

    public const MAX_KEYWORD = 60;

    public const MAX_REFERENCES = 80;

    public const MAX_REFERENCE = 1000;

    /**
     * Rows of heading and text: both trimmed, line ends made "\n", three or more line breaks made two. Rows
     * without text are dropped. A row with an empty heading after another row is joined to the row before
     * as a new paragraph; an empty heading first is kept. (The printed books split some abstracts into many
     * paragraphs, most without a heading.)
     *
     * @param  array<int|string, mixed>  $rows
     * @return list<array{heading: string, text: string}>
     */
    public static function sections(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $heading = self::tidy($row['heading'] ?? '');
            $text = self::tidy($row['text'] ?? '');
            if ($text === '') {
                continue;
            }
            if ($heading === '' && $out !== []) {
                $out[count($out) - 1]['text'] .= "\n\n".$text;

                continue;
            }
            $out[] = ['heading' => $heading, 'text' => $text];
        }

        return $out;
    }

    /**
     * One name per line, or a list.
     *
     * @param  string|array<int|string, mixed>  $names
     * @return list<string>
     */
    public static function names(string|array $names): array
    {
        return self::lines($names);
    }

    /**
     * Separated by commas, or a list; empty items and doubles (any case) dropped; the order is kept.
     *
     * @param  string|array<int|string, mixed>  $keywords
     * @return list<string>
     */
    public static function keywords(string|array $keywords): array
    {
        $items = is_array($keywords) ? $keywords : explode(',', $keywords);
        $out = [];
        $seen = [];
        foreach ($items as $item) {
            if (! is_scalar($item)) {
                continue;
            }
            $item = trim((string) $item);
            $key = mb_strtolower($item);
            if ($item === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $item;
        }

        return $out;
    }

    /**
     * One reference per line, or a list.
     *
     * @param  string|array<int|string, mixed>  $references
     * @return list<string>
     */
    public static function references(string|array $references): array
    {
        return self::lines($references);
    }

    /** @param  array<int|string, mixed>  $sections  As returned by sections(). */
    public static function sectionsFit(array $sections): bool
    {
        if (count($sections) > self::MAX_SECTIONS) {
            return false;
        }
        foreach ($sections as $section) {
            if (! is_array($section) || ! is_string($section['heading'] ?? null) || ! is_string($section['text'] ?? null)
                || mb_strlen($section['heading']) > self::MAX_HEADING || mb_strlen($section['text']) > self::MAX_SECTION_TEXT) {
                return false;
            }
        }

        return true;
    }

    /** @param  array<int|string, mixed>  $names */
    public static function namesFit(array $names): bool
    {
        return self::itemsFit($names, self::MAX_AUTHORS, self::MAX_AUTHOR);
    }

    /** @param  array<int|string, mixed>  $keywords */
    public static function keywordsFit(array $keywords): bool
    {
        return self::itemsFit($keywords, self::MAX_KEYWORDS, self::MAX_KEYWORD);
    }

    /** @param  array<int|string, mixed>  $references */
    public static function referencesFit(array $references): bool
    {
        return self::itemsFit($references, self::MAX_REFERENCES, self::MAX_REFERENCE);
    }

    /** @param  array<int|string, mixed>  $items */
    private static function itemsFit(array $items, int $maxCount, int $maxLength): bool
    {
        if (count($items) > $maxCount) {
            return false;
        }
        foreach ($items as $item) {
            if (! is_string($item) || mb_strlen($item) > $maxLength) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  string|array<int|string, mixed>  $items
     * @return list<string>
     */
    private static function lines(string|array $items): array
    {
        $items = is_array($items) ? $items : explode("\n", str_replace(["\r\n", "\r"], "\n", $items));
        $out = [];
        foreach ($items as $item) {
            if (! is_scalar($item)) {
                continue;
            }
            $item = trim((string) $item);
            if ($item !== '') {
                $out[] = $item;
            }
        }

        return $out;
    }

    private static function tidy(mixed $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", (string) $text);

        return trim(preg_replace("/\n{3,}/", "\n\n", trim($text)) ?? $text);
    }
}
