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
 * not in every spelling (German and French ones often fail). Neither is an article that is written together with the name on one side and missing on the
 * other, nor a middle name of which the other side has only the initial ("A. J. Example" and "Jonas Example"). There
 * only the key and the ORCID help.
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
    private const CYRILLIC = ['щ' => 'shch', 'ш' => 'sh', 'ч' => 'ch', 'х' => 'kh', 'ю' => 'yu', 'я' => 'ya', 'ж' => 'zh', 'ц' => 'ts', 'ъ' => 'a'];

    /**
     * One Cyrillic name has many Latin spellings (Primersky, Primerskiy, Primerskii; Yulia, Iuliia, Julija). These steps
     * bring all of them to one rough form. Only for a pair in which one name is Cyrillic.
     */
    private const ROUGH = [
        ['tsch' => 'c', 'shch' => 's', 'sch' => 's', 'sht' => 's', 'shc' => 's', 'sc' => 's', 'tch' => 'c', 'tc' => 'c', 'sh' => 's', 'zh' => 'z', 'kh' => 'h', 'ch' => 'c', 'ts' => 'c', 'tz' => 'c', 'cz' => 'c',
            'dj' => 'd', 'lj' => 'l', 'nj' => 'n', 'x' => 'ks', 'w' => 'v', 'g' => 'h', 'y' => 'i', 'j' => 'i'],
        ['iu' => 'u', 'ia' => 'a', 'ie' => 'e', 'io' => 'e'],
    ];

    /** Names that were taken apart already: an import compares each new name with everybody who objected. */
    private const REMEMBER = 5000;

    /** @var array<string, array{family: list<string>, given: list<string>, words: list<string>, joined: string}> */
    private static array $remembered = [];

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

        // Nørgård fits Norgaard (one letter written out and the other not), and Đorđević fits Djordjevic (R1-86).
        if (self::fits(self::contractedParts(self::parts((string) $a->name, (string) $a->family_name)), self::contractedParts(self::parts((string) $b->name, (string) $b->family_name)))) {
            return self::PERHAPS;
        }

        // Two Cyrillic names are compared above, letter by letter.
        $cyrillic = array_map(fn (Researcher $person) => preg_match('/\p{Cyrillic}/u', $person->name.$person->family_name) === 1, [$a, $b]);
        if ($cyrillic[0] !== $cyrillic[1] && self::fits(self::roughParts(self::parts((string) $a->name, (string) $a->family_name)), self::roughParts(self::parts((string) $b->name, (string) $b->family_name)), true)) {
            return self::PERHAPS;
        }

        return self::DIFFERENT;
    }

    /** Can this line of a list of authors be this person? Stricter than `compare`: two different first names in full are two people. */
    public static function isWrittenAs(Researcher $person, string $name): bool
    {
        $other = (new Researcher)->forceFill(['name' => $name, 'family_name' => '']);
        if (self::fold($name) !== '' && self::fold($name) === self::fold((string) $person->name)) {
            return true;
        }
        if (self::compare($person, $other) === self::DIFFERENT) {
            return false;
        }
        $a = self::parts((string) $person->name, (string) $person->family_name)['given'];
        $b = self::parts($name, '')['given'];
        $special = [self::specialWords((string) $person->name), self::specialWords($name)];

        return $a === [] || $b === [] || array_filter($a, fn (string $x) => array_filter($b, fn (string $y) => str_starts_with($x, $y) || str_starts_with($y, $x)
            // Đorđe and Djordje. Only the whole word, and only when one of the two has such a letter: Michael is not Michal.
            || (self::contracted($x) === self::contracted($y) && (in_array($x, $special[0], true) || in_array($y, $special[1], true)))) !== []) !== [];
    }

    /**
     * The words of a name with a letter that can be written in two ways (ö, ø, å, đ), as `fold()` writes them.
     *
     * @return list<string>
     */
    private static function specialWords(string $name): array
    {
        if (! mb_check_encoding($name, 'UTF-8')) {
            return [];
        }
        $words = preg_split('/[^\p{L}\p{M}\x27\x{2019}]+/u', (string) Normalizer::normalize($name, Normalizer::FORM_C)) ?: [];

        return array_values(array_map(self::fold(...), array_filter($words, fn (string $word) => preg_match('/[đĐ'.implode('', array_keys(self::WRITTEN_OUT)).']/u', $word) === 1)));
    }

    /** Family name and first initial: "example a". */
    public static function matchName(string $name, string $familyName): string
    {
        $parts = self::parts($name, $familyName);
        $initial = self::initial($parts['given']);

        return rtrim(mb_substr(implode(' ', $parts['family']).($initial === '' ? '' : ' '.$initial), 0, 150));
    }

    /**
     * The words of a family name without small words like "van", in every way they can be written: "mullfeld", "muellfeld".
     *
     * @return list<string>
     */
    public static function familyWords(string $name, string $familyName): array
    {
        return array_values(array_unique([...self::parts($name, $familyName)['family'], ...self::parts($name, $familyName, true)['family']]));
    }

    /**
     * The same words as patterns for LIKE on `match_name`, for the letters that can be written in two ways: "%no%rga%rd%" finds
     * norgard, noergaard and norgaard. A word of one or two letters ("Bø") must be a whole word, with at most one letter more. The
     * patterns find more than that, so `compare` always decides. Small words that are written together with the name ("Vandenberg")
     * are not found (R1-86).
     *
     * @return list<string>
     */
    public static function familyPatterns(string $name, string $familyName): array
    {
        $patterns = [];
        foreach (self::parts($name, $familyName)['family'] as $word) {
            $word = self::contracted($word);
            if (mb_strlen($word) > 2) {
                $patterns[] = '%'.preg_replace('/([aoud])/', '$1%', $word).'%';

                continue;
            }
            $spellings = [$word];
            foreach (mb_str_split($word) as $at => $letter) {
                if (in_array($letter, ['a', 'o', 'u', 'd'], true)) {
                    $spellings[] = mb_substr($word, 0, $at + 1).'_'.mb_substr($word, $at + 1);
                }
            }
            foreach ($spellings as $spelling) {
                array_push($patterns, $spelling, $spelling.' %', '% '.$spelling.' %', '% '.$spelling);
            }
        }

        return array_values(array_unique($patterns));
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
    private static function fits(array $a, array $b, bool $rough = false): bool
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
                if (self::givenFit($givenA, $givenB, $sameFamily, $rough)) {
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
    private static function givenFit(array $a, array $b, bool $sameFamily, bool $rough): bool
    {
        if ($a === [] || $b === []) {
            return true;
        }
        // "Ji-ho" and "Jiho", and somebody known by the middle name.
        if (implode('', $a) === implode('', $b) || array_filter(array_intersect($a, $b), fn (string $word) => mb_strlen($word) > 1 && ! in_array($word, self::PARTICLES, true)) !== []) {
            return true;
        }

        // "Y." can be Yulia (Юлия), Yana (Яна) or Yevgeny (Евгений), whose rough forms begin with the second letter.
        $initials = [self::initial($a), self::initial($b)];
        $vowel = $rough && in_array('i', $initials, true) && array_diff($initials, ['a', 'e', 'i', 'o', 'u']) === [];

        return ($initials[0] === $initials[1] || $vowel) && ($sameFamily || mb_strlen($a[0]) === 1 || mb_strlen($b[0]) === 1);
    }

    /**
     * @param  array{family: list<string>, given: list<string>, words: list<string>, joined: string}  $parts
     * @return array{family: list<string>, given: list<string>, words: list<string>, joined: string}
     */
    private static function roughParts(array $parts): array
    {
        $words = array_map(self::rough(...), $parts['words']);
        sort($words);

        return ['family' => array_map(self::rough(...), $parts['family']), 'given' => array_map(self::rough(...), $parts['given']), 'words' => $words, 'joined' => self::rough($parts['joined'])];
    }

    /**
     * @param  array{family: list<string>, given: list<string>, words: list<string>, joined: string}  $parts
     * @return array{family: list<string>, given: list<string>, words: list<string>, joined: string}
     */
    private static function contractedParts(array $parts): array
    {
        $words = array_map(self::contracted(...), $parts['words']);
        sort($words);

        return ['family' => array_map(self::contracted(...), $parts['family']), 'given' => array_map(self::contracted(...), $parts['given']), 'words' => $words, 'joined' => self::contracted($parts['joined'])];
    }

    private static function contracted(string $word): string
    {
        // Not after a vowel: "Bauer" is no "Baur".
        return (string) preg_replace('/(?<![aeiouq])(?:(a)[ae]|(o)e|(u)e)/', '$1$2$3', str_replace('dj', 'd', $word));
    }

    private static function rough(string $word): string
    {
        foreach (self::ROUGH as $step) {
            $word = (string) preg_replace('/(.)\1+/u', '$1', strtr($word, $step));
        }

        return $word;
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
        $key = ($writtenOut ? '1' : '0').$name."\0".$familyName;
        if (! isset(self::$remembered[$key])) {
            self::$remembered = count(self::$remembered) >= self::REMEMBER ? [] : self::$remembered;
            self::$remembered[$key] = self::takeApart($name, $familyName, $writtenOut);
        }

        return self::$remembered[$key];
    }

    /** @return array{family: list<string>, given: list<string>, words: list<string>, joined: string} */
    private static function takeApart(string $name, string $familyName, bool $writtenOut): array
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
