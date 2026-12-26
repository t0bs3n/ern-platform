<?php

namespace Tests\Unit\Atlas;

use App\Atlas\PersonMatch;
use App\Models\Researcher;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R9-08: are two researchers the same person? All names are invented. */
class PersonMatchTest extends TestCase
{
    /** @param  array{0: string, 1: string, 2?: string, 3?: string}  $data */
    private function person(array $data): Researcher
    {
        return (new Researcher)->forceFill(['name' => $data[0], 'family_name' => $data[1], 'literature_key' => $data[2] ?? null, 'orcid' => $data[3] ?? null]);
    }

    /** @return array<string, array{array<int, string>, array<int, string>, string}> */
    public static function pairs(): array
    {
        [$same, $perhaps, $different] = [PersonMatch::SAME, PersonMatch::PERHAPS, PersonMatch::DIFFERENT];

        return [
            'same key, other names' => [['Alex Example', 'Example', 'p1'], ['Alexandra Sample', 'Sample', 'p1'], $same],
            'same ORCID, other key' => [['Alex Example', 'Example', 'p1', '9999-0000-0000-0001'], ['A. Beispiel', 'Beispiel', 'p2', '9999-0000-0000-0001'], $same],
            'same name, other ORCIDs' => [['Alex Example', 'Example', 'p1', '9999-0000-0000-0001'], ['Alex Example', 'Example', 'p2', '9999-0000-0000-0002'], $perhaps],
            'initial' => [['Alex Example', 'Example'], ['A. Example', 'Example'], $perhaps],
            'other middle initial' => [['Alex B. Example', 'Example'], ['A. C. Example', 'Example'], $perhaps],
            'other given name, same letter' => [['Alex Example', 'Example'], ['Anna Example', 'Example'], $perhaps],
            'other first letter' => [['Alex Example', 'Example'], ['Ben Example', 'Example'], $different],
            'other family name' => [['Alex Example', 'Example'], ['Alex Sample', 'Sample'], $different],
            'accent' => [['Zoë Fennwick', 'Fennwick'], ['Zoe Fennwick', 'Fennwick'], $perhaps],
            'umlaut written out' => [['Jörn Müllfeld', 'Müllfeld'], ['Joern Muellfeld', 'Muellfeld'], $perhaps],
            'umlaut dropped' => [['Jörn Müllfeld', 'Müllfeld'], ['Jorn Mullfeld', 'Mullfeld'], $perhaps],
            'Nordic letters' => [['Søren Ørbekk', 'Ørbekk'], ['S. Orbekk', 'Orbekk'], $perhaps],
            'Polish letters' => [['Łucja Żelmar', 'Żelmar'], ['Lucja Zelmar', 'Zelmar'], $perhaps],
            'Turkish letters' => [['Işıl Çamdere', 'Çamdere'], ['Isil Camdere', 'Camdere'], $perhaps],
            'sharp s' => [['Mara Straßfeld', 'Straßfeld'], ['M. Strassfeld', 'Strassfeld'], $perhaps],
            'hyphen in the given name' => [['Ji-ho Baekrim', 'Baekrim'], ['Jiho Baekrim', 'Baekrim'], $perhaps],
            'two initials' => [['Jean-Luc Tarnois', 'Tarnois'], ['J.-L. Tarnois', 'Tarnois'], $perhaps],
            'particles left out' => [['Kim van der Test', 'van der Test'], ['K. Test', 'Test'], $perhaps],
            'particles counted to the given name' => [['Kim van der Test', 'van der Test'], ['Kim Van Der Test', 'Test'], $perhaps],
            'particles written together' => [['Kim van der Test', 'van der Test'], ['Kim Vandertest', 'Vandertest'], $perhaps],
            'Arabic article' => [['Omar Al-Masrum', 'Al-Masrum'], ['O. Almasrum', 'Almasrum'], $perhaps],
            'double name without hyphen' => [['Maria Example-Sample', 'Example-Sample'], ['Maria Example Sample', 'Example Sample'], $perhaps],
            'half of a double name' => [['Maria Example-Sample', 'Example-Sample'], ['M. Sample', 'Sample'], $perhaps],
            'half of a double name, other person' => [['Maria Example-Sample', 'Example-Sample'], ['Mona Sample', 'Sample'], $different],
            'two kinds of apostrophe' => [["Nora O'Fennel", "O'Fennel"], ['Nora O’Fennel', 'O’Fennel'], $perhaps],
            'family name first' => [['Baekrim Ji-ho', 'Baekrim'], ['Ji-ho Baekrim', 'Baekrim'], $perhaps],
            'family name recorded wrongly' => [['Ren Fenmoor', 'Fenmoor'], ['Fenmoor Ren', 'Ren'], $perhaps],
            'junior' => [['Sam Example Jr.', 'Example'], ['Sam Example', 'Example'], $perhaps],
            'Cyrillic and Latin' => [['Иван Примеров', 'Примеров'], ['Ivan Primerov', 'Primerov'], $perhaps],
            'with and without a space' => [['例 太郎', '例'], ['例太郎', '例'], $perhaps],
            'two Japanese names' => [['例 太郎', '例'], ['見本 花子', '見本'], $different],
            'no given name' => [['Example', 'Example'], ['A. Example', 'Example'], $perhaps],
            'nearly the same' => [['Dana Bauerle', 'Bauerle'], ['Dana Baurle', 'Baurle'], $different],
            'family names that are particles' => [['An Le', 'Le'], ['An La', 'La'], $different],
            'nothing at all' => [['', ''], ['', ''], $different],
            'broken bytes' => [["\xff\xfe", "\xff"], ["\xff\xfe", "\xff"], $different],
            // Given names that begin like a particle.
            'initials E. J.' => [['E. J. Example', 'Example'], ['Emma Example', 'Example'], $perhaps],
            'initials Y. K.' => [['Y. K. Example', 'Example'], ['Yuna Example', 'Example'], $perhaps],
            'Ben with a middle initial' => [['Ben A. Example', 'Example'], ['B. Example', 'Example'], $perhaps],
            'two given names, one short' => [['Al Bert Example', 'Example'], ['Al Example', 'Example'], $perhaps],
            'Korean Da-' => [['Da-eun Example', 'Example'], ['Daeun Example', 'Example'], $perhaps],
            'Korean Da- and initial' => [['Da-eun Example', 'Example'], ['D. Example', 'Example'], $perhaps],
            'Korean Do-' => [['Do-yun Example', 'Example'], ['Doyun Example', 'Example'], $perhaps],
            'Le as a given name' => [['Le Thi Example', 'Example'], ['L. Example', 'Example'], $perhaps],
            'particle first, family name without it' => [['van der Example Kim', 'Example'], ['K. Example', 'Example'], $perhaps],
            // Without a family name the last word counts.
            'no family name recorded' => [['Alex Example', ''], ['Alex Example', ''], $perhaps],
            'family name on one side only' => [['Alex Example', ''], ['A. Example', 'Example'], $perhaps],
            'known by the middle name' => [['Alex Jonas Example', 'Example'], ['Jonas Example', 'Example'], $perhaps],
            'hyphen and half of a double name' => [['Ji-ho Example-Sample', 'Example-Sample'], ['Jiho Sample', 'Sample'], $perhaps],
            'Cyrillic sh-ch' => [['Анна Щитова', 'Щитова'], ['Anna Shchitova', 'Shchitova'], $perhaps],
            'Cyrillic kh and yu' => [['Юлия Хвойна', 'Хвойна'], ['Yulia Khvoina', 'Khvoina'], $perhaps],
            'Cyrillic -chenko' => [['Иван Примерченко', 'Примерченко'], ['Ivan Primerchenko', 'Primerchenko'], $perhaps],
            'Cyrillic -ovich' => [['Иван Тестович', 'Тестович'], ['I. Testovich', 'Testovich'], $perhaps],
            'Cyrillic sh' => [['Иван Шаблонов', 'Шаблонов'], ['Ivan Shablonov', 'Shablonov'], $perhaps],
            'Cyrillic, passport spelling' => [['Юлия Примерова', 'Примерова'], ['Iuliia Primerova', 'Primerova'], $perhaps],
            'Cyrillic, German spelling' => [['Юлия Шаблонова', 'Шаблонова'], ['Julia Schablonowa', 'Schablonowa'], $perhaps],
            'Cyrillic, initial of Yu' => [['Юлия Примерова', 'Примерова'], ['Y. Primerova', 'Primerova'], $perhaps],
            'Cyrillic, initial of Ye' => [['Евгений Примеров', 'Примеров'], ['Y. Primerov', 'Primerov'], $perhaps],
            'Cyrillic -sky' => [['Евгений Примерский', 'Примерский'], ['Yevgeny Primersky', 'Primersky'], $perhaps],
            'Cyrillic -skiy' => [['Евгений Примерский', 'Примерский'], ['Evgenii Primerskiy', 'Primerskiy'], $perhaps],
            'Cyrillic -yov' => [['Фёдор Примерчёв', 'Примерчёв'], ['Fyodor Primerchyov', 'Primerchyov'], $perhaps],
            'Ukrainian' => [['Григорій Зразковець', 'Зразковець'], ['Hryhoriy Zrazkovets', 'Zrazkovets'], $perhaps],
            'Serbian' => [['Жељко Примерђић', 'Примерђић'], ['Željko Primerđić', 'Primerđić'], $perhaps],
            'Serbian without accents' => [['Жељко Примерђић', 'Примерђић'], ['Zeljko Primerdjic', 'Primerdjic'], $perhaps],
            'Bulgarian' => [['Христо Примърски', 'Примърски'], ['Hristo Primarski', 'Primarski'], $perhaps],
            'Bulgarian sht' => [['Иван Щерев', 'Щерев'], ['Ivan Shterev', 'Shterev'], $perhaps],
            'Cyrillic, passport tc' => [['Анна Цветкова', 'Цветкова'], ['Anna Tcvetkova', 'Tcvetkova'], $perhaps],
            'Cyrillic, scholarly' => [['Анна Щурова', 'Щурова'], ['Anna Ščurova', 'Ščurova'], $perhaps],
            'Cyrillic, other given name' => [['Иван Примерский', 'Примерский'], ['Boris Primersky', 'Primersky'], $different],
            'Cyrillic, other family name' => [['Иван Примеров', 'Примеров'], ['Ivan Shablonov', 'Shablonov'], $different],
            // A particle in both names is no given name in both.
            'same particles, other person' => [['Kim van der Test', 'Test'], ['Ana van der Test', 'Test'], $different],
            'same particle, other person' => [['Kim de Example', 'Example'], ['Ola de Example', 'Example'], $different],
            // Known limits, written into docs/DATA_MODEL.md: here only the key or the ORCID stops a return.
            'limit: Japanese and Latin' => [['例 太郎', '例'], ['Taro Rei', 'Rei'], $different],
            'limit: Arabic and Latin' => [['مثال تجريبي', 'تجريبي'], ['M. Tajribi', 'Tajribi'], $different],
            'limit: article written together' => [['Omar Almasrum', 'Almasrum'], ['Omar Masrum', 'Masrum'], $different],
            'limit: initial of the middle name' => [['A. J. Example', 'Example'], ['Jonas Example', 'Example'], $different],
            'limit: French spelling of a Cyrillic name' => [['Анна Пушарова', 'Пушарова'], ['Anna Poucharova', 'Poucharova'], $different],
            'limit: Greek and Latin' => [['Πέτρος Δειγμάς', 'Δειγμάς'], ['P. Deigmas', 'Deigmas'], $different],
        ];
    }

