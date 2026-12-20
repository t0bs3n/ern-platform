<?php

namespace Tests\Feature\Search;

use App\Models\Publication;
use App\Search\PublicationQuery;
use App\Search\PublicationSearch;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Tests\TestCase;

/**
 * R6-08: the entries added in a window of time (the saved-search e-mail). DatabaseMigrations like SearchTest, so that the same tests
 * run on MySQL's full-text search on GitHub.
 */
class AddedBetweenTest extends TestCase
{
    use DatabaseMigrations;

    private function entry(string $title, ?string $added, array $more = []): Publication
    {
        return Publication::factory()->create($more + ['title' => $title, 'added_at' => $added, 'summary' => null, 'language' => 'en', 'type' => 'article', 'topic' => 'Psychology', 'open_access' => false]);
    }

    private function windowStart(): CarbonImmutable
    {
        return CarbonImmutable::parse('2027-02-01 10:00:00', 'UTC');
    }

    private function windowEnd(): CarbonImmutable
    {
        return CarbonImmutable::parse('2027-02-08 10:00:00', 'UTC');
    }

    /** @return list<string> */
    private function titles(array $input = [], int $limit = 50): array
    {
        return app(PublicationSearch::class)->addedBetween(PublicationQuery::fromArray($input), $this->windowStart(), $this->windowEnd(), $limit)->pluck('title')->all();
    }

    public function test_bounds_are_after_from_and_up_to_to(): void
    {
        $this->entry('At from (example)', '2027-02-01 10:00:00');
        $this->entry('One second after from (example)', '2027-02-01 10:00:01');
        $this->entry('At to (example)', '2027-02-08 10:00:00');
        $this->entry('One second after to (example)', '2027-02-08 10:00:01');
        $this->entry('Without a date (example)', null);

        $this->assertEqualsCanonicalizing(['One second after from (example)', 'At to (example)'], $this->titles());
        $this->assertSame(2, app(PublicationSearch::class)->countAddedBetween(PublicationQuery::fromArray([]), $this->windowStart(), $this->windowEnd()));
    }

    public function test_only_published(): void
    {
        $this->entry('Shown (example)', '2027-02-03 10:00:00');
        $this->entry('Hidden (example)', '2027-02-03 10:00:00')->forceFill(['status' => Publication::HIDDEN])->save();

        $this->assertSame(['Shown (example)'], $this->titles());
        $this->assertSame(1, app(PublicationSearch::class)->countAddedBetween(PublicationQuery::fromArray([]), $this->windowStart(), $this->windowEnd()));
    }

    public function test_order_and_limit(): void
    {
        $this->entry('Older (example)', '2027-02-02 10:00:00');
        $second = $this->entry('Same time B (example)', '2027-02-05 10:00:00');
        $third = $this->entry('Same time C (example)', '2027-02-05 10:00:00');
        $this->entry('Newest (example)', '2027-02-07 10:00:00');

        $this->assertSame(['Newest (example)', $third->title, $second->title, 'Older (example)'], $this->titles());
        $this->assertSame(['Newest (example)', $third->title], $this->titles([], 2));
    }

    public function test_count_matches(): void
    {
        foreach (range(1, 12) as $n) {
            $this->entry("Entry $n (example)", '2027-02-03 10:00:00');
        }
        $search = app(PublicationSearch::class);
        $query = PublicationQuery::fromArray([]);

        $this->assertCount(11, $search->addedBetween($query, $this->windowStart(), $this->windowEnd(), 11));
        $this->assertSame(12, $search->countAddedBetween($query, $this->windowStart(), $this->windowEnd()));
    }

    public function test_the_filters_are_the_same_as_the_feed(): void
    {
        $this->entry('Esports psychology (example)', '2027-02-03 10:00:00', ['year' => 2022, 'authors' => 'Scholz, T. M.', 'open_access' => true]);
        $this->entry('Esports law (example)', '2027-02-03 11:00:00', ['year' => 2022, 'authors' => 'Weber, K.', 'topic' => 'Law and governance', 'language' => 'de', 'type' => 'book']);
        $this->entry('Gaming spectators (example)', '2027-02-03 12:00:00', ['year' => 2008, 'authors' => 'Okafor, N.']);
        $search = app(PublicationSearch::class);

        foreach ([['q' => 'esports'], ['type' => 'book'], ['topic' => 'Psychology'], ['years' => 'y20'], ['oa' => '1'], ['author' => 'Weber'], ['lang' => 'de'], ['q' => 'esports', 'years' => 'y20']] as $input) {
            $query = PublicationQuery::fromArray($input);
            $expected = $search->newest($query, 50)->pluck('id')->all();

            $this->assertSame($expected, $search->addedBetween($query, $this->windowStart(), $this->windowEnd(), 50)->pluck('id')->all(), json_encode($input));
            $this->assertNotSame([], $expected, json_encode($input));
        }
    }
}
