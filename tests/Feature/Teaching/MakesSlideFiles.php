<?php

namespace Tests\Feature\Teaching;

use Illuminate\Http\UploadedFile;
use ZipArchive;

/**
 * Real files for the slides tests. `UploadedFile::fake()` reports the type from the file name, so it cannot
 * test the check of the content: these files have the content of the type they pretend to be.
 */
trait MakesSlideFiles
{
    /** @var list<string> */
    private array $madeFiles = [];

    protected function tearDownSlideFiles(): void
    {
        foreach ($this->madeFiles as $file) {
            @unlink($file);
        }
        $this->madeFiles = [];
    }

    private function tempFile(string $suffix): string
    {
        $path = sys_get_temp_dir().'/ern-slides-'.bin2hex(random_bytes(6)).$suffix;
        $this->madeFiles[] = $path;

        return $path;
    }

    private function upload(string $path, string $name): UploadedFile
    {
        // The last argument marks it as a file that came through an upload, so the framework accepts it in a test.
        return new UploadedFile($path, $name, null, null, true);
    }

    protected function pdfFile(string $name = 'speaker-slides.pdf', int $pad = 0): UploadedFile
    {
        $path = $this->tempFile('.pdf');
        file_put_contents($path, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n".str_repeat(' ', $pad));

        return $this->upload($path, $name);
    }

    protected function pptxFile(string $name = 'speaker-slides.pptx'): UploadedFile
    {
        $path = $this->tempFile('.pptx');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
        $zip->addFromString('_rels/.rels', '<Relationships/>');
        $zip->addFromString('ppt/presentation.xml', '<p:presentation/>');
        $zip->close();

        return $this->upload($path, $name);
    }

    protected function odpFile(string $name = 'speaker-slides.odp'): UploadedFile
    {
        $path = $this->tempFile('.odp');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('mimetype', 'application/vnd.oasis.opendocument.presentation');
        $zip->setCompressionName('mimetype', ZipArchive::CM_STORE);
        $zip->addFromString('content.xml', '<office:document-content/>');
        $zip->close();

        return $this->upload($path, $name);
    }

    protected function fileWith(string $content, string $name): UploadedFile
    {
        $path = $this->tempFile('.bin');
        file_put_contents($path, $content);

        return $this->upload($path, $name);
    }

    protected function exeFile(string $name = 'program.exe'): UploadedFile
    {
        return $this->fileWith("MZ\x90\x00\x03\x00\x00\x00\x04\x00\x00\x00\xff\xff\x00\x00".str_repeat("\0", 200), $name);
    }
}