    /**
     * @param  array<int, string>  $a
     * @param  array<int, string>  $b
     */
    #[DataProvider('pairs')]
    public function test_the_answer_is_the_same_in_both_directions(array $a, array $b, string $expected): void
    {
        $this->assertSame($expected, PersonMatch::compare($this->person($a), $this->person($b)));
        $this->assertSame($expected, PersonMatch::compare($this->person($b), $this->person($a)));
    }

    public function test_the_match_name_is_family_name_and_first_initial(): void
    {
        foreach ([
            ['Alex Example', 'Example', 'example a'], ['Kim van der Test', 'van der Test', 'test k'], ['Søren Ørbekk', 'Ørbekk', 'orbekk s'],
            ['Sam Example Jr.', 'Example', 'example s'], ['An Le', 'Le', 'le a'], ['Example', 'Example', 'example'], ['E. J. Example', 'Example', 'example e'], ['Da-eun Example', 'Example', 'example d'], ['van der Test Kim', 'van der Test', 'test k'], ['例太郎', '例', '例 太'], ['', '', ''],
        ] as [$name, $family, $expected]) {
            $this->assertSame($expected, PersonMatch::matchName($name, $family));
        }
        $this->assertLessThanOrEqual(150, mb_strlen(PersonMatch::matchName('Alex '.str_repeat('ß', 100), str_repeat('ß', 100))));
    }

