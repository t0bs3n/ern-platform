<?php

namespace Tests\Feature\Conference;

use App\Conference\PdfJs;
use App\Enums\Role;
use App\Http\Middleware\SecurityHeaders;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesBooks;
use Tests\TestCase;

/** R4-32: the viewer markup, the script tag, the page's own policy and the fallback. Invented data and an invented minimal PDF only. */
class BookViewerTest extends TestCase
{
    use MakesBooks;
    use RefreshDatabase;

    private Conference $conference;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->conference = Conference::factory()->create(['slug' => 'exview', 'name' => 'EXVIEW']);
    }

    private function withFile(): void
    {
        $this->makeBook($this->conference, 88);
    }

    private function bookTab(): string
    {
        return $this->get('/conferences/exview/book')->assertOk()->getContent();
    }

    public function test_the_book_tab_with_a_stored_pdf_holds_the_hidden_viewer_and_the_module_script(): void
    {
        $this->withFile();

        $html = $this->bookTab();

        $this->assertMatchesRegularExpression('#<div class="x-pdf" id="pdf" hidden data-src="/conferences/exview/book\.pdf" data-pdfjs="/vendor/pdfjs/'.preg_quote(PdfJs::VERSION, '#').'/pdf\.min\.mjs" data-worker="/vendor/pdfjs/'.preg_quote(PdfJs::VERSION, '#').'/pdf\.worker\.min\.mjs"#', $html);
        $this->assertMatchesRegularExpression('#<script type="module" src="http[^"]*/js/pdf-viewer\.js\?v=\d+"></script>#', $html);
        $this->assertSame(1, substr_count($html, 'pdf-viewer.js'));
        foreach (['id="pdf-prev"', 'id="pdf-next"', 'id="pdf-page"', 'id="pdf-q"', 'id="pdf-match"', 'id="pdf-zoom-out"', 'id="pdf-zoom-in"', 'id="pdf-hits"', 'id="pdf-pages"'] as $part) {
            $this->assertStringContainsString($part, $html, $part);
        }
        $this->assertStringContainsString('max="88"', $html);
        $this->assertStringContainsString('tabindex="0" role="region" aria-label="EXVIEW Book of Abstracts, 88 pages."', $html);
    }

    public function test_the_open_button_and_the_failure_line_are_in_the_html(): void
    {
        $this->withFile();

        $html = $this->bookTab();

        $this->assertStringContainsString('class="btn btn-primary x-btn-sm x-book-open" href="'.url('/conferences/exview/book.pdf').'" target="_blank" rel="noopener"', $html);
        $this->assertMatchesRegularExpression('#<p class="x-small" id="pdf-failed" role="status" hidden>The viewer could not open this file\. <a href="[^"]*/conferences/exview/book\.pdf" target="_blank" rel="noopener">Open the PDF in a new tab<span class="x-vh"> \(opens in a new tab\)</span></a>\.</p>#', $html);
        $this->assertStringContainsString('id="pdf-note" hidden>The search finds the pages on which all your words appear.</p>', $html);
    }

    public function test_the_viewer_wording_is_in_the_template(): void
    {
        $this->withFile();

        $this->get('/conferences/exview/book')->assertOk()
            ->assertSee('aria-label="Previous page"', false)->assertSee('aria-label="Next page"', false)
            ->assertSee('aria-label="Zoom out"', false)->assertSee('aria-label="Zoom in"', false)
            ->assertSee('placeholder="Search in this book"', false)->assertSee('Next match')
            ->assertSee('Loading the Book of Abstracts')
            ->assertSee('data-found-many="Found on :n pages."', false)->assertSee('data-found-one="Found on 1 page."', false)
            ->assertSee('data-found-none="Not found in this book."', false)->assertSee('data-reading="Still reading the book: page :i of :n."', false)
            ->assertSee('data-clear="Clear the search"', false)->assertSee('data-more="and :n more pages"', false)
            ->assertSee('data-range="This book has pages 1 to :n."', false)->assertSee('data-canvas="Page :n of the Book of Abstracts"', false);
    }

    public function test_no_viewer_and_no_script_when_only_the_old_site_link_exists(): void
    {
        $this->conference->forceFill(['book_pdf_url' => 'https://example.org/old-book.pdf'])->save();

        $response = $this->get('/conferences/exview/book')->assertOk()->assertSee('Open the PDF in a new tab')
            ->assertDontSee('id="pdf"', false)->assertDontSee('pdf-viewer.js')->assertDontSee('pdf-failed');

        $this->assertSame(SecurityHeaders::CSP, $response->headers->get('Content-Security-Policy'));
    }

    public function test_no_viewer_script_on_the_summary_and_abstracts_tabs_and_an_upcoming_conference(): void
    {
        $this->withFile();
        ConferenceAbstract::factory()->published()->create(['conference_id' => $this->conference->id, 'title' => 'Invented entry for the viewer']);
        Conference::factory()->upcoming()->create(['slug' => 'exnext', 'name' => 'EXNEXT']);

        foreach (['/conferences/exview', '/conferences/exview/summary', '/conferences/exview/abstracts', '/conferences/exnext'] as $address) {
            $response = $this->get($address)->assertOk()->assertDontSee('pdf-viewer.js')->assertDontSee('id="pdf"', false)->assertDontSee('/vendor/pdfjs/');
            $this->assertSame(SecurityHeaders::CSP, $response->headers->get('Content-Security-Policy'), $address);
        }
    }

    public function test_script_and_worker_addresses_are_under_vendor_pdfjs_with_the_readme_version(): void
    {
        $this->withFile();
        $readme = (string) file_get_contents(public_path('vendor/pdfjs/README.md'));
        preg_match('/- Version: \*\*([0-9.]+)\*\*/', $readme, $found);

        $html = $this->bookTab();

        $this->assertSame($found[1], PdfJs::VERSION);
        $this->assertStringContainsString('data-pdfjs="/vendor/pdfjs/'.$found[1].'/pdf.min.mjs"', $html);
        $this->assertStringContainsString('data-worker="/vendor/pdfjs/'.$found[1].'/pdf.worker.min.mjs"', $html);
        $this->assertFileExists(public_path('vendor/pdfjs/'.$found[1].'/pdf.min.mjs'));
        $this->assertFileExists(public_path('vendor/pdfjs/'.$found[1].'/pdf.worker.min.mjs'));
    }

    public function test_no_src_or_data_address_on_the_tab_points_outside_the_site(): void
    {
        $this->withFile();

        $html = $this->bookTab();

        preg_match_all('/\b(?:src|data-src|data-pdfjs|data-worker|action)="([^"]*)"/', $html, $found);
        $this->assertNotEmpty($found[1]);
        foreach ($found[1] as $address) {
            $this->assertDoesNotMatchRegularExpression('#^(?:https?:)?//(?!'.preg_quote(parse_url(url('/'), PHP_URL_HOST), '#').'(?:[:/]|$))#', $address, $address);
            $this->assertStringNotContainsString('data:', $address);
        }
        $this->assertDoesNotMatchRegularExpression('#<(?:script|link)[^>]+(?:cdn|googleapis|unpkg|jsdelivr|cloudflare)#i', $html);
    }

    public function test_the_tab_policy_is_the_site_policy_plus_worker_src_self(): void
    {
        $this->withFile();

        $policy = $this->get('/conferences/exview/book')->assertOk()->headers->get('Content-Security-Policy');

        $this->assertSame(SecurityHeaders::CSP."; worker-src 'self'", $policy);
        $this->assertStringContainsString("script-src 'self';", $policy);
        $this->assertStringNotContainsString('blob:', $policy);
        $this->assertStringNotContainsString('eval', $policy);
        $this->assertStringNotContainsString('http:', $policy);
        $this->assertSame(substr_count(SecurityHeaders::CSP, 'data:'), substr_count($policy, 'data:'));
        $this->assertSame(substr_count(SecurityHeaders::CSP, 'https://'), substr_count($policy, 'https://'));
    }

    public function test_other_tabs_and_the_book_file_do_not_carry_the_viewer_policy(): void
    {
        $this->withFile();

        foreach (['/conferences/exview', '/conferences/exview/summary', '/conferences/exview/book.pdf'] as $address) {
            $policy = $this->get($address)->headers->get('Content-Security-Policy');
            $this->assertStringNotContainsString('worker-src', (string) $policy, $address);
        }
    }

    public function test_book_pdf_keeps_its_own_policy(): void
    {
        $this->withFile();

        $this->get('/conferences/exview/book.pdf')->assertOk()->assertHeader('Content-Security-Policy', SecurityHeaders::BOOK_PDF_CSP);
    }

    public function test_guest_member_and_admin_get_the_same_viewer(): void
    {
        $this->withFile();
        $guest = $this->bookTab();
        $member = $this->actingAs(User::factory()->withRoles(Role::Member)->create())->get('/conferences/exview/book')->assertOk()->getContent();
        $admin = $this->actingAs(User::factory()->withRoles(Role::Admin)->create())->get('/conferences/exview/book')->assertOk()->getContent();

        foreach ([$member, $admin] as $html) {
            $this->assertStringContainsString('id="pdf" hidden', $html);
            $this->assertStringContainsString('pdf-viewer.js', $html);
        }
        $this->assertStringContainsString('id="pdf" hidden', $guest);
    }

    public function test_signed_in_visitor_gets_the_viewer_policy_and_no_store(): void
    {
        $this->withFile();

        $response = $this->actingAs(User::factory()->withRoles(Role::Member)->create())->get('/conferences/exview/book')->assertOk();

        $this->assertSame(SecurityHeaders::BOOK_VIEWER_CSP, $response->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_draft_conference_book_tab_answers_404_for_guest_member_and_conference_team(): void
    {
        $draft = Conference::factory()->draft()->create(['slug' => 'exdraft', 'name' => 'EXDRAFT']);
        $this->makeBook($draft, 10);

        $this->get('/conferences/exdraft/book')->assertNotFound();
        $this->actingAs(User::factory()->withRoles(Role::Member)->create())->get('/conferences/exdraft/book')->assertNotFound();
        $this->actingAs(User::factory()->withRoles(Role::ConferenceTeam)->create())->get('/conferences/exdraft/book')->assertNotFound();
    }

    public function test_an_unknown_tab_and_a_book_tab_without_file_or_link_answer_404(): void
    {
        $this->get('/conferences/exview/book')->assertNotFound();
        $this->get('/conferences/exview/viewer')->assertNotFound();
    }

    public function test_exactly_one_h1(): void
    {
        $this->withFile();

        $this->assertSame(1, substr_count($this->bookTab(), '<h1'));
    }

    public function test_no_unescaped_output_in_the_book_view(): void
    {
        $source = (string) file_get_contents(resource_path('views/conferences/book.blade.php'));

        $this->assertStringNotContainsString('{!!', $source);
    }

    public function test_the_conference_name_is_escaped_in_the_region_label(): void
    {
        $this->conference->forceFill(['name' => 'EX"><b>X'])->save();
        $this->withFile();

        $html = $this->bookTab();

        $this->assertStringNotContainsString('aria-label="EX"><b>', $html);
        $this->assertStringContainsString('aria-label="EX&quot;&gt;&lt;b&gt;X Book of Abstracts', $html);
    }
}
