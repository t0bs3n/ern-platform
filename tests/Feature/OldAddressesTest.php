<?php

namespace Tests\Feature;

use App\Models\Conference;
use App\Models\News;
use Database\Seeders\ContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesBooks;
use Tests\TestCase;

class OldAddressesTest extends TestCase
{
    use MakesBooks;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ContentSeeder::class);
        config(['ern.concern.address' => 'ombudsperson@example.test']);
        // After the move the old website's address is our own (R1-64).
        config(['ern.submission_url' => config('app.url').'/submission/']);
        // R4-36: the old book addresses lead to the uploaded books; on live every book is uploaded before going live.
        Storage::fake('local');
        foreach (['ernc21', 'ernc22', 'ernc24', 'ernc25', 'ernc26'] as $slug) {
            $this->makeBook(Conference::where('slug', $slug)->firstOrFail());
        }
    }

    public function test_an_old_book_address_without_an_uploaded_book_ends_at_not_found(): void
    {
        // The state on live until the team uploads the book (R4-31): one redirect, then a plain "not found".
        Conference::where('slug', 'ernc21')->firstOrFail()->forceFill(['book_pdf_path' => null])->save();

        $this->get('/wp-content/uploads/2026/02/ERNC21-Book-of-Abstracts.pdf')->assertStatus(301)->assertRedirect('/conferences/ernc21/book.pdf');
        $this->get('/conferences/ernc21/book.pdf')->assertNotFound();
    }

    public function test_each_old_book_address_leads_to_the_book_of_its_conference(): void
    {
        $seeded = json_decode((string) file_get_contents(database_path('seeders/content/conferences.json')), true);
        $conferences = $seeded['conferences'] ?? $seeded;
        $withBook = 0;

        foreach ($conferences as $conference) {
            if (empty($conference['book_pdf_url'])) {
                // A conference without an old book file has no line (ERNC27).
                $this->assertNotContains('/conferences/'.$conference['slug'].'/book.pdf', config('redirects'));

                continue;
            }
            $withBook++;
            $old = (string) parse_url($conference['book_pdf_url'], PHP_URL_PATH);
            $new = '/conferences/'.$conference['slug'].'/book.pdf';
            $this->assertSame($new, config('redirects')[ltrim($old, '/')] ?? null, $old);
            $this->get($old)->assertStatus(301)->assertRedirect($new);
            $this->get($new)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        }
        $this->assertSame(5, $withBook);
    }

    public function test_each_listed_address_redirects_once_permanently_to_a_page_that_answers(): void
    {
        $this->assertNotEmpty(config('redirects'));

        foreach (config('redirects') as $old => $new) {
            foreach (['/'.$old, '/'.$old.'/'] as $address) {
                $response = $this->get($address);
                $response->assertStatus(301)->assertRedirect($new);

                // Once: the target answers directly, with no second redirect.
                $this->get($new)->assertOk();
            }
        }
    }

    public function test_the_known_addresses_of_the_task_work(): void
    {
        $this->get('/conference')->assertRedirect('/conferences')->assertStatus(301);
        $this->get('/getinvolved/')->assertRedirect('/get-involved');
        $this->get('/concern/')->assertRedirect('/report-a-concern')->assertStatus(301);
        $this->get('/concern')->assertRedirect('/report-a-concern')->assertStatus(301);

        // Same address on the new site: no redirect needed.
        foreach (['/about', '/get-involved', '/news', '/imprint', '/about/', '/imprint/'] as $same) {
            $this->get($same)->assertOk();
        }
    }

    public function test_old_news_addresses_lead_to_the_post(): void
    {
        foreach (json_decode(file_get_contents(database_path('seeders/content/news.json')), true) as $post) {
            $path = parse_url($post['old_address'], PHP_URL_PATH);

            $response = $this->get($path);
            $response->assertStatus(301);
            $this->assertSame(route('news.show', $post['slug']), $response->headers->get('Location'));
            $this->get(route('news.show', $post['slug']))->assertOk();
        }
    }

    public function test_an_old_news_address_without_a_public_post_answers_404(): void
    {
        $this->get('/2026/01/01/a-post-that-never-existed/')->assertNotFound();

        News::where('slug', 'get-involved-with-the-esports-research-network-ern-board')->update(['status' => News::DRAFT]);
        $this->get('/2026/08/10/get-involved-with-the-esports-research-network-ern-board/')->assertNotFound();
    }

    public function test_redirects_go_only_to_addresses_on_this_site(): void
    {
        foreach (config('redirects') as $new) {
            $this->assertMatchesRegularExpression('#^/(?![/\\\\])#', $new);
        }
    }

    /** R1-70: the old website redirects /about to /about/ for good. The opposite rule here would send a browser round in a circle. */
    public function test_the_server_rules_do_not_strip_a_slash_and_lead_www_to_the_bare_domain(): void
    {
        $rules = (string) file_get_contents(public_path('.htaccess'));
        preg_match_all('/^\s*(Rewrite(?:Cond|Rule) .+)$/m', $rules, $m);

        $this->assertSame([
            'RewriteCond %{HTTP_HOST} ^www\.(.+)$ [NC]',
            'RewriteRule ^ https://%1%{REQUEST_URI} [L,R=301]',
        ], array_values(array_slice($m[1], 0, 2)));
        $this->assertCount(1, preg_grep('/R=301/', $m[1]));
    }

    public function test_the_old_feed_address_leads_to_the_news_feed(): void
    {
        $this->get('/feed/')->assertStatus(301)->assertRedirect('/feed/news.xml');
    }

    public function test_every_page_of_the_old_website_has_an_answer(): void
    {
        $list = file(base_path('docs/old-site-addresses.txt'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $pages = array_filter($list, fn (string $line) => preg_match('#^/(?!\d{4}/)#', $line) === 1);
        $this->assertGreaterThan(10, count($pages));

        foreach ($pages as $address) {
            $this->assertContains($this->get($address)->getStatusCode(), [200, 301], $address);
        }
    }
}
