<?php

namespace Tests\Unit\Database;

use App\Database\Sources\AuthorLine;
use PHPUnit\Framework\TestCase;

/** R2-15: author lines in the form of the database. */
class AuthorLineTest extends TestCase
{
    public function test_formats_one_two_and_many_authors_like_the_mockup(): void
    {
        $this->assertSame('Seo, Y.', AuthorLine::format([['Seo', 'Yuri']]));
        $this->assertSame('Ayhan, S., & Gönültaş, S.', AuthorLine::format([['Ayhan', 'Selin'], ['Gönültaş', 'Sena']]));
        $this->assertSame('Ayhan, S., Bauer, A., & Mori, K.', AuthorLine::format([['Ayhan', 'Selin'], ['Bauer', 'Anna'], ['Mori', 'Kenji']]));
        $this->assertSame('', AuthorLine::format([]));
        $this->assertSame('Mori', AuthorLine::format([['Mori', ''], [' ', 'Nobody']]));
    }

    public function test_makes_initials_for_hyphenated_and_multiple_given_names(): void
    {
        $this->assertSame('J.-L.', AuthorLine::initials('Jean-Luc'));
        $this->assertSame('H. C.', AuthorLine::initials('Hugo Carlos'));
        $this->assertSame('R.-Y.', AuthorLine::initials('R.-Y.'));
        $this->assertSame('H. C.', AuthorLine::initials('HC'));
        $this->assertSame('', AuthorLine::initials('  '));
    }

    public function test_handles_accented_initials(): void
    {
        $this->assertSame('Ødegaard, É. Å.', AuthorLine::format([['Ødegaard', 'élise åsa']]));
    }

    public function test_keeps_organizations_as_they_are(): void
    {
        $this->assertSame('Esports Health Group (example), & Mori, K.', AuthorLine::format([['Esports Health Group (example)', null], ['Mori', 'Kenji']]));
    }

    public function test_shortens_more_than_twenty_authors_the_apa_way(): void
    {
        $people = [];
        for ($i = 1; $i <= 22; $i++) {
            $people[] = ['Author'.$i, 'Anna'];
        }
        $line = AuthorLine::format($people);

        $this->assertStringStartsWith('Author1, A., Author2, A.,', $line);
        $this->assertStringEndsWith('Author19, A., . . . Author22, A.', $line);
        $this->assertStringNotContainsString('Author20', $line);
    }

    public function test_splits_openalex_display_names_with_particles(): void
    {
        $this->assertSame(['van der Berg', 'Ruben'], AuthorLine::splitDisplayName('Ruben van der Berg'));
        $this->assertSame(['Schäfer', 'Mia'], AuthorLine::splitDisplayName('Mia Schäfer'));
        $this->assertSame(['Madonna', null], AuthorLine::splitDisplayName('Madonna'));
        $this->assertSame(['da Silva', 'Ana'], AuthorLine::splitDisplayName('Ana da Silva'));
    }
}
