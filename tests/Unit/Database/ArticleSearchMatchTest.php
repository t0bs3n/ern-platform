<?php

namespace Tests\Unit\Database;

use App\Database\ArticleSearch;
use App\Database\Sources\FoundWork;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** R2-16: which works the nightly search keeps. The words are Tobi's four (question 4). */
class ArticleSearchMatchTest extends TestCase
{
    private function work(string $title, ?string $abstract = null): FoundWork
    {
        return new FoundWork('crossref', 'x', '10.1/x', 'article', $title, 'Invented, A.', 2026, 'Journal (example)', null, false, null, $abstract);
    }

    /** @return array<string, array{string}> */
    public static function terms(): array
    {
        return ['esports' => ['esports'], 'e-sports' => ['e-sports'], 'electronic sports' => ['electronic sports'], 'competitive gaming' => ['competitive gaming']];
    }

    #[DataProvider('terms')]
    public function test_each_term_matches_in_the_title(string $term): void
    {
        $this->assertTrue(ArticleSearch::matches($this->work('A study of '.$term.' players')));
    }

    #[DataProvider('terms')]
    public function test_terms_match_in_the_abstract(string $term): void
    {
        $this->assertTrue(ArticleSearch::matches($this->work('A study of players', 'We looked at '.$term.'.')));
    }

    public function test_matching_ignores_case_and_dash_variants(): void
    {
        $this->assertTrue(ArticleSearch::matches($this->work('eSports and ELECTRONIC   SPORTS')));
        $this->assertTrue(ArticleSearch::matches($this->work("E\u{2011}Sports in schools")));
        $this->assertTrue(ArticleSearch::matches($this->work("E\u{2013}sports in schools")));
        $this->assertTrue(ArticleSearch::matches($this->work('An esports-related question')));
        $this->assertTrue(ArticleSearch::matches($this->work('Esports: a review')));
    }

    public function test_soft_hyphen_and_minus_sign_count_as_dashes_and_cjk_neighbors_do_not_block(): void
    {
        $this->assertTrue(ArticleSearch::matches($this->work("E\u{00AD}sports in schools")));
        $this->assertTrue(ArticleSearch::matches($this->work("E\u{2212}sports in schools")));
        $this->assertTrue(ArticleSearch::matches($this->work('电子竞技esports研究')));
        $this->assertFalse(ArticleSearch::matches($this->work('Desports')));
    }

    public function test_a_term_inside_a_longer_word_does_not_match(): void
    {
        $this->assertFalse(ArticleSearch::matches($this->work('Desports and other words')));
        $this->assertFalse(ArticleSearch::matches($this->work('Nonesports')));
        $this->assertFalse(ArticleSearch::matches($this->work('The word competitive gamingly')));
    }

    public function test_the_singular_is_not_one_of_the_words(): void
    {
        $this->assertFalse(ArticleSearch::matches($this->work('An esport athlete')));
    }

    public function test_a_work_without_abstract_and_without_term_does_not_match(): void
    {
        $this->assertFalse(ArticleSearch::matches($this->work('Reaction times at a LAN', null)));
    }
}
