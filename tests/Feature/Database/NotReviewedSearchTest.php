<?php

namespace Tests\Feature\Database;

use App\Models\Publication;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Tests\TestCase;

/** R9-07 with search words. Outside a transaction: the word index of MySQL and MariaDB does not see rows that are not committed. */
class NotReviewedSearchTest extends TestCase
{
    use DatabaseMigrations;

    public function test_the_number_is_what_the_link_shows_with_words_topic_and_the_other_filters(): void
    {
        $same = ['title' => 'Burnout among invented players', 'authors' => 'Pellwater, M.', 'year' => 2024, 'language' => 'de', 'open_access' => true];
        foreach ([Publication::factory()->create($same), Publication::factory()->open()->create($same), Publication::factory()->open()->create($same)] as $entry) {
            $entry->setTopics(['mental-health']);
            $entry->setThemes(['burnout']);
        }
        Publication::factory()->create(['title' => 'Another reviewed work', 'language' => 'en', 'open_access' => false]);

        $html = (string) $this->get('/database?q=burnout&topic=mental-health&theme=burnout&author=Pellwater&lang=de&oa=1&years=recent')->assertSee('3 of 4 entries')->getContent();
        $this->assertSame(1, preg_match('#<a href="([^"]+)">1 of them reviewed</a>#', $html, $found));
        $this->get(html_entity_decode($found[1]))->assertOk()->assertSee('1 of 4 entries');
    }
}
