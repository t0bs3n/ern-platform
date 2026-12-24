<?php

namespace Tests\Feature\Database;

use App\Enums\Role;
use App\Members\NewArticles;
use App\Models\Publication;
use App\Models\ReadingList;
use App\Models\TeachingUnit;
use App\Models\User;
use App\Search\PublicationQuery;
use App\Search\PublicationSearch;
use App\Teaching\Package;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** R9-07: works that no person has checked are marked, and can be left out. */
class NotReviewedTest extends TestCase
{
    use RefreshDatabase;

    private const TAG = '<span class="x-tag x-grey">Not reviewed yet</span>';

    public function test_only_an_open_work_carries_the_tag_in_the_search_and_on_its_page(): void
    {
        $open = Publication::factory()->open()->create();
        $reviewed = Publication::factory()->create();

        $this->assertSame(1, substr_count((string) $this->get('/database')->assertOk()->getContent(), self::TAG));
        $this->get('/database/'.$open->slug)->assertOk()->assertSee(self::TAG, false)
            ->assertSee('Found by machine, not yet reviewed by a person. Expect mistakes. <a href="#report">Report a problem with this entry</a>', false)
            ->assertSee('id="report"', false)
            ->assertSee('<dt>Reviewed</dt><dd>Not yet</dd>', false)->assertDontSee('Last checked');
        $this->get('/database/'.$reviewed->slug)->assertOk()->assertDontSee('Not reviewed yet')->assertDontSee('Found by machine')->assertDontSee('Not yet');
    }

    public function test_reading_lists_and_the_saved_library_show_the_tag(): void
    {
        $member = User::factory()->create();
        $list = new ReadingList(['slug' => 'start-here', 'name' => 'Start here', 'note' => 'Invented.', 'order' => ReadingList::NEWEST_FIRST, 'position' => 10]);
        $list->forceFill(['status' => ReadingList::PUBLISHED])->save();
        $hidden = Publication::factory()->unclear()->create(['title' => 'Unclear work from the import']);
        foreach ([Publication::factory()->open()->create(), Publication::factory()->create(), $hidden] as $entry) {
            $list->publications()->attach($entry->id, ['added_at' => now()]);
            DB::table('saved_publications')->insert(['user_id' => $member->id, 'publication_id' => $entry->id, 'created_at' => now()]);
        }

        $this->assertSame(1, substr_count((string) $this->get(route('database.list', 'start-here'))->assertOk()->assertDontSee($hidden->title)->getContent(), self::TAG));
        $this->assertSame(1, substr_count((string) $this->actingAs($member)->get('/saved')->assertOk()->assertDontSee($hidden->title)->getContent(), self::TAG));
    }

    public function test_hidden_unclear_and_sorted_out_works_are_nowhere_for_a_guest_and_a_member(): void
    {
        Publication::factory()->open()->create();
        $gone = [Publication::factory()->open()->hidden()->create(), Publication::factory()->unclear()->create(), Publication::factory()->out()->create()];

        foreach ([null, User::factory()->create()] as $user) {
            $user === null ?: $this->actingAs($user);
            foreach ($gone as $entry) {
                $this->get('/database/'.$entry->slug)->assertNotFound();
            }
            $this->get('/database')->assertSee('All 1 entries, none of them reviewed yet');
        }
    }

    public function test_the_page_names_the_month_of_the_review_and_never_the_person(): void
    {
        $reviewer = User::factory()->create(['first_name' => 'Zebulon', 'last_name' => 'Quillfeather']);
        $entry = Publication::factory()->literature()->create();
        $entry->forceFill(['reviewed_by' => $reviewer->id, 'reviewed_at' => '2026-12-03 10:00:00'])->save();

        foreach ([null, User::factory()->create()] as $user) {
            $user === null ?: $this->actingAs($user);
            $this->get('/database/'.$entry->slug)->assertOk()
                ->assertSee('<dt>Reviewed</dt><dd>December 2026</dd>', false)
                ->assertSee('<dt>Details from</dt><dd>The ERN literature database</dd>', false)
                ->assertSee('<dt>Added</dt><dd>With the literature database</dd>', false)
                ->assertDontSee('Quillfeather')->assertDontSee('Zebulon')->assertDontSee($entry->literature_id);
        }

        // Reviewed before the review had a date: no line at all.
        $entry->forceFill(['reviewed_at' => null])->save();
        $this->get('/database/'.$entry->slug)->assertOk()->assertDontSee('<dt>Reviewed</dt>', false);
    }

