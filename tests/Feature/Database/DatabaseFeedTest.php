<?php

namespace Tests\Feature\Database;

use App\Atlas\Topics;
use App\Models\Publication;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use SimpleXMLElement;
use Tests\TestCase;

/** R2-13: the feed of new entries. DatabaseMigrations for MySQL's full-text index. */
class DatabaseFeedTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-30 12:00');
    }

    private function feed(string $query = ''): SimpleXMLElement
    {
        $response = $this->get('/feed/database.xml'.$query)->assertOk();
        $this->assertStringStartsWith('application/rss+xml', $response->headers->get('Content-Type'));

        return new SimpleXMLElement((string) $response->getContent());
    }

    /** @return list<string> */
    private function titles(SimpleXMLElement $feed): array
    {
        return array_map(fn ($item) => (string) $item->title, iterator_to_array($feed->channel->item, false));
    }

    public function test_the_feed_is_valid_rss_with_the_newest_dated_entries_first(): void
    {
        Publication::factory()->create(['title' => 'Older', 'added_at' => '2026-10-01', 'authors' => 'Ann, A.', 'venue' => 'Journal X']);
        $newer = Publication::factory()->create(['title' => 'Newer', 'added_at' => '2026-11-20']);
        Publication::factory()->create(['title' => 'From the first import', 'added_at' => null]);
        Publication::factory()->hidden()->create(['title' => 'Hidden', 'added_at' => '2026-11-25']);

        $feed = $this->feed();

        $this->assertSame('2.0', (string) $feed['version']);
        $this->assertSame('ERN Database: Everything', (string) $feed->channel->title);
        $this->assertSame(['Newer', 'Older'], $this->titles($feed));
        $item = $feed->channel->item[0];
        $this->assertSame(route('database.show', $newer->slug), (string) $item->link);
        $this->assertSame(route('database.show', $newer->slug), (string) $item->guid);
        $this->assertSame($newer->added_at->toRssString(), (string) $item->pubDate);
        $this->assertSame('Ann, A. · Journal X', (string) $feed->channel->item[1]->description);
    }

    public function test_at_most_30_entries(): void
    {
        foreach (range(1, 35) as $i) {
            Publication::factory()->create(['added_at' => now()->subDays($i)]);
        }

        $this->assertCount(30, $this->titles($this->feed()));
    }

    public function test_the_search_parameters_filter_the_feed(): void
    {
        Publication::factory()->create(['title' => 'Doping in esports', 'topic' => 'Psychology', 'added_at' => '2026-11-01']);
        Publication::factory()->create(['title' => 'Doping and law', 'topic' => 'Law and governance', 'added_at' => '2026-11-02']);
        Publication::factory()->create(['title' => 'Team management', 'topic' => 'Psychology', 'added_at' => '2026-11-03']);

        $feed = $this->feed('?q=doping&topic=Psychology');
        $this->assertSame(['Doping in esports'], $this->titles($feed));
        $this->assertSame('ERN Database: “doping” · Psychology (earlier topic)', (string) $feed->channel->title);
        $this->assertSame(['Doping and law', 'Doping in esports'], $this->titles($this->feed('?q=doping')));
    }

    public function test_unknown_parameters_and_the_members_view_are_ignored(): void
    {
        Publication::factory()->create(['title' => 'Old but dated', 'added_at' => '2025-01-01']);

        $this->assertSame(['Old but dated'], $this->titles($this->feed('?type=video&topic=Cooking&sort=cited&more=5')));
        $this->actingAs(User::factory()->create());
        $this->assertSame(['Old but dated'], $this->titles($this->feed('?new=1')), 'The feed never applies the members-only "New" filter.');
    }

    public function test_the_feed_sets_no_cookie_and_the_search_page_links_to_it(): void
    {
        $this->assertSame([], $this->get('/feed/database.xml')->headers->getCookies());

        $this->get('/database?q=doping')->assertSee('<link rel="alternate" type="application/rss+xml" title="ERN Database: “doping”" href="'.e(route('feed.database', ['q' => 'doping'])).'">', false);
        $this->actingAs(User::factory()->create())->get('/database?q=doping&new=1')->assertSee('href="'.e(route('feed.database', ['q' => 'doping'])).'"', false);
    }

    public function test_titles_are_escaped_and_forbidden_characters_removed(): void
    {
        Publication::factory()->create(['title' => "Fish & <chips>\x0B study\x01", 'venue' => '', 'authors' => 'Ann, A.', 'added_at' => '2026-11-01']);

        $feed = $this->feed();
        $this->assertSame(['Fish & <chips> study'], $this->titles($feed));
        $this->assertSame('Ann, A.', (string) $feed->channel->item[0]->description);
    }

    public function test_an_empty_feed_is_still_valid(): void
    {
        $feed = $this->feed();

        $this->assertSame([], $this->titles($feed));
        $this->assertFalse(isset($feed->channel->lastBuildDate));
    }

    public function test_the_newest_come_first_also_when_an_older_entry_matches_better(): void
    {
        Publication::factory()->create(['title' => 'Doping doping doping', 'summary' => 'Doping and more doping.', 'added_at' => '2026-10-01']);
        Publication::factory()->create(['title' => 'A note on doping', 'summary' => null, 'added_at' => '2026-11-01']);

        $this->assertSame(['A note on doping', 'Doping doping doping'], $this->titles($this->feed('?q=doping')));
    }

    public function test_readers_may_keep_the_feed_for_a_while(): void
    {
        $this->assertStringContainsString('max-age=900', (string) $this->get('/feed/database.xml')->headers->get('Cache-Control'));
        $this->assertStringContainsString('public', (string) $this->get('/feed/database.xml')->headers->get('Cache-Control'));
    }

    public function test_an_old_feed_address_finds_new_entries_and_each_topic_is_a_category(): void
    {
        $new = Publication::factory()->create(['title' => 'With new topics', 'topic' => null, 'added_at' => '2026-11-03']);
        $new->setTopics(['mental-health', 'education']);
        Publication::factory()->create(['title' => 'With the old one', 'topic' => 'Psychology', 'added_at' => '2026-11-02']);
        Publication::factory()->create(['title' => 'About law', 'topic' => 'Law and governance', 'added_at' => '2026-11-04']);
        Publication::factory()->literature()->create(['title' => 'From the literature database'])->setTopics(['mental-health']);

        $feed = $this->feed('?topic=Psychology');

        $this->assertSame(['With new topics', 'With the old one'], $this->titles($feed));
        $this->assertSame(['Mental health, stress and well-being', Topics::label('education')], array_map('strval', iterator_to_array($feed->channel->item[0]->category, false)));
        $this->assertCount(0, $feed->channel->item[1]->category);
        $this->assertNotContains('From the literature database', $this->titles($this->feed()));
    }
}
