<?php

namespace Tests\Feature\Database;

use App\Models\Publication;
use App\Search\FulltextPublicationSearch;
use App\Search\LikePublicationSearch;
use App\Search\PublicationQuery;
use App\Search\PublicationSearch;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * R2-02: the search behind one interface. The same tests run on SQLite (LIKE) and, on GitHub,
 * on MySQL (FULLTEXT). DatabaseMigrations, not RefreshDatabase: MySQL's full-text index only
 * sees rows once they are committed.
 */
class SearchTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-30 12:00');

        $make = fn (array $a) => Publication::factory()->create($a + ['summary' => null, 'open_access' => false, 'language' => 'en']);
        $make(['title' => 'Esports psychology and stress', 'authors' => 'Scholz, T. M.', 'year' => 2022, 'type' => 'article', 'topic' => 'Psychology', 'open_access' => true, 'added_at' => '2026-11-20']);
        $make(['title' => 'Managing esports teams', 'authors' => 'Brandt, L., & Scholz, T. M.', 'year' => 2019, 'type' => 'book', 'topic' => 'Business and management', 'added_at' => '2026-05-01']);
        $make(['title' => 'Spectators of competitive gaming', 'authors' => 'Okafor, N.', 'year' => 2008, 'type' => 'report', 'topic' => 'Media and culture', 'summary' => 'Why people watch esports.', 'added_at' => null]);
        $make(['title' => 'Gaming law in Germany', 'authors' => 'Weber, K.', 'year' => 2024, 'type' => 'chapter', 'topic' => 'Law and governance', 'language' => 'de', 'added_at' => '2026-10-15']);
        $make(['title' => 'A 100% hidden study of esports', 'authors' => 'Hidden, H.', 'year' => 2025, 'type' => 'article', 'topic' => 'Psychology'])
            ->forceFill(['status' => Publication::HIDDEN])->save();
    }

    /** @param array<string, mixed> $input */
    private function titles(array $input, int $limit = 50, bool $member = false): array
    {
        return app(PublicationSearch::class)->search(PublicationQuery::fromArray($input, $member), $limit)->pluck('title')->all();
    }

    /** @param array<string, mixed> $input */
    private function found(array $input): int
    {
        return app(PublicationSearch::class)->count(PublicationQuery::fromArray($input));
    }

    public function test_the_search_fitting_the_database_is_used(): void
    {
        $expected = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) ? FulltextPublicationSearch::class : LikePublicationSearch::class;

        $this->assertInstanceOf($expected, app(PublicationSearch::class));
    }

    public function test_an_empty_search_lists_every_public_entry_newest_first(): void
    {
        $this->assertSame(['Esports psychology and stress', 'Gaming law in Germany', 'Managing esports teams', 'Spectators of competitive gaming'], $this->titles([]));
        $this->assertSame(4, $this->found([]));
    }

    public function test_every_word_must_appear_somewhere(): void
    {
        $this->assertEqualsCanonicalizing(['Esports psychology and stress', 'Managing esports teams', 'Spectators of competitive gaming'], $this->titles(['q' => 'esports']));
        $this->assertSame(['Esports psychology and stress'], $this->titles(['q' => 'esports stress']));
        $this->assertSame(['Spectators of competitive gaming'], $this->titles(['q' => 'watch gaming']));
        $this->assertSame(['Managing esports teams'], $this->titles(['q' => 'Brandt esports']));
        $this->assertSame([], $this->titles(['q' => 'esports cricket']));
        $this->assertSame(['Gaming law in Germany'], $this->titles(['q' => 'law in']));
    }

    public function test_each_filter_narrows_the_results(): void
    {
        $this->assertSame(['Esports psychology and stress'], $this->titles(['type' => 'article']));
        $this->assertEqualsCanonicalizing(['Gaming law in Germany', 'Managing esports teams'], $this->titles(['type' => 'book']));
        $this->assertSame(['Spectators of competitive gaming'], $this->titles(['type' => 'other']));
        $this->assertSame(['Esports psychology and stress'], $this->titles(['topic' => 'Psychology']));
        $this->assertSame(['Gaming law in Germany'], $this->titles(['years' => 'recent']));
        $this->assertSame(['Esports psychology and stress'], $this->titles(['years' => 'y20']));
        $this->assertSame(['Managing esports teams'], $this->titles(['years' => 'y10']));
        $this->assertSame(['Spectators of competitive gaming'], $this->titles(['years' => 'early']));
        $this->assertSame(['Esports psychology and stress'], $this->titles(['oa' => '1']));
        $this->assertSame(['Gaming law in Germany'], $this->titles(['lang' => 'de']));
        $this->assertEqualsCanonicalizing(['Esports psychology and stress', 'Managing esports teams'], $this->titles(['author' => 'Scholz']));
        $this->assertEqualsCanonicalizing(['Esports psychology and stress', 'Gaming law in Germany'], $this->titles(['new' => '1'], member: true));
    }

    public function test_the_new_filter_is_off_unless_the_person_is_a_member(): void
    {
        $this->assertFalse(PublicationQuery::fromArray(['new' => '1'])->new);
        $this->assertTrue(PublicationQuery::fromArray(['new' => '1'], member: true)->new);
        $this->assertSame(4, $this->found(['new' => '1']));
        $this->assertArrayNotHasKey('new', PublicationQuery::fromArray(['new' => '1'])->toParams());
    }

    public function test_new_means_added_within_60_days(): void
    {
        Publication::factory()->create(['title' => 'Day 60', 'added_at' => now()->subDays(60)->addMinute()]);
        Publication::factory()->create(['title' => 'Day 61', 'added_at' => now()->subDays(61)]);

        $titles = $this->titles(['new' => '1'], member: true);
        $this->assertContains('Day 60', $titles);
        $this->assertNotContains('Day 61', $titles);
    }

    public function test_on_mysql_the_best_match_comes_first(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Relevance exists only with the full-text index.');
        }
        Publication::factory()->create(['title' => 'Stress stress stress in esports', 'summary' => 'Stress and more stress.', 'authors' => 'Older, A.', 'year' => 2010, 'added_at' => '2020-01-01']);

        $this->assertSame('Stress stress stress in esports', $this->titles(['q' => 'stress'])[0]);
    }

    public function test_long_text_in_any_script_is_cut_by_characters(): void
    {
        $this->assertSame(200, mb_strlen(PublicationQuery::fromArray(['q' => str_repeat('研', 300)])->q));
    }

    public function test_filters_combine(): void
    {
        $this->assertSame(['Managing esports teams'], $this->titles(['q' => 'esports', 'author' => 'Brandt', 'type' => 'book', 'years' => 'y10']));
        $this->assertSame([], $this->titles(['q' => 'esports', 'oa' => '1', 'type' => 'book']));
        $this->assertSame(1, $this->found(['q' => 'esports', 'oa' => '1']));
    }

    public function test_sorting_oldest_first(): void
    {
        $this->assertSame(['Spectators of competitive gaming', 'Managing esports teams', 'Esports psychology and stress', 'Gaming law in Germany'], $this->titles(['sort' => 'old']));
    }

    public function test_the_limit_is_kept(): void
    {
        $this->assertCount(2, $this->titles([], 2));
        $this->assertSame(4, $this->found([]));
    }

    public function test_hidden_entries_are_never_found(): void
    {
        foreach ([['q' => 'hidden'], ['author' => 'Hidden'], ['q' => '100'], ['years' => 'recent']] as $input) {
            $this->assertNotContains('A 100% hidden study of esports', $this->titles($input), json_encode($input));
        }
        $this->assertSame(0, $this->found(['author' => 'Hidden']));
    }

    public function test_symbols_and_like_wildcards_are_plain_letters(): void
    {
        $this->assertSame(4, $this->found(['q' => '%%% ___ !!!']), 'Only symbols: no words, everything public.');
        $this->assertSame([], $this->titles(['author' => '%']));
        $this->assertSame([], $this->titles(['author' => '_']));
        // "-psychology" would exclude it if the minus reached MySQL; here it is just a word.
        $this->assertSame(['Esports psychology and stress'], $this->titles(['q' => 'esports" -psychology +(*']), 'Search operators are not passed on.');
    }

    public function test_unknown_or_overlong_input_is_dropped_never_an_error(): void
    {
        $query = PublicationQuery::fromArray(['type' => 'video', 'topic' => 'Cooking', 'years' => 'y99', 'lang' => 'xx', 'sort' => 'cited', 'oa' => 'maybe', 'q' => str_repeat('a', 500), 'author' => ['array']]);

        $this->assertSame('all', $query->type);
        $this->assertNull($query->topic);
        $this->assertNull($query->years);
        $this->assertNull($query->language);
        $this->assertSame('new', $query->sort);
        $this->assertFalse($query->openAccess);
        $this->assertSame(200, mb_strlen($query->q));
        $this->assertSame('', $query->author);
        $this->assertSame(0, $this->found(['q' => str_repeat('a', 500)]));
    }

    public function test_the_same_search_gives_the_same_parameters_in_any_order(): void
    {
        $a = PublicationQuery::fromArray(['q' => ' esports  teams ', 'oa' => '1', 'type' => 'book', 'sort' => 'old']);
        $b = PublicationQuery::fromArray(['type' => 'book', 'oa' => 'on', 'q' => 'esports teams']);

        $this->assertSame($a->toParams(), $b->toParams());
        $this->assertSame(['q' => 'esports teams', 'type' => 'book', 'oa' => '1'], $a->toParams());
        $this->assertTrue(PublicationQuery::fromArray(['sort' => 'old'])->isEmpty());
    }

    public function test_the_label_reads_like_the_mockup(): void
    {
        $this->assertSame('Everything', PublicationQuery::fromArray([])->label());
        $this->assertSame('“esports” · Journal articles · Psychology (earlier topic) · 2020 to 2023 · open access · by Scholz',
            PublicationQuery::fromArray(['q' => 'esports', 'type' => 'article', 'topic' => 'Psychology', 'years' => 'y20', 'oa' => '1', 'author' => 'Scholz'])->label());
        $this->assertSame(2, PublicationQuery::fromArray(['topic' => 'Psychology', 'oa' => '1', 'q' => 'x'])->filterCount());
    }

    public function test_a_letter_that_only_looks_like_an_accent_is_kept(): void
    {
        Publication::factory()->create(['title' => 'Российский киберспорт', 'authors' => 'Example, A.', 'year' => 2021, 'summary' => null]);

        $this->assertSame(['российский'], PublicationQuery::fromArray(['q' => 'Российский'])->words());
        $this->assertSame(['muller', 'cafe', 'strasse', 'ποδοσφαιρο'], PublicationQuery::fromArray(['q' => 'Müller café Straße ποδόσφαιρο'])->words());
        if (DB::getDriverName() !== 'sqlite') {
            // SQLite compares capitals of the Latin alphabet only.
            $this->assertSame(['Российский киберспорт'], $this->titles(['q' => 'российский']));
        }
    }

    /** R1-73: sorting thousands of full rows with their abstracts made the search slow. Ids are sorted, then the shown rows are read. */
    public function test_the_sorting_query_carries_no_abstracts(): void
    {
        Publication::factory()->count(3)->create(['title' => 'An invented study of teamwork', 'abstract' => 'An invented abstract.']);
        DB::enableQueryLog();

        $found = app(PublicationSearch::class)->search(PublicationQuery::fromArray(['q' => 'teamwork']), 2);

        $sorting = collect(DB::getQueryLog())->pluck('query')->filter(fn ($sql) => str_contains($sql, 'order by'))->values();
        $this->assertCount(1, $sorting);
        $this->assertStringNotContainsString('publications.*', str_replace(['`', '"'], '', $sorting[0]));
        $this->assertCount(2, $found);
        $this->assertSame('An invented abstract.', $found[0]->abstract);
    }

    public function test_the_rows_keep_the_order_of_the_sorted_ids_and_ties_are_stable(): void
    {
        $make = fn (int $year) => Publication::factory()->create(['title' => 'Invented editorial on teamwork', 'year' => $year, 'added_at' => null])->id;
        [$old, $new, $middle, $tie] = [$make(2011), $make(2019), $make(2015), $make(2015)];
        $ids = fn (string $sort) => app(PublicationSearch::class)->search(PublicationQuery::fromArray(['q' => 'editorial', 'sort' => $sort]), 10)->pluck('id')->all();

        $this->assertSame([$old, $middle, $tie, $new], $ids('old'));
        $this->assertSame([$new, $middle, $tie, $old], $ids('new'));
    }
}