    public function test_the_citations_stand_with_their_month(): void
    {
        $entry = Publication::factory()->create();
        foreach ([
            [1234, '2026-12-01', '<dt>Cited</dt><dd>1,234 times (as of December 2026)</dd>'],
            [1, null, '<dt>Cited</dt><dd>1 time</dd>'],
        ] as [$number, $day, $line]) {
            $entry->forceFill(['citations' => $number, 'citations_on' => $day])->save();
            $this->get('/database/'.$entry->slug)->assertSee($line, false);
        }
        foreach ([0, null] as $number) {
            $entry->forceFill(['citations' => $number])->save();
            $this->get('/database/'.$entry->slug)->assertOk()->assertDontSee('<dt>Cited</dt>', false);
        }
    }

    public function test_the_search_counts_the_reviewed_works_and_links_to_them(): void
    {
        Publication::factory()->create(['title' => 'Alpha book', 'type' => 'book']);
        Publication::factory()->create(['title' => 'Beta article']);
        Publication::factory()->open()->create(['title' => 'Gamma article']);
        Publication::factory()->open()->create(['title' => 'Delta article']);
        Publication::factory()->unclear()->create(['title' => 'Epsilon article']);

        $this->get('/database')->assertSee('All 4 entries, <a href="'.route('database.index', ['reviewed' => 1]).'">2 of them reviewed</a>', false)
            ->assertSee('Works marked “Not reviewed yet” come from the ERN literature database');
        $this->get('/database?type=article&sort=old')->assertSee('3 of 4 entries, <a href="'.e(route('database.index', ['type' => 'article', 'sort' => 'old', 'reviewed' => 1])).'">1 of them reviewed</a>', false);
        $this->get('/database?reviewed=1')->assertSee('2 of 4 entries')->assertDontSee('of them reviewed')->assertDontSee('Gamma article');
        // Everything that was found is reviewed: nothing to say.
        $this->get('/database?type=book')->assertSee('1 of 4 entries')->assertDontSee('of them reviewed');
        $this->get('/database?type=thesis')->assertOk()->assertDontSee('of them');
    }

    public function test_the_member_filter_new_counts_in_the_reviewed_works_too(): void
    {
        Publication::factory()->create(['added_at' => now()->subDay()]);
        Publication::factory()->open()->create(['added_at' => now()->subDay()]);
        Publication::factory()->create(['added_at' => null]);

        $this->actingAs(User::factory()->create())->get('/database?new=1')->assertSee('2 of 3 entries')
            ->assertSee('<a href="'.e(route('database.index', ['new' => 1, 'reviewed' => 1])).'">1 of them reviewed</a>', false);
        $this->get('/database?new=1&reviewed=1')->assertSee('1 of 3 entries');
    }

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

    public function test_a_teaching_unit_marks_an_essential_reading_nobody_has_reviewed(): void
    {
        $unit = TeachingUnit::factory()->ready()->create();
        $open = Publication::factory()->open()->create(['title' => 'Open invented reading']);
        $reviewed = Publication::factory()->create(['title' => 'Reviewed invented reading']);
        $unit->publications()->sync([$open->id => ['position' => 1], $reviewed->id => ['position' => 2]]);

        $html = (string) $this->get(route('teaching.show', $unit->slug))->assertOk()->assertSee('Reviewed invented reading')->getContent();
        $this->assertSame(1, substr_count($html, '· not reviewed yet'));
        $this->assertMatchesRegularExpression('/Open invented reading<span[^>]*>[^<]*· not reviewed yet/', $html);

        $list = collect(Package::files($unit))->flatten()->filter(fn ($text) => is_string($text) && str_contains($text, 'BibTeX of the essential readings'))->implode('');
        $this->assertSame(1, substr_count($list, 'Not reviewed yet'));

        $page = $this->actingAs(User::factory()->withRoles(Role::LectureTeam)->create())->get('/admin/teaching/units/'.$unit->id)->assertOk();
        $this->assertSame(1, substr_count((string) $page->getContent(), self::TAG));
        $unit->publications()->detach();
        $page = $this->get('/admin/teaching/units/'.$unit->id.'?q=invented')->assertOk()->assertSee('Reviewed invented reading');
        $this->assertSame(1, substr_count((string) $page->getContent(), self::TAG));
    }

    public function test_a_database_that_is_all_reviewed_says_nothing_about_it(): void
    {
        Publication::factory()->count(2)->create();

        $this->get('/database')->assertSee('All 2 entries')->assertDontSee('of them reviewed')->assertDontSee('Works marked');
    }

    public function test_works_of_the_literature_database_are_in_no_feed_no_new_list_and_no_mail(): void
    {
        Publication::factory()->literature()->open()->create(['title' => 'Old work from the import']);
        Publication::factory()->literature()->create(['title' => 'Accepted work from the import']);

        $this->get(route('feed.database'))->assertOk()->assertDontSee('from the import');
        $this->assertSame(0, NewArticles::count());
        $this->actingAs(User::factory()->create())->get('/database?new=1')->assertSee('0 of 2 entries');
        $this->assertSame(0, app(PublicationSearch::class)->countAddedBetween(PublicationQuery::fromArray([]), now()->subYear(), now()->addDay()));
    }
}
