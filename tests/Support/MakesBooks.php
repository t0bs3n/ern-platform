<?php

namespace Tests\Support;

use App\Models\Conference;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * An invented minimal PDF for the R4-19 tests, built here: never a file of a real Book of Abstracts. Call deleteBookTemps() in tearDown.
 */
trait MakesBooks
{
    protected const BOOK_PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n2 0 obj\n<< /Type /Pages /Kids [] /Count 0 >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    /** @var list<string> */
    protected array $bookTemps = [];

    /** A file as the browser would send it. The name is the one the uploader gave; $padTo makes a sparse file of that many bytes. */
    protected function bookUpload(string $name = 'Secret Draft Name.pdf', ?string $content = null, ?int $padTo = null): UploadedFile
    {
        $path = sys_get_temp_dir().'/ern-book-'.bin2hex(random_bytes(6)).'.bin';
        file_put_contents($path, $content ?? self::BOOK_PDF);
        if ($padTo !== null) {
            $handle = fopen($path, 'r+');
            ftruncate($handle, $padTo);
            fclose($handle);
        }
        $this->bookTemps[] = $path;

        return new UploadedFile($path, $name, null, null, true);
    }

    protected function deleteBookTemps(): void
    {
        foreach ($this->bookTemps as $path) {
            @unlink($path);
        }
        $this->bookTemps = [];
    }

    /** Puts a book on the fake private disk under a made-up random name and sets the three columns. Returns the path. */
    protected function makeBook(Conference $conference, int $pages = 120, ?string $content = null): string
    {
        $content ??= self::BOOK_PDF;
        $path = 'conferences/'.$conference->id.'/book-'.Str::random(40).'.pdf';
        Storage::disk('local')->put($path, $content);
        $conference->forceFill(['book_pdf_path' => $path, 'book_pdf_pages' => $pages, 'book_pdf_bytes' => strlen($content)])->save();

        return $path;
    }
}
