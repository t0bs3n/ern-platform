<?php

namespace Tests\Feature;

use App\Models\News;
use Database\Seeders\ContentSeeder;
use Database\Seeders\NewsPosts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** R1-71: the news posts of the old website, with their full texts. */
class OldNewsPostsTest extends TestCase
{
    use RefreshDatabase;

    private const LEFT_OUT = '/2020/07/09/esports-and-the-crisis-of-masculinity-in-games/';

    private const GOT_INVOLVED = 'get-involved-with-the-esports-research-network-ern-board';

    private function bringOver(): void
    {
        (require database_path('migrations/2027_02_04_100000_bring_over_the_old_news_posts.php'))->up();
    }

    /** The news as a server holds them that loaded the content before R1-71. */
    private function loadedBefore(): void
    {
        $migration = require database_path('migrations/2027_02_04_100000_bring_over_the_old_news_posts.php');
        $slugs = (new \ReflectionClass($migration))->getConstant('LOADED_BEFORE');
        foreach (NewsPosts::all() as $post) {
            if (in_array($post['slug'], $slugs, true)) {
                DB::table('news')->insert([...array_diff_key($post, ['old_address' => 1]), 'body' => $post['summary'], 'status' => 'published', 'published_at' => $post['published_at'].' 09:00:00']);
            }
        }
        $this->assertSame(10, News::count());
    }

    public function test_every_post_of_the_old_website_is_there_with_a_full_text(): void
    {
        $this->seed(ContentSeeder::class);
        $list = preg_grep('#^/\d{4}/#', file(base_path('docs/old-site-addresses.txt'), FILE_IGNORE_NEW_LINES));
        $this->assertCount(69, $list);
        // One post stays off the platform (decided by Tobi on 22 December 2026).
        $list = array_diff($list, [self::LEFT_OUT]);
        $this->get(self::LEFT_OUT)->assertNotFound();
        $this->assertSame(68, News::published()->count());

        foreach ($list as $address) {
            [, $year, $month, $day, $slug] = explode('/', $address);
            $this->get($address)->assertStatus(301)->assertRedirect(route('news.show', $slug));
            $post = News::where('slug', $slug)->sole();
            $this->assertSame("$year-$month-$day 09:00", $post->published_at->format('Y-m-d H:i'), $slug);
            $this->assertGreaterThan(strlen($post->summary), strlen($post->body), $slug);
            $this->get(route('news.show', $slug))->assertOk()->assertDontSee('<iframe', false)->assertDontSee('&lt;', false);
        }
    }

    public function test_no_text_loads_something_from_elsewhere_or_shows_a_private_address(): void
    {
        foreach (NewsPosts::all() as $post) {
            $text = $post['body'];
            $this->assertDoesNotMatchRegularExpression('/<[a-z\/!]|!\[|et_pb_|safelinks|%40|fbclid|_ga=|redir_token|google\.com\/url|[?&]si=|ref_src/i', $text, $post['slug']);
            // A link to a page of ours is a path. The old test address of the old website is gone after the move.
            $this->assertDoesNotMatchRegularExpression('#\]\(https?://(www\.)?esportsresearch\.net|//v3\.esports#', $text, $post['slug']);
            preg_match_all('/[\w.+-]+@[\w-]+(?:\.[\w-]+)+/', $text, $found);
            foreach ($found[0] as $address) {
                $this->assertStringEndsWith('@esportsresearch.net', $address, $post['slug']);
            }
            // The role may be mentioned, never next to a name.
            $this->assertStringNotContainsStringIgnoringCase('ombudsperson', str_replace('The Ombudsperson and auditor continues in office.', '', $text), $post['slug']);
            preg_match_all('/\]\((https?:[^)\s]*)/', $text, $links);
            foreach ($links[1] as $link) {
                $this->assertMatchesRegularExpression('#^https?://[a-z0-9-]+(\.[a-z0-9-]+)+([/?\#]|$)#i', $link, $post['slug']);
            }
        }
    }

    public function test_links_inside_the_texts_lead_to_pages_that_answer(): void
    {
        $this->seed(ContentSeeder::class);
        $links = [];
        foreach (NewsPosts::all() as $post) {
            preg_match_all('#\]\((/[^)\s]*)\)#', $post['body'], $found);
            array_push($links, ...$found[1]);
        }
        $links = array_unique($links);
        $this->assertGreaterThan(5, count($links));
        foreach ($links as $link) {
            if (str_ends_with($link, '/book.pdf')) {
                continue; // The books are uploaded on the server (R4-36).
            }
            $this->assertContains($this->get($link)->getStatusCode(), [200, 301], $link);
        }
    }

    public function test_a_server_with_the_ten_summaries_gets_all_texts(): void
    {
        $this->loadedBefore();
        $this->bringOver();

        $this->assertSame(68, News::published()->count());
        foreach (NewsPosts::all() as $post) {
            $this->assertSame($post['body'], News::where('slug', $post['slug'])->value('body'), $post['slug']);
        }
        $before = DB::table('news')->orderBy('id')->get()->toJson();
        $this->travel(1)->hours();
        $this->bringOver();
        $this->assertSame($before, DB::table('news')->orderBy('id')->get()->toJson());
    }

    public function test_a_post_that_an_editor_changed_or_deleted_stays_so(): void
    {
        $this->loadedBefore();
        News::where('slug', self::GOT_INVOLVED)->update(['body' => 'Our own text (example).']);
        News::where('slug', 'ernc24-ticket-information')->delete();
        $summary = News::where('slug', 'ernc24-conference-program')->value('summary');
        News::where('slug', 'ernc24-conference-program')->update(['body' => strtoupper($summary)]);
        News::where('slug', 'ernc24-accommodation-information')->update(['title' => 'Our own title (example)']);
        $this->bringOver();

        $this->assertSame(strtoupper($summary), News::where('slug', 'ernc24-conference-program')->value('body'));
        $own = News::where('slug', 'ernc24-accommodation-information')->sole();
        $this->assertSame($own->summary, $own->body);
        $this->assertSame('Our own text (example).', News::where('slug', self::GOT_INVOLVED)->value('body'));
        $this->assertFalse(News::where('slug', 'ernc24-ticket-information')->exists());
        $this->assertSame(67, News::count());
    }

    public function test_a_new_server_gets_nothing_from_the_migration(): void
    {
        $this->bringOver();

        $this->assertSame(0, News::count());
    }

    public function test_the_feed_and_the_home_page_show_the_newest_posts(): void
    {
        $this->travelTo('2026-12-22 12:00:00');
        $this->seed(ContentSeeder::class);

        $feed = $this->get('/feed/news.xml')->assertOk()->getContent();
        $this->assertSame(10, substr_count($feed, '<item>'));
        $this->assertStringContainsString('ERN elects its Board for 2027', $feed);
        $this->assertStringNotContainsString('Kick-Off Event at the ESL One Cologne', $feed);
        $this->get('/news?page=6')->assertOk()->assertSee('Kick-Off Event at the ESL One Cologne');
    }
}
