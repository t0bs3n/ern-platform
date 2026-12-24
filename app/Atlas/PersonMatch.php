<?php

namespace App\Atlas;

use App\Models\Researcher;
use Illuminate\Support\Str;
use Normalizer;

/**
 * Are two researchers the same person (R9-08)? Works on names only, without the database.
 *
 * `same` needs the same key or the same ORCID: a name alone never makes two people one. `perhaps` is generous on purpose:
 * a new person who is perhaps somebody who objected stays hidden until a person has looked.
 *
 * Known limits: names in other scripts than Latin and Cyrillic are not recognized in Latin letters, and Cyrillic ones
 * not in every spelling. Neither is an article that is written together with the name on one side and missing on the
 * other. There only the key and the ORCID help.
 */
final class PersonMatch
{
    public const SAME = 'same';

    public const PERHAPS = 'perhaps';

    public const DIFFERENT = 'different';

    /** Small words before a family name, as `fold()` writes them. */
    private const PARTICLES = [
        'van', 'von', 'der', 'den', 'de', 'del', 'della', 'da', 'das', 'do', 'dos', 'di', 'du', 'la', 'le', 'ten', 'ter', 'te',
        'zu', 'zum', 'zur', 'af', 'av', 'al', 'el', 'bin', 'ibn', 'ben', 'y', 'e',
    ];

    private const SUFFIXES = ['jr', 'sr', 'ii', 'iii', 'iv'];

