<?php

namespace Tests\Feature\Conference;

use App\Conference\BookPdf;
use App\Enums\Role;
use App\Http\Middleware\SecurityHeaders;
use App\Models\Conference;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Support\MakesBooks;
use Tests\TestCase;

/** R4-19: the public address of the Book of Abstracts file. A few bytes of invented PDF, never a real book. */
class BookPdfTest extends TestCase
{
    use MakesBooks;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function conference(bool $upcoming = false): Conference
    {
        $factory = $upcoming ? Conference::factory()->upcoming() : Conference::factory();

        return $factory->create(['slug' => 'ernc26', 'name' => 'ERNC26']);
    }

    public function test_the_pdf_is_served_inline_with_its_headers(): void
    {
        $conference = $this->conference();
        $path = $this->makeBook($conference);

        $response = $this->get('/conferences/ernc26/book.pdf')->assertOk();

        $this->assertInstanceOf(BinaryFileResponse::class, $response->baseResponse);
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertSame('inline; filename=ernc26-book-of-abstracts.pdf', $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $cache = $response->headers->get('Cache-Control');
        $this->assertStringContainsString('public', $cache);
        $this->assertStringContainsString('max-age=3600', $cache);
        $this->assertSame((string) strlen(self::BOOK_PDF), $response->headers->get('Content-Length'));
        $this->assertSame(SecurityHeaders::BOOK_PDF_CSP, $response->headers->get('Content-Security-Policy'));
        $this->assertStringNotContainsString('sandbox', $response->headers->get('Content-Security-Policy'));
        $this->assertStringNotContainsString('object-src', $response->headers->get('Content-Security-Policy'));
        $this->assertSame('DENY', $response->headers->get('X-Frame-Options'));
        $this->assertSame(Storage::disk('local')->path($path), $response->baseResponse->getFile()->getPathname());
        $this->assertNotNull($response->headers->get('Last-Modified'));
    }

    public function test_no_cookie_and_no_session(): void
    {
        $this->makeBook($this->conference());

        $guest = $this->get('/conferences/ernc26/book.pdf')->assertOk();
        $this->assertSame([], $guest->headers->getCookies());
        $this->assertNull($guest->headers->get('Set-Cookie'));

        $member = $this->actingAs(User::factory()->withRoles(Role::ConferenceTeam)->create())->get('/conferences/ernc26/book.pdf')->assertOk();
        $this->assertSame([], $member->headers->getCookies());
        $this->assertStringNotContainsString('no-store', (string) $member->headers->get('Cache-Control'));
        $this->assertStringContainsString('max-age=3600', (string) $member->headers->get('Cache-Control'));
    }

    public function test_a_range_request_gets_206_with_the_bytes(): void
    {
        $this->makeBook($this->conference());

        $response = $this->get('/conferences/ernc26/book.pdf', ['Range' => 'bytes=0-7']);

        $response->assertStatus(206);
        $this->assertSame('bytes', $response->headers->get('Accept-Ranges'));
        $this->assertSame('bytes 0-7/'.strlen(self::BOOK_PDF), $response->headers->get('Content-Range'));
        $this->assertSame('%PDF-1.4', $response->streamedContent());
    }

    public function test_if_modified_since_gets_304(): void
    {
        $this->makeBook($this->conference());
        $first = $this->get('/conferences/ernc26/book.pdf')->assertOk();

        $this->get('/conferences/ernc26/book.pdf', ['If-Modified-Since' => $first->headers->get('Last-Modified')])->assertStatus(304)
            ->assertHeader('Content-Security-Policy', SecurityHeaders::BOOK_PDF_CSP);
    }

    /**
     * @return array<string, array{\Closure}> each closure gets the conference and makes the case
     */
    public static function refusedCases(): array
    {
        return [
            'a draft conference' => [function (Conference $c, $test) {
                $test->makeBook($c);
                $c->forceFill(['status' => Conference::DRAFT])->save();
            }],
            'no path' => [fn (Conference $c, $test) => null],
            'a missing file' => [function (Conference $c, $test) {
                Storage::disk('local')->delete($test->makeBook($c));
            }],
            'the path of another conference' => [function (Conference $c, $test) {
                $other = Conference::factory()->create();
                $path = 'conferences/'.$other->id.'/book-'.str_repeat('b', 40).'.pdf';
                Storage::disk('local')->put($path, 'x');
                $c->forceFill(['book_pdf_path' => $path, 'book_pdf_pages' => 3, 'book_pdf_bytes' => 1])->save();
            }],
            'a path outside the pattern' => [function (Conference $c, $test) {
                Storage::disk('local')->put('conferences/secret.txt', 'x');
                $c->forceFill(['book_pdf_path' => 'conferences/'.$c->id.'/../secret.txt', 'book_pdf_pages' => 3, 'book_pdf_bytes' => 1])->save();
            }],
            'a path with a short random part' => [function (Conference $c, $test) {
                $path = 'conferences/'.$c->id.'/book-abc.pdf';
                Storage::disk('local')->put($path, 'x');
                $c->forceFill(['book_pdf_path' => $path])->save();
            }],
        ];
    }

    #[DataProvider('refusedCases')]
    public function test_404_alike_for_every_case_that_must_not_serve(\Closure $case): void
    {
        $conference = $this->conference();
        $case($conference, $this);
        $unknown = $this->get('/conferences/ernc00/book.pdf')->assertNotFound();

        $response = $this->get('/conferences/ernc26/book.pdf')->assertNotFound();

        $this->assertSame($unknown->getContent(), $response->getContent());
        $this->assertNotSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertSame(SecurityHeaders::CSP, $response->headers->get('Content-Security-Policy'));
    }

    public function test_an_upcoming_conference_serves_its_uploaded_pdf(): void
    {
        $this->makeBook($this->conference(upcoming: true));

        $this->get('/conferences/ernc26/book.pdf')->assertOk();
    }

    public function test_the_book_policy_is_replaced_on_a_page_that_is_not_a_pdf(): void
    {
        Route::get('/__book-policy-test', fn () => response('<p>hello</p>', 200, ['Content-Security-Policy' => SecurityHeaders::BOOK_PDF_CSP]))->middleware('web');
        Route::get('/__book-policy-test-pdf', fn () => response('x', 200, ['Content-Type' => 'application/pdf', 'Content-Security-Policy' => SecurityHeaders::BOOK_PDF_CSP]))->middleware('web');

        $this->get('/__book-policy-test')->assertOk()->assertHeader('Content-Security-Policy', SecurityHeaders::CSP);
        $this->get('/__book-policy-test-pdf')->assertOk()->assertHeader('Content-Security-Policy', SecurityHeaders::BOOK_PDF_CSP);
    }

    public function test_a_304_from_another_route_gets_the_site_policy(): void
    {
        Route::get('/__book-policy-304', fn () => response('', 304, ['Content-Security-Policy' => SecurityHeaders::BOOK_PDF_CSP]))->middleware('web');

        $this->get('/__book-policy-304')->assertStatus(304)->assertHeader('Content-Security-Policy', SecurityHeaders::CSP);
    }

    public function test_sizes_are_counted_in_binary_units(): void
    {
        $this->assertSame('40.0 MB', BookPdf::sizeText(40 * 1024 * 1024));
        $this->assertSame('1 KB', BookPdf::sizeText(200));
        $this->assertSame('500 KB', BookPdf::sizeText(500 * 1024));
    }

    public function test_the_site_pages_keep_the_site_policy(): void
    {
        $this->conference();

        $this->get('/conferences/ernc26')->assertHeader('Content-Security-Policy', SecurityHeaders::CSP);
    }
}
