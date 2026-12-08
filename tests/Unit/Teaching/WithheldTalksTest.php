<?php

namespace Tests\Unit\Teaching;

use App\Teaching\WithheldTalks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** R3-01: the two withheld ERNC26 talks (docs/DECISIONS.md, section 3). */
class WithheldTalksTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function withheldTitles(): array
    {
        return [
            'first title' => ['Being an Esports Fan Across Borders'],
            'second title' => ['Equality Work in Esports'],
            'first with subtitle' => ['Being an Esports Fan Across Borders: An IPA Exploration of Transnational LCK Fandom'],
            'second with subtitle' => ['Equality Work in Esports: Between Inclusion, Tokenism, and Structural Change'],
            'upper case' => ['EQUALITY WORK IN ESPORTS'],
            'lower case' => ['being an esports fan across borders'],
            'curly double quotes' => ["\u{201C}Equality Work in Esports\u{201D}"],
            'curly single quotes' => ["\u{2018}Being an Esports Fan Across Borders\u{2019}"],
            'straight quotes' => ['"Equality Work in Esports"'],
            'extra spaces' => ['  Equality   Work  in    Esports  '],
            'tabs and line breaks' => ["Equality\tWork\nin\r\nEsports"],
            'en dash subtitle' => ["Equality Work in Esports \u{2013} A Study"],
            'hyphen subtitle' => ['Being an Esports Fan Across Borders - A Study'],
            'E-Sports' => ['Being an E-Sports Fan Across Borders'],
            'e sports' => ['Equality Work in e sports'],
            'eSports' => ['Equality Work in eSports'],
            'trademark sign' => ["Equality Work in Esports\u{2122}"],
            'service mark sign' => ["Equality Work in Esports\u{2120}"],
            'superscript digit' => ["Equality Work in Esports\u{00B9}"],
            'superscript digits and subtitle' => ["Being an Esports Fan Across Borders\u{00B2}\u{00B3}: A Study"],
            'zero-width space' => ["Equality\u{200B} Work in Esports"],
            'soft hyphen' => ["Equal\u{00AD}ity Work in Esports"],
            'full-width letters' => ["\u{FF25}\u{FF51}\u{FF55}\u{FF41}\u{FF4C}\u{FF49}\u{FF54}\u{FF59} Work in Esports"],
        ];
    }

    #[DataProvider('withheldTitles')]
    public function test_withheld_titles_are_withheld(string $title): void
    {
        $this->assertTrue(WithheldTalks::isWithheld($title), $title);
    }

    public function test_both_titles_of_decisions_section_3_are_withheld(): void
    {
        foreach (WithheldTalks::TITLES as $title) {
            $this->assertTrue(WithheldTalks::isWithheld($title));
        }
    }

    /** @return array<string, array{string}> */
    public static function allowedTitles(): array
    {
        return [
            'Gender Equality Work in Esports Clubs' => ['Gender Equality Work in Esports Clubs'],
            'ERNC26 talk: Equality Work in Esports' => ['ERNC26 talk: Equality Work in Esports'],
            'Inequality Work in Esports Clubs' => ['Inequality Work in Esports Clubs'],
            'Being an Esports Fan' => ['Being an Esports Fan'],
            'Equality in Esports' => ['Equality in Esports'],
            'Fans Across Borders' => ['Fans Across Borders'],
            'an invented unit' => ['Matches as Experiments: Research Designs Inside Competitions'],
        ];
    }

    #[DataProvider('allowedTitles')]
    public function test_similar_but_different_titles_are_allowed(string $title): void
    {
        $this->assertFalse(WithheldTalks::isWithheld($title), $title);
    }

    public function test_null_and_empty_are_not_withheld(): void
    {
        $this->assertFalse(WithheldTalks::isWithheld(null));
        $this->assertFalse(WithheldTalks::isWithheld(''));
        $this->assertFalse(WithheldTalks::isWithheld('  "" - '));
    }

    public function test_the_titles_match_decisions_section_3(): void
    {
        $decisions = (string) file_get_contents(dirname(__DIR__, 3).'/docs/DECISIONS.md');
        $line = '';
        foreach (explode("\n", $decisions) as $candidate) {
            if (str_contains($candidate, 'Two ERNC26 talks must never show')) {
                $line = $candidate;
            }
        }
        $this->assertNotSame('', $line);
        foreach (WithheldTalks::TITLES as $title) {
            $this->assertStringContainsString('"'.$title.'"', $line);
        }
    }

    public function test_no_presenter_name_from_the_mockup_is_in_the_class(): void
    {
        $root = dirname(__DIR__, 3);
        $data = json_decode((string) file_get_contents($root.'/docs/mockup/data.json'), true);
        $source = (string) file_get_contents($root.'/app/Teaching/WithheldTalks.php');
        $checked = 0;
        foreach ($data['abstracts'] as $abstract) {
            if (! WithheldTalks::isWithheld($abstract['title'] ?? '')) {
                continue;
            }
            foreach ((array) ($abstract['au'] ?? []) as $person) {
                $name = is_array($person) ? (string) ($person['n'] ?? $person['name'] ?? '') : (string) $person;
                if (mb_strlen($name) > 3) {
                    $this->assertStringNotContainsString($name, $source);
                    $checked++;
                }
            }
            foreach (preg_split('/,|;| and | & /', (string) ($abstract['by'] ?? '')) ?: [] as $name) {
                $name = trim($name);
                if (mb_strlen($name) > 3) {
                    $this->assertStringNotContainsString($name, $source);
                    $checked++;
                }
            }
        }
        $this->assertGreaterThan(0, $checked, 'The mockup data has no presenter for the two talks, so the test checked nothing.');
    }
}
