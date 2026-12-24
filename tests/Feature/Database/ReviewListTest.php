<?php

namespace Tests\Feature\Database;

use App\Enums\Role;
use App\Models\Publication;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** R9-12: what the review list shows. Invented works only. */
class ReviewListTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->withRoles(Role::DatabaseLead)->create());
    }

    private function page(array $query = []): TestResponse
    {
        return $this->get(route('admin.database.review', $query))->assertOk();
    }

    /** @return list<string> */
    private function titles(array $query): array
    {
        return $this->page($query)->viewData('works')->pluck('title')->all();
    }

    public function test_unclear_comes_first_and_both_lists_show_their_numbers(): void
    {
        Publication::factory()->literature()->unclear()->count(2)->create(['title' => 'Hidden work (example)']);
        Publication::factory()->literature()->open()->create(['title' => 'Public work (example)']);

        $this->page()->assertSee('Unclear, hidden (2)')->assertSee('Not reviewed yet, public (1)')
            ->assertSee('Hidden work (example)')->assertDontSee('Public work (example)')->assertSee('2 works');
        $this->page(['list' => 'open'])->assertSee('Public work (example)')->assertDontSee('Hidden work (example)')->assertSee('1 work');
    }

    public function test_reviewed_out_merged_and_hidden_open_works_are_in_no_list(): void
    {
        Publication::factory()->create();
        Publication::factory()->out()->create();
        Publication::factory()->open()->hidden()->create();
        Publication::factory()->open()->create()->forceFill(['status' => Publication::MERGED])->save();

        foreach (['unclear', 'open'] as $list) {
            $this->page(['list' => $list])->assertSee('No works wait for a review.')->assertSee('hidden (0)')->assertSee('public (0)');
        }
    }

    public function test_each_filter_and_all_together(): void
    {
        $match = Publication::factory()->unclear()->create(['title' => 'Alpha 100% (example)', 'authors' => 'Quill, A.', 'venue' => 'Journal of Sleep (example)', 'doi' => '10.9999/alpha', 'type' => 'book', 'year' => 2021]);
        $match->setTopics(['mental-health']);
        Publication::factory()->unclear()->create(['title' => 'Beta (example)', 'type' => 'article', 'year' => 2022]);

        foreach ([['q' => '100%'], ['q' => 'quill sleep'], ['q' => '10.9999/alpha'], ['topic' => 'mental-health'], ['type' => 'book'], ['year' => '2021'],
            ['q' => 'alpha', 'topic' => 'mental-health', 'type' => 'book', 'year' => '2021']] as $query) {
            $this->assertSame(['Alpha 100% (example)'], $this->titles($query), json_encode($query));
        }
        $this->assertSame(['Beta (example)'], $this->titles(['topic' => 'none']));
        $this->page(['q' => 'nothing-like-this'])->assertSee('No work matches.')->assertSee('hidden (2)');
    }

    public function test_unknown_filter_values_are_ignored(): void
    {
        Publication::factory()->unclear()->create();
        foreach ([['list' => 'x'], ['topic' => 'x'], ['type' => 'x'], ['year' => 'x'], ['year' => '0000'], ['list' => ['a']], ['q' => ['a']], ['topic' => ['a']], ['page' => 'x'], ['decided' => '-1']] as $query) {
            $this->assertCount(1, $this->titles($query), json_encode($query));
        }
    }

    public function test_pages_of_20_and_a_page_too_far_leads_to_the_last(): void
    {
        Publication::factory()->unclear()->count(21)->create(['year' => 2020]);
        $this->assertCount(20, $this->titles([]));
        $this->page(['year' => '2020'])->assertSee('year=2020&amp;page=2', false);
        $this->get('/admin/database/review?year=2020&page=9')->assertRedirect(route('admin.database.review', ['list' => 'unclear', 'year' => 2020, 'page' => 2]));
    }

    public function test_a_page_of_decided_works_that_is_gone_leads_to_the_last(): void
    {
        Publication::factory()->out()->count(20)->create(['review_before' => null])->each(fn (Publication $work) => $work->forceFill(['reviewed_at' => now(), 'review_before' => ['decision' => 'out']])->save());
        $this->get('/admin/database/review?decided=2')->assertRedirect(route('admin.database.review', ['list' => 'unclear']));
        $this->page()->assertSee('Decided in the last 7 days');
        Publication::factory()->unclear()->count(21)->create();
        $this->get('/admin/database/review?page=2&decided=9')->assertRedirect(route('admin.database.review', ['list' => 'unclear', 'page' => 2]));
    }

    public function test_works_a_person_marked_unclear_come_last(): void
    {
        $looked = Publication::factory()->unclear()->create(['title' => 'Looked at (example)']);
        $looked->forceFill(['reviewed_at' => '2026-12-24 10:00:00'])->save();
        Publication::factory()->unclear()->create(['title' => 'Never seen (example)']);

        $this->page()->assertSeeInOrder(['Never seen (example)', 'Looked at (example)', 'Marked unclear on 24 December 2026']);
        $this->assertSame(1, substr_count($this->page()->getContent(), 'value="unclear">Unclear'));
    }

    public function test_outside_text_is_escaped_and_only_https_links_show(): void
    {
        $bad = '<script>alert(1)</script>';
        $work = Publication::factory()->unclear()->create(['title' => $bad, 'authors' => $bad, 'venue' => $bad, 'abstract' => $bad, 'doi' => null]);
        DB::table('publications')->where('id', $work->id)->update(['url' => 'javascript:alert(1)']);

        $this->page(['q' => 'script'])->assertDontSee($bad, false)->assertDontSee('javascript:', false)->assertDontSee('Open at the publisher')->assertSee($bad);
    }

    public function test_the_list_makes_no_query_per_work(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->page();

            return count(DB::getQueryLog());
        };
        Publication::factory()->unclear()->create()->setTopics(['mental-health']);
        $this->page();
        $one = $count();
        Publication::factory()->unclear()->count(15)->create()->each(fn (Publication $work) => $work->setTopics(['mental-health']));
        $this->assertSame($one, $count());
    }

    public function test_the_chip_stands_after_queue_and_neither_overview_nor_tab_show_a_number(): void
    {
        $page = fn (string $address): string => preg_replace('/name="_token" value="[^"]*"|content="[^"]{40}"/', '', $this->get($address)->assertOk()->getContent());
        $overview = $page('/admin');
        $entries = substr($page('/admin/database/entries'), 0, strpos($page('/admin/database/entries'), 'aria-label="Database tab"'));
        Publication::factory()->unclear()->create();

        $this->assertSame($overview, $page('/admin'));
        $this->assertStringStartsWith($entries, $page('/admin/database/entries'));
        $this->get('/admin/database/queue')->assertSeeInOrder(['>Queue</a>', '>Review</a>', '>Entries</a>'], false);
    }
}