    /** How some languages write their letters without accents. */
    private const WRITTEN_OUT = ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ø' => 'oe', 'å' => 'aa', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue', 'Ø' => 'Oe', 'Å' => 'Aa'];

    /** Cyrillic letters the way names are mostly written in Latin letters. The rest does Str::ascii(). */
    private const CYRILLIC = ['щ' => 'shch', 'х' => 'kh', 'ю' => 'yu', 'я' => 'ya', 'ж' => 'zh', 'ц' => 'ts'];

    /** The same answer in both directions. */
    public static function compare(Researcher $a, Researcher $b): string
    {
        foreach (['literature_key', 'orcid'] as $id) {
            if (filled($a->{$id}) && $a->{$id} === $b->{$id}) {
                return self::SAME;
            }
        }

        // Müllfeld fits Mullfeld and Muellfeld.
        foreach ([false, true] as $outA) {
            foreach ([false, true] as $outB) {
                if (self::fits(self::parts((string) $a->name, (string) $a->family_name, $outA), self::parts((string) $b->name, (string) $b->family_name, $outB))) {
                    return self::PERHAPS;
                }
            }
        }

        return self::DIFFERENT;
    }

    /** Family name and first initial: "example a". */
    public static function matchName(string $name, string $familyName): string
    {
        $parts = self::parts($name, $familyName);
        $initial = self::initial($parts['given']);

        return rtrim(mb_substr(implode(' ', $parts['family']).($initial === '' ? '' : ' '.$initial), 0, 150));
    }

    /** Small letters without accents, one space between the words. Letters of other scripts than Latin, Greek and Cyrillic stay. */
    public static function fold(string $text): string
    {
        if (! mb_check_encoding($text, 'UTF-8')) {
            return '';
        }
        $text = (string) preg_replace(['/[\x27\x{2018}\x{2019}\x{02BC}\x{02BB}`\x{00B4}]/u', '/\p{Pd}+/u', '/\p{Cf}+/u'], ['', ' ', ''], $text);
        $text = (string) Normalizer::normalize($text, Normalizer::FORM_KD);
        $text = (string) preg_replace('/([\p{Latin}\p{Greek}\p{Cyrillic}])\p{Mn}+/u', '$1', $text);
        $text = (string) Normalizer::normalize($text, Normalizer::FORM_KC);
        $text = (string) preg_replace_callback('/[\p{Latin}\p{Greek}\p{Cyrillic}]+/u', fn (array $word) => Str::ascii(strtr(mb_strtolower($word[0]), self::CYRILLIC)), $text);

        return trim((string) preg_replace('/[^\p{L}\p{M}]+/u', ' ', mb_strtolower($text)));
    }

    /**
     * @param  array{family: list<string>, given: list<string>, words: list<string>, joined: string}  $a
     * @param  array{family: list<string>, given: list<string>, words: list<string>, joined: string}  $b
     */
    private static function fits(array $a, array $b): bool
    {
        if ($a['family'] === [] || $b['family'] === []) {
            return false;
        }
        // The same words in another order: which one is the family name is often recorded wrongly.
        if (count($a['words']) > 1 && $a['words'] === $b['words']) {
            return true;
        }
        $sameFamily = $a['family'] === $b['family'] || $a['joined'] === $b['joined'];
        // Double names: "Example-Sample" and "Sample". Here the given names must fit better than by the first letter.
        $partOf = array_diff($a['family'], $b['family']) === [] || array_diff($b['family'], $a['family']) === [];
        if (! $sameFamily && ! $partOf) {
            return false;
        }

        // "Da", "Ben" or "E." can begin a given name, or be a leftover of the family name: both readings may fit.
        foreach (self::readings($a['given']) as $givenA) {
            foreach (self::readings($b['given']) as $givenB) {
                if (self::givenFit($givenA, $givenB, $sameFamily)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $given
     * @return list<list<string>>
     */
    private static function readings(array $given): array
    {
        $short = self::withoutParticles($given);

        return $short === $given ? [$given] : [$given, $short];
    }

    /**
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private static function givenFit(array $a, array $b, bool $sameFamily): bool
    {
        if ($a === [] || $b === []) {
            return true;
        }
        // "Ji-ho" and "Jiho", and somebody known by the middle name.
        if (implode('', $a) === implode('', $b) || array_filter(array_intersect($a, $b), fn (string $word) => mb_strlen($word) > 1) !== []) {
            return true;
        }

        return self::initial($a) === self::initial($b) && ($sameFamily || mb_strlen($a[0]) === 1 || mb_strlen($b[0]) === 1);
    }

    /** @param  list<string>  $given */
    private static function initial(array $given): string
    {
        return mb_substr($given[0] ?? '', 0, 1);
    }

    /**
     * `family` without particles, `given` the rest of the name, `words` all words sorted, `joined` the family name with
     * its particles in one word ("vandertest").
     *
     * @return array{family: list<string>, given: list<string>, words: list<string>, joined: string}
     */
    private static function parts(string $name, string $familyName, bool $writtenOut = false): array
    {
        if ($writtenOut && mb_check_encoding($name.$familyName, 'UTF-8')) {
            [$name, $familyName] = array_map(fn (string $text) => strtr((string) Normalizer::normalize($text, Normalizer::FORM_C), self::WRITTEN_OUT), [$name, $familyName]);
        }
        $all = self::withoutSuffix(self::words($name));
        $full = self::withoutSuffix(self::words($familyName));
        if ($full === []) {
            // No family name recorded: most likely the last word.
            $full = array_slice($all, -1);
        }
        $family = self::withoutParticles($full);

        // With its particles first, so that "van der" is no given name in "van der Test Kim".
        $given = self::without($all, $full) ?? self::without($all, $family) ?? self::afterFamilyName($all, $family) ?? $all;
        $sorted = $all;
        sort($sorted);

        return ['family' => $family, 'given' => $given, 'words' => $sorted, 'joined' => implode('', $full)];
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        $text = self::fold($text);

        return $text === '' ? [] : explode(' ', $text);
    }

    /**
     * @param  list<string>  $words
     * @return list<string>
     */
    private static function withoutSuffix(array $words): array
    {
        while (count($words) > 1 && in_array(end($words), self::SUFFIXES, true)) {
            array_pop($words);
        }

        return $words;
    }

    /**
     * Never empty when there was a word: a family name can be "Le".
     *
     * @param  list<string>  $words
     * @return list<string>
     */
    private static function withoutParticles(array $words): array
    {
        while (count($words) > 1 && in_array($words[0], self::PARTICLES, true)) {
            array_shift($words);
        }

        return $words;
    }

    /**
     * The words without the family name, looked for from the end. Null when it does not stand in them.
     *
     * @param  list<string>  $all
     * @param  list<string>  $family
     * @return list<string>|null
     */
    private static function without(array $all, array $family): ?array
    {
        $length = count($family);
        for ($i = count($all) - $length; $length > 0 && $i >= 0; $i--) {
            if (array_slice($all, $i, $length) === $family) {
                array_splice($all, $i, $length);

                return array_values($all);
            }
        }

        return null;
    }

    /**
     * Names written without a space, the family name first.
     *
     * @param  list<string>  $all
     * @param  list<string>  $family
     * @return list<string>|null
     */
    private static function afterFamilyName(array $all, array $family): ?array
    {
        $name = implode('', $all);
        $start = implode('', $family);
        if ($start === '' || ! str_starts_with($name, $start)) {
            return null;
        }
        $rest = mb_substr($name, mb_strlen($start));

        return $rest === '' ? [] : [$rest];
    }
}
