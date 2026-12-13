<?php

namespace App\Conference;

use App\Models\Submission;

/**
 * The word count of an abstract (R5-02), the same rule as the mockup's `subWords()`: the six sections and the references, each
 * trimmed and split on runs of white space. One class for the form, the preview and the tests. White space is what JavaScript's
 * `\s` means (it includes the no-break space, the ideographic space and U+FEFF, and not U+0085), so a count here equals the
 * count of the script on the page.
 */
final class WordCount
{
    private const SPACE = '[\t\n\x{0B}\f\r \x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]';

    public static function text(?string $text): int
    {
        $trimmed = preg_replace('/\A'.self::SPACE.'+|'.self::SPACE.'+\z/u', '', (string) $text);
        if ($trimmed === null || $trimmed === '') {
            return 0;
        }

        return count(preg_split('/'.self::SPACE.'+/u', $trimmed) ?: []);
    }

    /**
     * @param  array<int|string, ?string>  $sectionTexts
     */
    public static function of(array $sectionTexts, ?string $references): int
    {
        $sum = self::text($references);
        foreach ($sectionTexts as $text) {
            $sum += self::text($text);
        }

        return $sum;
    }

    public static function forSubmission(Submission $submission): int
    {
        $texts = [];
        foreach ($submission->sections ?? [] as $row) {
            $texts[] = is_array($row) ? (string) ($row['text'] ?? '') : '';
        }

        return self::of($texts, $submission->reference_list);
    }
}
