<?php

namespace Tests\Feature\Admin;

use App\Admin\LogLines;
use App\Enums\Role;
use App\Models\Conference;
use App\Models\ContentLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\MakesBooks;
use Tests\TestCase;

/** R4-19: upload, replace and remove the Book of Abstracts file. Invented PDFs, built in the test. */
class ConferenceBookTest extends TestCase
{
    use MakesBooks;
    use RefreshDatabase;

    private const ADDRESS = '/admin/conference/ernc27/book';

    private Conference $conference;

    private User $team;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo('2026-12-12 12:00');
        $this->conference = Conference::factory()->create(['slug' => 'ernc27', 'name' => 'ERNC27']);
        $this->team = User::factory()->withRoles(Role::ConferenceTeam)->create();
    }

    protected function tearDown(): void
    {
        $this->deleteBookTemps();
        parent::tearDown();
    }

    /** @param array<string, mixed> $data */
    private function upload(array $data)
    {
        return $this->actingAs($this->team)->post(self::ADDRESS, $data);
    }

    /** @return list<string> */
    private function files(): array
    {
        return Storage::disk('local')->allFiles();
    }

    private function row(): Conference
    {
        return $this->conference->fresh();
    }

    public function test_a_pdf_is_uploaded_to_private_storage_under_a_random_name(): void
    {
        $this->upload(['book' => $this->bookUpload(), 'pages' => 130])->assertRedirect(self::ADDRESS)->assertSessionHas('status', 'The PDF is uploaded.');

        $row = $this->row();
        $this->assertMatchesRegularExpression('#\Aconferences/'.$row->id.'/book-[A-Za-z0-9]{40}\.pdf\z#', $row->book_pdf_path);
        $this->assertSame([$row->book_pdf_path], $this->files());
        $this->assertSame(self::BOOK_PDF, Storage::disk('local')->get($row->book_pdf_path));
        $this->assertSame(130, $row->book_pdf_pages);
        $this->assertSame(strlen(self::BOOK_PDF), $row->book_pdf_bytes);
        $this->assertFalse(is_file(public_path($row->book_pdf_path)));
    }

    public function test_the_original_file_name_appears_nowhere(): void
    {
        $this->upload(['book' => $this->bookUpload('Hidden Original Name 4711.pdf'), 'pages' => 10])->assertSessionHasNoErrors();
        $this->actingAs($this->team)->get(self::ADDRESS)->assertOk()->assertDontSee('Hidden Original Name');

        foreach (['conferences', 'content_log', 'sessions'] as $table) {
            $this->assertStringNotContainsString('Hidden Original Name', json_encode(DB::table($table)->get()));
        }
        foreach ($this->files() as $file) {
            $this->assertStringNotContainsString('Hidden', $file);
        }
        $log = storage_path('logs/laravel.log');
        if (is_file($log)) {
            $this->assertStringNotContainsString('Hidden Original Name', (string) file_get_contents($log));
        }
    }

    public function test_the_upload_writes_one_content_log_line_with_ids_only(): void
    {
        $this->upload(['book' => $this->bookUpload(), 'pages' => 77])->assertSessionHasNoErrors();

        $lines = ContentLog::all();
        $this->assertCount(1, $lines);
        $this->assertSame(['conference', 'edited', $this->team->id, $this->conference->id], [$lines[0]->kind, $lines[0]->action, $lines[0]->actor_id, $lines[0]->item_id]);
        // Not "the text has no 77": an id may hold those digits.
        $this->assertSame(['id', 'actor_id', 'kind', 'item_id', 'action', 'created_at'], array_keys($lines[0]->getAttributes()));
        $this->assertStringContainsString('Edited conference '.$this->conference->id, LogLines::describe('content', $lines[0]));
    }

    public function test_replacing_deletes_the_old_file_after_the_commit(): void
    {
        $old = $this->makeBook($this->conference, 50);

        $this->upload(['book' => $this->bookUpload(content: self::BOOK_PDF.'%second'), 'pages' => 60])
            ->assertSessionHas('status', 'The PDF is replaced.');

        $row = $this->row();
        $this->assertNotSame($old, $row->book_pdf_path);
        $this->assertSame([$row->book_pdf_path], $this->files());
        $this->assertFalse(Storage::disk('local')->exists($old));
        $this->assertSame(60, $row->book_pdf_pages);
    }

    public function test_a_refused_replacement_keeps_the_old_file_and_leaves_no_new_file(): void
    {
        $old = $this->makeBook($this->conference, 50);

        $this->upload(['book' => $this->bookUpload('book.pdf', "<html><script>alert(1)</script></html>\n"), 'pages' => 60])
            ->assertSessionHasErrors(['book' => 'Choose a PDF file.']);

        $this->assertSame([$old], $this->files());
        $this->assertSame($old, $this->row()->book_pdf_path);
        $this->assertSame(50, $this->row()->book_pdf_pages);
    }

    public function test_the_page_count_alone_can_be_saved(): void
    {
        $path = $this->makeBook($this->conference, 50);

        $this->upload(['pages' => 64])->assertRedirect(self::ADDRESS)->assertSessionHas('status', 'Saved.');

        $this->assertSame(64, $this->row()->book_pdf_pages);
        $this->assertSame($path, $this->row()->book_pdf_path);
        $this->assertSame([$path], $this->files());
        $this->assertSame(1, ContentLog::count());
        // The same number again changes nothing and writes no line.
        $this->upload(['pages' => 64])->assertSessionHas('status', 'Saved.');
        $this->assertSame(1, ContentLog::count());
    }

    public function test_removing_deletes_the_file_and_empties_the_columns(): void
    {
        $this->makeBook($this->conference);

        $this->actingAs($this->team)->delete(self::ADDRESS)->assertRedirect(self::ADDRESS)->assertSessionHas('status', 'The file is removed.');

        $row = $this->row();
        $this->assertNull($row->book_pdf_path);
        $this->assertNull($row->book_pdf_pages);
        $this->assertNull($row->book_pdf_bytes);
        $this->assertSame([], $this->files());
        $this->assertSame(1, ContentLog::count());
    }

    public function test_removing_without_a_file_changes_nothing(): void
    {
        $this->actingAs($this->team)->delete(self::ADDRESS)->assertRedirect(self::ADDRESS)->assertSessionHas('status', 'Nothing changed: there is no file.');

        $this->assertSame(0, ContentLog::count());
        $this->assertNull($this->row()->book_pdf_path);
    }

    public function test_an_html_file_named_pdf_is_refused(): void
    {
        $this->upload(['book' => $this->bookUpload('book.pdf', "<html><body>hello</body></html>\n"), 'pages' => 5])
            ->assertSessionHasErrors(['book' => 'Choose a PDF file.']);

        $this->assertSame([], $this->files());
        $this->assertNull($this->row()->book_pdf_path);
        $this->assertSame(0, ContentLog::count());
    }

    public function test_a_pdf_with_another_extension_is_refused(): void
    {
        $this->upload(['book' => $this->bookUpload('book.html'), 'pages' => 5])->assertSessionHasErrors(['book' => 'Choose a PDF file.']);

        $this->assertSame([], $this->files());
    }

    public function test_a_file_over_40_mb_is_refused_with_the_size_message(): void
    {
        $this->upload(['book' => $this->bookUpload('big.pdf', padTo: 41 * 1024 * 1024), 'pages' => 5])
            ->assertSessionHasErrors(['book' => 'The file is too large. At most 40 MB.']);

        $this->assertSame([], $this->files());
        // Even a file of the wrong type gets the size message first.
        $this->upload(['book' => $this->bookUpload('big.html', content: '<html>', padTo: 41 * 1024 * 1024), 'pages' => 5])
            ->assertSessionHasErrors(['book' => 'The file is too large. At most 40 MB.']);
    }

    public function test_a_file_over_the_php_upload_limit_gets_the_size_message(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'ern-book-');
        $this->bookTemps[] = $path;
        file_put_contents($path, 'x');

        foreach ([UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE] as $error) {
            $this->upload(['book' => new UploadedFile($path, 'a.pdf', null, $error, true), 'pages' => 5])
                ->assertSessionHasErrors(['book' => 'The file is too large. At most 40 MB.']);
        }
        $this->assertSame([], $this->files());
    }

    public function test_a_post_over_the_php_post_limit_returns_to_the_page_with_the_message(): void
    {
        $limit = ini_get('post_max_size');
        if ($limit === false || (int) $limit === 0) {
            $this->markTestSkipped('This PHP has no post size limit.');
        }

        $response = $this->actingAs($this->team)->call('POST', self::ADDRESS, [], [], [], ['CONTENT_LENGTH' => 4_000_000_000]);

        $response->assertRedirect(self::ADDRESS.'?file=too-large');
        $response->assertHeader('X-Frame-Options');
        $this->actingAs($this->team)->get(self::ADDRESS.'?file=too-large')->assertOk()
            ->assertSee('The file is too large. At most 40 MB.')->assertSee('Not saved.');
        $this->actingAs($this->team)->get(self::ADDRESS.'?file=anything')->assertDontSee('The file is too large');
        // Another post to another address keeps the framework's plain answer.
        $this->actingAs($this->team)->call('POST', '/admin/conference/ernc27', [], [], [], ['CONTENT_LENGTH' => 4_000_000_000])->assertStatus(413);
    }

    /** @return array<string, array{mixed}> */
    public static function badPages(): array
    {
        return ['zero' => [0], 'too many' => [2001], 'empty' => [''], 'text' => ['many'], 'a fraction' => ['1.5']];
    }

    #[DataProvider('badPages')]
    public function test_pages_must_be_from_1_to_2000(mixed $pages): void
    {
        $this->upload(['book' => $this->bookUpload(), 'pages' => $pages])->assertSessionHasErrors(['pages' => 'Enter the number of pages, from 1 to 2,000.']);

        $this->assertSame([], $this->files());
        $this->assertNull($this->row()->book_pdf_path);
        foreach ([1, 2000] as $edge) {
            $this->upload(['book' => $this->bookUpload(), 'pages' => $edge])->assertSessionHasNoErrors();
        }
    }

    public function test_no_file_and_none_stored_asks_for_a_pdf(): void
    {
        $this->upload(['pages' => 12])->assertSessionHasErrors(['book' => 'Choose a PDF file.']);

        $this->assertNull($this->row()->book_pdf_pages);
        $this->assertSame(0, ContentLog::count());
    }

    public function test_a_draft_conference_can_have_its_book_uploaded(): void
    {
        $draft = Conference::factory()->draft()->create(['slug' => 'ernc28', 'name' => 'ERNC28']);

        $this->actingAs($this->team)->post('/admin/conference/ernc28/book', ['book' => $this->bookUpload(), 'pages' => 20])->assertSessionHasNoErrors();

        $this->assertNotNull($draft->fresh()->book_pdf_path);
        $this->actingAs($this->team)->get('/admin/conference/ernc28/book')->assertOk()
            ->assertSee('You can open it here once the conference is published.')->assertDontSee('/conferences/ernc28/book.pdf');
        $this->get('/conferences/ernc28/book.pdf')->assertNotFound();
    }

    public function test_the_page_names_each_state(): void
    {
        $this->conference->forceFill(['book_pdf_url' => 'https://example.org/old-book.pdf'])->save();
        $this->actingAs($this->team)->get(self::ADDRESS)->assertOk()->assertSee('No PDF is uploaded.')
            ->assertSee('Until you upload one, the site links to the book on the current website.')->assertSee('Upload the PDF')->assertDontSee('Remove the file');

        $this->makeBook($this->conference->fresh(), 130);
        $this->actingAs($this->team)->get(self::ADDRESS)->assertOk()->assertSee('130 pages, 1 KB.', false) // the invented file has a few hundred bytes
            ->assertSee('Open the PDF')->assertSee('Remove the file');
    }

    public function test_a_missing_file_is_named_on_the_page(): void
    {
        $path = $this->makeBook($this->conference);
        Storage::disk('local')->delete($path);

        $this->actingAs($this->team)->get(self::ADDRESS)->assertOk()->assertSee('The file is missing. Upload the PDF again.')->assertSee('Remove the file');
    }

    public function test_a_failed_save_deletes_the_new_file(): void
    {
        $old = $this->makeBook($this->conference, 50);
        ContentLog::creating(function () {
            throw new RuntimeException('forced');
        });

        $this->withoutExceptionHandling();
        try {
            $this->upload(['book' => $this->bookUpload(content: self::BOOK_PDF.'%new'), 'pages' => 9]);
            $this->fail('The save should have failed.');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame([$old], $this->files());
        $this->assertSame($old, $this->row()->book_pdf_path);
        $this->assertSame(50, $this->row()->book_pdf_pages);
    }

    public function test_a_forged_path_in_the_column_is_never_deleted(): void
    {
        $foreign = 'conferences/999/book-'.str_repeat('a', 40).'.pdf';
        Storage::disk('local')->put($foreign, 'x');
        $this->conference->forceFill(['book_pdf_path' => $foreign, 'book_pdf_pages' => 5, 'book_pdf_bytes' => 1])->save();

        $this->upload(['book' => $this->bookUpload(), 'pages' => 9])->assertSessionHas('status', 'The PDF is uploaded.');
        $this->assertTrue(Storage::disk('local')->exists($foreign));
        $this->actingAs($this->team)->delete(self::ADDRESS)->assertSessionHas('status', 'The file is removed.');
        $this->assertTrue(Storage::disk('local')->exists($foreign));
    }
}
