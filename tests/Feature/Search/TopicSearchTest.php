<?php

namespace Tests\Feature\Search;

use App\Database\SavedSearches;
use App\Models\ConferenceAbstract;
use App\Models\Publication;
use App\Search\PublicationQuery;
use App\Search\PublicationSearch;
use App\Search\TopicCounts;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R9-04: the search with the 20 topics, their themes and the review. DatabaseMigrations for the full-text index of MySQL. */
class TopicSearchTest extends TestCase
{
    use DatabaseMigrations;

    /** @param  list<string>  $topics */
    private function entry(string $title, array $topics = [], ?string $earlier = null): Publication
    {
        $entry = Publication::factory()->create(['title' => $title, 'topic' => $earlier, 'summary' => null]);
        $entry->setTopics($topics);

        return $entry;
    }

    /** @param  array<string, mixed>  $input  @return list<string> */
    private function titles(array $input): array
    {
        $query = PublicationQuery::fromArray($input);
        $titles = app(PublicationSearch::class)->search($query, 50)->pluck('title')->sort()->values()->all();
        $this->assertSame(count($titles), app(PublicationSearch::class)->count($query));

        return $titles;
    }

    /** @return list<array{array<string, string>, string}> Worked out with the code from before this task. Never work them out again. */
    public static function searchesFromBefore(): array
    {
        return [
            [['q' => 'stress'], '141f78f0dcedf2b6e9fad5d0677eeabe54a74a54b2b492a2650c64e6314c90b0'],
            [['topic' => 'Psychology'], 'b104808469ad011d5ca7c517d9c32b393e9d1be9070b76d5767cf2043107db29'],
            [['topic' => 'Business and management'], '12e0d5c1c4031015c0396bdab4847f7b7d0ac9ebd90edfd60b3d43f10d1560fa'],
            [['q' => 'doping', 'topic' => 'Law and governance'], '3aa8542586fb9cc3d5bf087368d487d9b97c86e8c64a3fc33e44c2318ae68be6'],
            [['type' => 'article', 'topic' => 'Health and performance', 'years' => 'recent'], '2512ffc46fb226ebb01911c4e0fb0425a40bae7c3edb13b33474b9d1bdb19715'],
            [['topic' => 'Media and culture', 'lang' => 'de'], '4d7b3a7d0bde3e8372a9e9b7dd264cd21e209f7e4e932be32a6eb3d3957a0d4b'],
            [['topic' => 'Methods and foundations', 'oa' => '1', 'author' => 'Example'], '527a3575716cd0f3b9a6b188b7af6e809b7fd9ef28dc46100a5ddb9c5337a744'],
            [['q' => 'Киберспорт', 'author' => 'Müller'], '0875f7689347a3e11ee703e158d34f746029fb6b0ea2353b861143fb2207f45d'],
            [['q' => 'a/b "c" & d', 'type' => 'other'], 'e71319ce6077a491f0cf6b3836504248e0a0d90cc6de3b35b0cc9e0466a1ed68'],
            [['q' => 'esports teams', 'type' => 'book', 'topic' => 'Psychology', 'years' => 'y20', 'oa' => '1', 'author' => "O'Example", 'lang' => 'en'], 'a2b26cbe1f6a1a6296b9fac0644c5af3b1d85bbe5915865d230496b92870ba78'],
        ];
    }

    /** @param  array<string, string>  $params */
    #[DataProvider('searchesFromBefore')]
    public function test_a_search_from_before_the_release_keeps_its_hash(array $params, string $hash): void
    {
        $stored = SavedSearches::params(PublicationQuery::fromArray($params));

        $this->assertSame($params, $stored);
        $this->assertSame($hash, SavedSearches::hash($stored));
    }

    public function test_theme_and_reviewed_stand_last_and_only_when_set(): void
    {
        $this->assertSame(['q', 'topic', 'lang', 'theme', 'reviewed'], array_keys(PublicationQuery::fromArray(['reviewed' => '1', 'theme' => 'burnout', 'lang' => 'en', 'topic' => 'mental-health', 'q' => 'x'])->toParams()));
        $this->assertSame(['topic' => 'mental-health'], PublicationQuery::fromArray(['topic' => 'mental-health', 'reviewed' => '0', 'theme' => ''])->toParams());
        $this->assertSame(3, PublicationQuery::fromArray(['topic' => 'mental-health', 'reviewed' => '1', 'theme' => 'burnout'])->filterCount());
    }

    public function test_a_new_topic_finds_only_entries_with_that_topic(): void
    {
        $this->entry('Alpha', ['mental-health', 'education']);
        $this->entry('Beta', ['education']);
        $this->entry('Gamma', [], 'Psychology');

        $this->assertSame(['Alpha'], $this->titles(['topic' => 'mental-health']));
        $this->assertSame(['Alpha', 'Beta'], $this->titles(['topic' => 'education']));
    }

