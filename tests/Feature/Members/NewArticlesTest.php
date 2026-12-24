<?php

namespace Tests\Feature\Members;

use App\Enums\Role;
use App\Models\Publication;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NewArticlesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-03-10 12:00');
    }

    /** @param array<string, mixed> $state */
    private function pub(string $title, string $daysAgo = '5', string $source = 'crossref', array $state = []): Publication
    {
        return Publication::factory()->create($state + [
            'title' => $title, 'source' => $source,
            'added_at' => $daysAgo === 'null' ? null : now()->subDays((int) $daysAgo),
        ]);
    }

    public function test_it_lists_only_what_the_database_took_in_from_the_three_sources_in_60_days(): void
    {
        $this->pub('Shown crossref', '5', 'crossref');
        $this->pub('Shown openalex', '10', 'openalex');
        $this->pub('Shown pubmed', '59', 'pubmed');
        $this->pub('Shown on the last day', '60', 'crossref');
        $this->pub('Old article', '61', 'crossref');
        $this->pub('Added by hand', '5', 'manual');
        $this->pub('First import', 'null', 'import');
        $this->pub('First import with a date', '5', 'import');
        $this->pub('Hidden article', '5', 'crossref', ['status' => Publication::HIDDEN]);
        $this->pub('Merged article', '5', 'crossref', ['status' => Publication::MERGED]);

        $response = $this->actingAs(User::factory()->create())->get('/members/articles')->assertOk();
        $response->assertSeeInOrder(['Shown crossref', 'Shown openalex', 'Shown pubmed', 'Shown on the last day']);
        foreach (['Old article', 'Added by hand', 'First import', 'Hidden article', 'Merged article'] as $absent) {
            $response->assertDontSee($absent);
        }
    }

    public function test_the_order_is_newest_first_then_by_id_and_rows_link_to_the_database(): void
    {
        $older = $this->pub('Zeta older', '20');
        $first = $this->pub('Alpha same day first', '3');
        $second = $this->pub('Beta same day second', '3');
        $newest = $this->pub('Omega newest', '1');

        $this->actingAs(User::factory()->create())->get('/members/articles')
            ->assertSeeInOrder(['Omega newest', 'Beta same day second', 'Alpha same day first', 'Zeta older'])
            ->assertSee('href="'.url('/database/'.$newest->slug).'"', false)
            ->assertSee('href="'.url('/database/'.$older->slug).'"', false);
        $this->assertGreaterThan($first->id, $second->id);
    }

    public function test_the_lead_line_and_the_tab_show_the_same_count_and_the_window_start(): void
    {
        foreach (range(1, 3) as $n) {
            $this->pub("Counted $n", (string) $n);
        }
        $this->pub('Not counted', '90');
        $me = User::factory()->create();

        $this->actingAs($me)->get('/members/articles')->assertOk()
            ->assertSee('3 articles since 9 January 2027, picked up automatically from Crossref, OpenAlex and PubMed. A click opens the entry in the database.')
            ->assertSee('New articles <small>3</small>', false);
        $this->get('/members')->assertSee('New articles <small>3</small>', false);
    }

    public function test_one_article_is_singular_and_none_shows_the_empty_text(): void
    {
        $me = User::factory()->create();
        $this->actingAs($me)->get('/members/articles')->assertOk()
            ->assertSee('No new articles in the last 60 days.')
            ->assertSee('0 articles since');
        $this->pub('Only one');
        $this->get('/members/articles')->assertSee('1 article since')->assertDontSee('No new articles');
    }

    public function test_the_row_shows_the_venue_before_the_first_comma_the_authors_and_open_access(): void
    {
        $this->pub('Open one', '2', 'crossref', ['venue' => 'Games and Culture, 12(3)', 'authors' => 'Invented, A.', 'open_access' => true]);
        $this->pub('Closed one', '3', 'crossref', ['open_access' => false]);

        $html = $this->actingAs(User::factory()->create())->get('/members/articles')->getContent();
        $this->assertStringContainsString('Games and Culture · added 8 March 2027', $html);
        $this->assertStringNotContainsString('12(3)', $html);
        $this->assertStringContainsString('Invented, A.', $html);
        $this->assertSame(1, substr_count($html, 'Open access'));
        $this->assertStringNotContainsString('First presented at ERNC26', $html);
    }

    public function test_text_from_outside_is_shown_as_text(): void
    {
        $this->pub('<script>alert(1)</script> Tricky', '2', 'crossref', ['authors' => '<b>Bold</b>, A.', 'venue' => '<i>Venue</i>, 1']);

        $html = $this->actingAs(User::factory()->create())->get('/members/articles')->getContent();
        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; Tricky', $html);
        $this->assertStringNotContainsString('<b>Bold</b>', $html);
        $this->assertStringContainsString('&lt;i&gt;Venue&lt;/i&gt;', $html);
    }

    public function test_the_page_has_one_h1_and_marks_its_tab_as_current(): void
    {
        $html = $this->actingAs(User::factory()->create())->get('/members/articles')->getContent();
        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertStringContainsString('<h1 style="font-size:1.75rem">New articles</h1>', $html);
        $this->assertMatchesRegularExpression('#<a class="x-tab" href="[^"]*/members/articles" aria-current="page">New articles#', $html);
        preg_match('#<nav class="x-tabs x-many".*?</nav>#s', $html, $tabs);
        $this->assertSame(1, substr_count($tabs[0], 'aria-current="page"'));

        $overview = $this->get('/members')->getContent();
        $this->assertMatchesRegularExpression('#href="[^"]*/members" aria-current="page">Overview#', $overview);
        $this->assertDoesNotMatchRegularExpression('#/members/articles" aria-current#', $overview);
    }

    public function test_the_list_has_50_a_page_with_older_and_newer_links_and_a_constant_query_count(): void
    {
        foreach (range(1, 55) as $n) {
            $this->pub(sprintf('Paged article %02d', $n), (string) (1 + intdiv($n, 3)));
        }
        $me = User::factory()->create();
        $this->actingAs($me);

        $this->get('/members/articles')->assertOk(); // warm up: session and user lookups
        DB::enableQueryLog();
        DB::flushQueryLog();
        $first = $this->get('/members/articles')->assertOk();
        $queries55 = count(DB::getQueryLog());
        $first->assertSee('Older articles')->assertDontSee('Newer articles');
        $this->assertSame(50, substr_count($first->getContent(), 'class="x-item"'));

        $second = $this->get('/members/articles?page=2')->assertOk();
        $second->assertSee('Newer articles')->assertDontSee('Older articles');
        $this->assertSame(5, substr_count($second->getContent(), 'class="x-item"'));

        foreach (range(56, 80) as $n) {
            $this->pub(sprintf('More article %02d', $n), '2');
        }
        DB::flushQueryLog();
        $this->get('/members/articles')->assertOk();
        $this->assertSame($queries55, count(DB::getQueryLog()), 'The query count must not grow with the rows.');
    }

    public function test_the_route_is_not_taken_by_the_researcher_page(): void
    {
        $this->assertContains('articles', User::RESERVED_SLUGS);
        $this->assertContains('press', User::RESERVED_SLUGS);
        $this->actingAs(User::factory()->create())->get('/members/articles')->assertOk()->assertSee('New articles');
    }

    public function test_a_member_whose_name_folds_to_a_reserved_word_gets_another_address(): void
    {
        $this->assertMatchesRegularExpression('/\Aarticles-[a-z0-9]{6}\z/', User::uniqueSlug('Articles', ''));
        $this->assertMatchesRegularExpression('/\Apress-[a-z0-9]{6}\z/', User::uniqueSlug('Press', ''));
    }

    public function test_guests_are_sent_to_sign_in_and_ended_members_are_refused(): void
    {
        $this->pub('A secret title');
        $this->get('/members/articles')->assertRedirect('/members/sign-in');

        $this->actingAs(User::factory()->unapproved()->create())->get('/members/articles')->assertForbidden()->assertDontSee('A secret title');

        // An ended membership (membership_ended_at set) never reaches the page.
        $ended = User::factory()->create(['membership_ended_at' => now()]);
        $response = $this->actingAs($ended)->get('/members/articles');
        $this->assertNotSame(200, $response->getStatusCode());
        $response->assertDontSee('A secret title');
    }

    /** @return array<string, array{Role}> */
    public static function otherRoles(): array
    {
        return ['editor' => [Role::Editor], 'admin' => [Role::Admin], 'database lead' => [Role::DatabaseLead], 'reviewer' => [Role::Reviewer]];
    }

    #[DataProvider('otherRoles')]
    public function test_members_with_other_roles_pass_too(Role $role): void
    {
        $this->pub('Seen by every member');
        $this->actingAs(User::factory()->withRoles($role)->create())->get('/members/articles')->assertOk()->assertSee('Seen by every member');
    }
}
