<?php

namespace Tests\Feature\Database;

use App\Atlas\Topics;
use App\Models\Publication;
use App\Models\ReadingList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** R9-04: the 20 topics on the search page, in the rows, on the page of a publication, in lists and in the feed. */
class TopicPagesTest extends TestCase
{
    use RefreshDatabase;

    /** @param  list<string>  $topics  @param  list<string>  $themes */
    private function entry(string $title, array $topics = [], array $themes = [], ?string $earlier = null): Publication
    {
        $entry = Publication::factory()->create(['title' => $title, 'topic' => $earlier, 'added_at' => now()->subDay()]);
        $entry->setTopics($topics);
        $entry->setThemes($themes);

        return $entry;
    }

    private function select(string $html, string $id): string
    {
        return preg_match('#<select id="'.$id.'".*?</select>#s', $html, $found) === 1 ? $found[0] : '';
    }

    public function test_the_select_offers_the_twenty_topics_with_counts_and_no_earlier_name(): void
    {
        $this->entry('Alpha', ['mental-health'], [], 'Psychology');

        $page = $this->get('/database')->assertOk()->assertSee('Choose a topic and press “Search” to see its themes.')->assertSee('Reviewed works only');
        $select = $this->select($page->getContent(), 'db-topic');

        $this->assertSame(21, substr_count($select, '<option'));
        $this->assertStringContainsString('<option value="mental-health" >Mental health, stress and well-being (1)</option>', $select);
        $this->assertStringNotContainsString('Psychology', $select);
        $this->assertSame('', $this->select($page->getContent(), 'db-theme'));
    }

    public function test_an_active_earlier_topic_stands_in_the_select(): void
    {
        $this->entry('Alpha', [], [], 'Psychology');

        $page = $this->get('/database?topic=Psychology')->assertOk()->assertSee('Alpha')->assertSee('1 of 1 entries');
        $this->assertStringContainsString('<option value="Psychology" selected>Psychology (earlier topic)</option>', $this->select($page->getContent(), 'db-topic'));
    }

    public function test_the_theme_select_shows_the_themes_of_the_chosen_topic_and_a_changed_topic_drops_the_old_theme(): void
    {
        $this->entry('Alpha', ['mental-health'], ['burnout', 'dota-2']);
        $this->entry('Beta', ['education'], [Topics::themesOf('education')[0]]);

        $select = $this->select($this->get('/database?topic=mental-health&theme=burnout')->assertDontSee('Beta')->getContent(), 'db-theme');
        $this->assertStringContainsString('<optgroup label="Mental health, stress and well-being">', $select);
        $this->assertStringContainsString('<option value="burnout" selected>Burnout (1)</option>', $select);
        $this->assertStringContainsString('<optgroup label="Games and genres">', $select);
        $this->assertStringNotContainsString(Topics::themesOf('education')[0], $select);

        $page = $this->get('/database?topic=education&theme=burnout')->assertOk()->assertSee('Beta')->assertDontSee('Alpha');
        $this->assertStringNotContainsString('burnout', $this->select($page->getContent(), 'db-theme'));
        $this->assertStringContainsString('<option value="burnout" selected>Burnout (1)</option>', $this->select($this->get('/database?theme=burnout')->getContent(), 'db-theme'));
    }

    public function test_rows_show_the_topics_and_link_them_in_the_opened_entry_only(): void
    {
        $this->entry('Alpha', ['mental-health', 'education', 'integrity']);

        $html = (string) $this->get('/database')->assertOk()->getContent();
        preg_match_all('#<summary.*?</summary>#s', $html, $summaries);
        $row = collect($summaries[0])->first(fn (string $summary) => str_contains($summary, 'Alpha'));
        foreach (['mental-health', 'education', 'integrity'] as $key) {
            $this->assertStringContainsString('<span class="x-tag x-grey">'.e(Topics::short($key)).'</span>', $row);
            $this->assertStringContainsString('<a href="'.route('database.index', ['topic' => $key]).'">'.e(Topics::short($key)).'</a>', $html);
        }
        foreach ($summaries[0] as $summary) {
            $this->assertStringNotContainsString('<a ', $summary);
        }
    }

    public function test_the_page_of_a_publication_links_each_topic_and_shows_no_earlier_name(): void
    {
        $entry = $this->entry('Alpha', ['mental-health'], [], 'Law and governance');
        $this->get('/database/'.$entry->slug)->assertOk()->assertDontSee('Law and governance')
            ->assertSee('<a class="x-tag x-grey" href="'.route('database.index', ['topic' => 'mental-health']).'">Mental health</a>', false);
    }

    public function test_an_entry_with_only_the_earlier_topic_shows_none(): void
    {
        $entry = $this->entry('Alpha', [], [], 'Law and governance');
        foreach (['/database', '/database/'.$entry->slug, '/feed/database.xml'] as $address) {
            $this->get($address)->assertOk()->assertSee('Alpha')->assertDontSee('Law and governance');
        }
    }

    public function test_a_reading_list_shows_the_topics(): void
    {
        $this->list([$this->entry('Alpha', ['mental-health'])->id]);
        $this->get('/database/lists/basics')->assertOk()->assertSee('<span class="x-tag x-grey">Mental health</span>', false);
    }

    public function test_more_entries_do_not_mean_more_queries(): void
    {
        $list = $this->list([$this->entry('Alpha', ['mental-health'])->id, $this->entry('Beta', ['education'])->id]);
        $count = function (string $address): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get($address)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $addresses = ['/database', '/database?topic=mental-health', '/feed/database.xml', '/database/lists/basics'];
        array_map($count, $addresses);
        $before = array_map($count, $addresses);

        foreach (range(1, 16) as $i) {
            $list->publications()->attach($this->entry('More '.$i, ['mental-health', 'integrity'], ['burnout'])->id);
        }
        $this->assertSame($before, array_map($count, $addresses));
    }

    public function test_a_guest_and_an_account_without_the_member_role_see_the_filters_but_no_hidden_entry(): void
    {
        $this->entry('Alpha', ['mental-health'], ['burnout']);
        $this->entry('Secret', ['mental-health'], ['burnout'], 'Psychology')->forceFill(['status' => Publication::HIDDEN])->save();

        $check = function (): void {
            foreach (['topic=mental-health', 'theme=burnout'] as $query) {
                $this->get('/database?'.$query)->assertSee('Burnout (1)');
            }
            foreach (['topic=mental-health', 'topic=Psychology', 'theme=burnout', 'reviewed=1'] as $query) {
                $this->get('/database?'.$query)->assertOk()->assertSee('Alpha')->assertDontSee('Secret')->assertDontSee('id="db-new"', false);
            }
        };
        $check();
        $this->actingAs(User::factory()->unapproved()->create());
        $check();
    }

    /** @param  list<int>  $ids */
    private function list(array $ids): ReadingList
    {
        $list = new ReadingList(['slug' => 'basics', 'name' => 'Basics', 'note' => 'N.', 'order' => 'newest_first']);
        $list->forceFill(['status' => ReadingList::PUBLISHED])->save();
        $list->publications()->attach($ids);

        return $list;
    }
}