    /** R9-36: whether a line in a list of authors can be a person who is connected with the abstract. */
    public function test_a_line_of_authors_is_matched_strictly_by_the_first_name(): void
    {
        $person = fn (string $name, string $family) => (new Researcher)->forceFill(['name' => $name, 'family_name' => $family]);
        foreach ([['Alex Example', 'Example', 'A. Example'], ['A. Example', 'Example', 'Alex Q. Example'], ['Alex Example', 'Example', 'Alex Example Jr.'], ['Đorđe Example', 'Example', 'Djordje Example'], ['Djordje Example', 'Example', 'Đorđe Example'], ['Jörg Example', 'Example', 'Joerg Example'], ['Joerg Example', 'Example', "Jo\u{0308}rg Example"], ['Anna-Søren Example', 'Example', 'Soeren Example'],
            ['Alex Müllfeld', 'Müllfeld', 'Alex Muellfeld'], ['李娜', '李', '李娜']] as [$name, $family, $line]) {
            $this->assertTrue(PersonMatch::isWrittenAs($person($name, $family), $line), $line);
        }
        foreach ([['Anna Example', 'Example', 'Alex Example'], ['Joe Example', 'Example', 'Jonas Example'], ['Michael Example', 'Example', 'Michal Example'], ['Rafal Example', 'Example', 'Rafael Example'], ['Nadja Example', 'Example', 'Nada Example'], ['Michael Müllfeld', 'Müllfeld', 'Michal Müllfeld'], ['Jonas Example', 'Example', 'Joe Example'], ['Mae Example', 'Example', 'Maria Example'], ['李娜', '李', '王伟'], ['Alex Example', 'Example', 'Alex Sample'], ['Alex Example', 'Example', '']] as [$name, $family, $line]) {
            $this->assertFalse(PersonMatch::isWrittenAs($person($name, $family), $line), $line);
        }
    }
}
