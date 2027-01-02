<?php

namespace Tests\Feature\Conference;

use App\Enums\Role;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesBooks;
use Tests\TestCase;

/** R4-19: the tab "Book as PDF" or "Book of Abstracts", the summary aside and the overview badge. Invented data only. */
class BookTabTest extends TestCase
{
    use MakesBooks;
    use RefreshDatabase;

    private Conference $conference;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->conference = Conference::factory()->create(['slug' => 'exbook', 'name' => 'EXBOOK']);
    }

    private function withAbstracts(): void
    {
        ConferenceAbstract::factory()->published()->create(['conference_id' => $this->conference->id, 'title' => 'Invented entry for the book']);
    }

    public function test_past_conference_with_abstracts_shows_the_tab_book_as_pdf(): void
    {
        $this->withAbstracts();
        $this->makeBook($this->conference, 88);

        $this->get('/conferences/exbook/book')->assertOk()->assertSee('Book as PDF')->assertDontSee('Book of Abstracts</a>', false);
        $html = $this->get('/conferences/exbook/summary')->assertOk()->getContent();
        $this->assertLessThan(strpos($html, 'Summary</a>'), strpos($html, 'Abstracts and talks ('));
        $this->assertLessThan(strpos($html, 'Book as PDF</a>'), strpos($html, 'Summary</a>'));
    }

    public function test_past_conference_without_abstracts_shows_summary_and_book_of_abstracts_tabs(): void
    {
        $this->makeBook($this->conference, 88);

        $this->get('/conferences/exbook')->assertOk()->assertSee('Summary</a>', false)->assertSee('Book of Abstracts</a>', false)
            ->assertDontSee('Abstracts and talks')->assertDontSee('Book as PDF');
    }

    public function test_the_tab_shows_the_pages_line_and_the_button_to_book_pdf(): void
    {
        $this->makeBook($this->conference, 88);

        $html = $this->get('/conferences/exbook/book')->assertOk()
            ->assertSeeInOrder(['88 pages.', 'PDF, 1 KB.'])->assertSee('Open the PDF in a new tab')->assertSee('id="book"', false)
            ->assertDontSee('role="tabpanel"', false)->assertSee('Open the PDF in a new tab</a>', false)->getContent();
        $this->assertStringContainsString('class="btn btn-primary x-btn-sm x-book-open" href="'.url('/conferences/exbook/book.pdf').'" target="_blank" rel="noopener"', $html);
    }

    public function test_without_a_file_the_button_links_to_book_pdf_url_without_a_pages_line(): void
    {
        $this->conference->forceFill(['book_pdf_url' => 'https://example.org/old/book.pdf'])->save();

        $html = $this->get('/conferences/exbook/book')->assertOk()->assertSee('Open the PDF in a new tab</a>', false)->assertDontSee(' pages.')->getContent();
        $this->assertStringContainsString('href="https://example.org/old/book.pdf" target="_blank" rel="noopener noreferrer"', $html);
    }

    public function test_a_missing_file_falls_back_to_book_pdf_url(): void
    {
        $this->conference->forceFill(['book_pdf_url' => 'https://example.org/old/book.pdf'])->save();
        Storage::disk('local')->delete($this->makeBook($this->conference->fresh(), 40));

        $this->get('/conferences/exbook/book')->assertOk()->assertSee('https://example.org/old/book.pdf')->assertDontSee('40 pages');
        $this->get('/conferences/exbook/book.pdf')->assertNotFound();
    }

    public function test_without_file_and_url_there_is_no_tab_and_book_answers_404(): void
    {
        $this->get('/conferences/exbook/book')->assertNotFound();
        $this->get('/conferences/exbook')->assertOk()->assertDontSee('Book of Abstracts</a>', false)->assertDontSee('x-tabs');
    }

    public function test_upcoming_and_draft_conferences_answer_404_on_the_book_tab(): void
    {
        $upcoming = Conference::factory()->upcoming()->create(['slug' => 'exup', 'name' => 'EXUP']);
        $this->makeBook($upcoming);
        $draft = Conference::factory()->draft()->create(['slug' => 'exdraft', 'name' => 'EXDRAFT']);
        $this->makeBook($draft);

        $this->get('/conferences/exup/book')->assertNotFound();
        $this->get('/conferences/exdraft/book')->assertNotFound();
    }

    public function test_the_summary_aside_uses_the_same_address(): void
    {
        $this->makeBook($this->conference);
        $html = $this->get('/conferences/exbook/summary')->assertOk()->assertSee('Read the Book of Abstracts')->getContent();
        $this->assertStringContainsString('href="'.url('/conferences/exbook/book.pdf').'" target="_blank" rel="noopener"', $html);

        Storage::disk('local')->delete($this->conference->fresh()->book_pdf_path);
        $this->conference->forceFill(['book_pdf_url' => 'https://example.org/old/book.pdf'])->save();
        $this->get('/conferences/exbook/summary')->assertSee('href="https://example.org/old/book.pdf" target="_blank" rel="noopener noreferrer"', false);
    }

    public function test_the_overview_badge_links_to_the_book_tab(): void
    {
        $this->makeBook($this->conference);

        $this->get('/conferences')->assertOk()->assertSee('href="'.url('/conferences/exbook/book').'" class="badge-circle">Abstracts (PDF)', false);

        $this->withAbstracts();
        $this->get('/conferences')->assertDontSee('Abstracts (PDF)');
    }

    public function test_the_default_tab_is_unchanged(): void
    {
        $this->makeBook($this->conference);
        $this->get('/conferences/exbook')->assertOk()->assertSee('Conference Overview');

        $this->withAbstracts();
        $this->get('/conferences/exbook')->assertOk()->assertSee('Invented entry for the book')->assertDontSee('Conference Overview');
        $this->get('/conferences/exbook/other')->assertNotFound();
    }

    public function test_exactly_one_h1_and_no_outside_address_on_the_tab(): void
    {
        $this->makeBook($this->conference);

        $html = $this->get('/conferences/exbook/book')->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertDoesNotMatchRegularExpression('#<(script|iframe|img|link|embed|object)[^>]+(src|href)="https?://(?!'.preg_quote(parse_url(url('/'), PHP_URL_HOST), '#').')#', $html);
    }

    public function test_the_admin_index_card_and_nav_link_to_the_book_page(): void
    {
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();

        $this->actingAs($team)->get('/admin/conference')->assertOk()
            ->assertSee('Book of Abstracts')->assertSee('Upload the PDF and publish the abstracts as pages.')
            ->assertSee('href="'.url('/admin/conference/exbook/book').'"', false);
        $this->actingAs($team)->get('/admin/conference/exbook/book')->assertOk()->assertSee('Book of Abstracts: EXBOOK')
            ->assertSee('href="'.url('/admin/conference/exbook/book').'" aria-current="page">Book</a>', false);
        $this->actingAs($team)->get('/admin/conference/exbook/program')->assertOk()->assertSee('>Book</a>', false);
    }
}