    public function test_an_earlier_topic_finds_its_group_once_and_every_entry_that_had_the_name(): void
    {
        $this->entry('Two of the group', ['mental-health', 'disorder-and-gambling']);
        $this->entry('Only the old name', [], 'Psychology');
        $this->entry('Old name, other topic since', ['integrity'], 'Psychology');
        $this->entry('Something else', ['integrity'], 'Law and governance');

        $this->assertSame(['Old name, other topic since', 'Only the old name', 'Two of the group'], $this->titles(['topic' => 'Psychology']));
        $this->assertSame(['Old name, other topic since', 'Something else'], $this->titles(['topic' => 'Law and governance']));
    }

    public function test_no_topic_ever_finds_a_hidden_entry(): void
    {
        $hidden = $this->entry('Hidden with both', ['mental-health'], 'Psychology');
        $hidden->setThemes(['burnout']);
        $hidden->forceFill(['status' => Publication::HIDDEN])->save();

        foreach (['Psychology', 'mental-health'] as $topic) {
            $this->assertSame([], $this->titles(['topic' => $topic]));
            $this->assertSame([], TopicCounts::themes($topic));
        }
        $this->assertSame(0, array_sum(TopicCounts::topics()));
    }

    public function test_an_abstract_with_the_same_id_never_makes_a_publication_match(): void
    {
        $entry = $this->entry('Alpha');
        $abstract = ConferenceAbstract::factory()->create(['id' => $entry->id]);
        $abstract->setTopics(['mental-health']);
        $abstract->setThemes(['burnout']);

        $this->assertSame([], $this->titles(['topic' => 'mental-health']));
        $this->assertSame([], $this->titles(['theme' => 'burnout']));
        $this->assertSame(0, TopicCounts::topics()['mental-health']);
        $entry->setTopics(['mental-health']);
        $this->assertSame([], TopicCounts::themes('mental-health'));
    }

    public function test_a_theme_filters_alone_and_with_its_topic_and_one_of_another_topic_is_dropped(): void
    {
        $this->entry('Alpha', ['mental-health'])->setThemes(['burnout', 'dota-2']);
        $this->entry('Beta', ['mental-health'])->setThemes(['dota-2']);

        $this->assertSame(['Alpha'], $this->titles(['theme' => 'burnout']));
        $this->assertSame(['Alpha'], $this->titles(['topic' => 'mental-health', 'theme' => 'burnout']));
        $this->assertSame(['Alpha'], $this->titles(['topic' => 'Psychology', 'theme' => 'burnout']));
        $this->assertSame(['Alpha', 'Beta'], $this->titles(['topic' => 'mental-health', 'theme' => 'dota-2']));
        $this->assertNull(PublicationQuery::fromArray(['topic' => 'education', 'theme' => 'burnout'])->theme);
        $this->assertSame('dota-2', PublicationQuery::fromArray(['topic' => 'education', 'theme' => 'dota-2'])->theme);
    }

    public function test_unknown_values_are_ignored(): void
    {
        foreach (['Mental-Health', 'nothing', ['mental-health'], '', null] as $value) {
            $this->assertTrue(PublicationQuery::fromArray(['topic' => $value, 'theme' => $value, 'reviewed' => 'maybe'])->isEmpty());
        }
        $this->assertNull(PublicationQuery::fromArray(['theme' => 'sedentary-behaviour'])->theme);
    }

    public function test_reviewed_works_only_leaves_open_works_out(): void
    {
        $this->entry('Alpha');
        Publication::factory()->open()->create(['title' => 'Beta']);

        $this->assertSame(['Alpha', 'Beta'], $this->titles([]));
        $this->assertSame(['Alpha'], $this->titles(['reviewed' => '1']));
    }

    public function test_the_label_names_topic_theme_and_review(): void
    {
        $this->assertSame('Mental health, stress and well-being · Burnout · open access · reviewed works only · by Quill',
            PublicationQuery::fromArray(['topic' => 'mental-health', 'theme' => 'burnout', 'oa' => '1', 'reviewed' => '1', 'author' => 'Quill'])->label());
        $this->assertSame('Psychology (earlier topic)', PublicationQuery::fromArray(['topic' => 'Psychology'])->label());
    }

    public function test_the_counts_match_what_the_filters_find(): void
    {
        $this->entry('Alpha', ['mental-health', 'education'])->setThemes(['burnout', 'dota-2']);
        $this->entry('Beta', ['mental-health'])->setThemes(['burnout']);
        $this->entry('Gamma', [], 'Psychology')->setThemes(['burnout']);

        $counts = TopicCounts::topics();
        $this->assertCount(20, $counts);
        $this->assertSame([2, 1, 0], [$counts['mental-health'], $counts['education'], $counts['integrity']]);
        foreach (['mental-health', 'education', 'Psychology'] as $topic) {
            $themes = TopicCounts::themes($topic);
            $this->assertNotSame([], $themes);
            foreach ($themes as $theme => $n) {
                $this->assertCount($n, $this->titles(['topic' => $topic, 'theme' => $theme]), $topic.' '.$theme);
            }
        }
    }
}
