<?php

namespace Tests\Feature\Database;

use App\Models\Publication;
use App\Models\ReadingList;
use Database\Seeders\PublicationSeeder;
use Database\Seeders\ReadingListSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R2-07: reading lists for every reader. */
class ReadingListsTest extends TestCase
{
    use RefreshDatabase;

    private function list(string $slug, string $order = ReadingList::NEWEST_FIRST, string $status = ReadingList::PUBLISHED, int $position = 10): ReadingList
    {
        $list = new ReadingList(['slug' => $slug, 'name' => 'List '.$slug, 'note' => 'A note on '.$slug.'.', 'order' => $order, 'position' => $position]);
        $list->forceFill(['status' => $status])->save();

        return $list;
    }

    public function test_the_overview_shows_published_lists_only_with_their_counts(): void
    {
        $basics = $this->list('basics');
        $basics->publications()->attach(Publication::factory()->count(2)->create()->pluck('id'));
        $basics->publications()->attach(Publication::factory()->hidden()->create()->id);
        $merged = Publication::factory()->create();
        $merged->forceFill(['status' => Publication::MERGED])->save();
        $basics->publications()->attach($merged->id);
        $one = $this->list('one', position: 20);
        $one->publications()->attach(Publication::factory()->create()->id);
        $this->list('draft-list', status: ReadingList::DRAFT);

        $response = $this->get('/database/lists')->assertOk()
            ->assertSee('Reading lists collect the publications on one subject. Your own list holds what you saved.')
            ->assertSee('List basics')->assertSee('A note on basics.')->assertSee('2 publications')->assertSee('1 publication ')
            ->assertDontSee('List draft-list')
            ->assertSee('My saved publications')
            ->assertSee('href="'.url('/saved').'"', false)
            ->assertDontSee('saved talks');

        $this->assertSame(1, substr_count((string) $response->getContent(), '<h1'));
        $response->assertSee('href="'.route('database.lists').'" aria-current="page">Reading lists', false);
    }

    public function test_a_list_shows_its_entries_in_its_order_and_leaves_hidden_ones_out(): void
    {
        $list = $this->list('basics', ReadingList::OLDEST_FIRST);
        $list->publications()->attach([
            Publication::factory()->create(['title' => 'Middle study', 'year' => 2015])->id,
            Publication::factory()->create(['title' => 'Old study', 'year' => 2006])->id,
            Publication::factory()->create(['title' => 'New study', 'year' => 2024])->id,
            Publication::factory()->hidden()->create(['title' => 'Hidden study', 'year' => 2010])->id,
            tap(Publication::factory()->create(['title' => 'Merged study', 'year' => 2011]), fn ($p) => $p->forceFill(['status' => Publication::MERGED])->save())->id,
        ]);

        $response = $this->get('/database/lists/basics')->assertOk()
            ->assertSee('All reading lists')
            ->assertSee('<title>List basics | Esports Research Network</title>', false)
            ->assertSee('A note on basics. 3 publications.')
            ->assertSeeInOrder(['Old study', 'Middle study', 'New study'])
            ->assertDontSee('Hidden study')
            ->assertDontSee('Merged study')
            ->assertSee('Copy the list as references')
            ->assertSee('The list as references');
        $this->assertSame(1, substr_count((string) $response->getContent(), '<h1'));

        $list->forceFill(['order' => ReadingList::NEWEST_FIRST])->save();
        $this->get('/database/lists/basics')->assertSeeInOrder(['New study', 'Middle study', 'Old study']);
    }

    public function test_the_references_are_the_apa_lines_of_the_list(): void
    {
        $list = $this->list('basics');
        $list->publications()->attach(Publication::factory()->create(['authors' => 'Ann, A.', 'year' => 2020, 'title' => 'One', 'venue' => 'V', 'doi' => null])->id);

        $this->get('/database/lists/basics')->assertSee('<pre class="x-cite x-pre" id="list-references" style="margin-top:.75rem">Ann, A. (2020). One. V.</pre>', false);
    }

    public function test_an_empty_list_offers_nothing_to_copy(): void
    {
        $this->list('empty');

        $this->get('/database/lists/empty')->assertOk()->assertDontSee('Copy the list as references')->assertDontSee('The list as references');
    }

    public function test_drafts_and_unknown_lists_answer_404(): void
    {
        $this->list('draft-list', status: ReadingList::DRAFT);

        $this->get('/database/lists/draft-list')->assertNotFound();
        $this->get('/database/lists/nope')->assertNotFound();
    }

    public function test_lists_is_never_taken_for_an_entry(): void
    {
        Publication::factory()->create(['authors' => 'Lists, A.', 'year' => 2020]);

        $this->get('/database/lists')->assertOk()->assertSee('Reading lists collect');
    }

    public function test_the_publication_page_names_only_published_lists(): void
    {
        $publication = Publication::factory()->create(['authors' => 'Scholz, T.', 'year' => 2019]);
        $this->list('business', position: 20)->publications()->attach($publication->id);
        $this->list('secret', status: ReadingList::DRAFT)->publications()->attach($publication->id);

        $this->get('/database/scholz-2019')
            ->assertSee('In the reading list')
            ->assertSee('href="'.route('database.list', 'business').'">List business</a>', false)
            ->assertDontSee('List secret');

        Publication::factory()->create(['authors' => 'Other, A.', 'year' => 2018]);
        $this->get('/database/other-2018')->assertDontSee('In the reading list');
    }

    public function test_the_example_lists_of_the_mockup_are_seeded_locally(): void
    {
        $this->seed([PublicationSeeder::class, ReadingListSeeder::class]);

        $this->assertSame(['starter', 'mental-health', 'business'], ReadingList::orderBy('position')->pluck('slug')->all());
        $this->assertSame(ReadingList::OLDEST_FIRST, ReadingList::where('slug', 'starter')->value('order'));
        $this->assertSame(8, ReadingList::where('slug', 'starter')->sole()->entries()->count());
        $this->assertSame(7, ReadingList::where('slug', 'mental-health')->sole()->entries()->count());
        $this->assertSame(7, ReadingList::where('slug', 'business')->sole()->entries()->count());

        $this->seed(ReadingListSeeder::class);
        $this->assertSame(3, ReadingList::count());

        $this->app['env'] = 'staging';
        $this->expectExceptionMessage('never in production or on staging');
        $this->seed(ReadingListSeeder::class);
    }
}
