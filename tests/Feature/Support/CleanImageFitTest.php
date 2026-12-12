<?php

namespace Tests\Feature\Support;

use App\Support\CleanImage;
use App\Support\ImageRefused;
use Tests\Support\TestImages;
use Tests\TestCase;

/** R4-18: CleanImage::fit() makes a sponsor logo. Every picture is drawn by the test. */
class CleanImageFitTest extends TestCase
{
    private function refusalOf(string $bytes, string $name = 'logo.png'): string
    {
        try {
            CleanImage::fit(TestImages::upload($bytes, $name));
        } catch (ImageRefused $e) {
            return $e->reason;
        }
        $this->fail('The file was not refused.');
    }

    /** A PNG with a fully transparent picture. */
    public static function transparentPng(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 10, 20, 30, 127));
        imagefilledrectangle($image, intdiv($width, 2), intdiv($height, 2), $width - 1, $height - 1, (int) imagecolorallocatealpha($image, 200, 0, 0, 0));

        return TestImages::pngBytes($image);
    }

    public function test_fit_keeps_the_proportions_within_800_by_400(): void
    {
        $wide = CleanImage::fit(TestImages::upload(TestImages::pngBytes(TestImages::draw(1600, 400))));
        $this->assertSame([800, 200], [$wide['width'], $wide['height']]);

        $square = CleanImage::fit(TestImages::upload(TestImages::pngBytes(TestImages::draw(1000, 1000))));
        $this->assertSame([400, 400], [$square['width'], $square['height']]);

        $image = imagecreatefromstring($square['png']);
        $this->assertSame([400, 400], [imagesx($image), imagesy($image)]);

        $thin = CleanImage::fit(TestImages::upload(TestImages::pngBytes(TestImages::draw(3000, 3))));
        $this->assertSame([800, 1], [$thin['width'], $thin['height']]);
    }

    public function test_fit_never_enlarges_a_small_logo(): void
    {
        $logo = CleanImage::fit(TestImages::upload(TestImages::pngBytes(TestImages::draw(120, 60))));

        $this->assertSame([120, 60], [$logo['width'], $logo['height']]);
    }

    public function test_fit_keeps_transparency_of_a_png(): void
    {
        $logo = CleanImage::fit(TestImages::upload(self::transparentPng(200, 100)));

        $image = imagecreatefromstring($logo['png']);
        $this->assertSame(127, (imagecolorat($image, 0, 0) >> 24) & 0x7F, 'The corner stays fully transparent.');
        $this->assertSame(0, (imagecolorat($image, 199, 99) >> 24) & 0x7F, 'The drawn part stays solid.');
    }

    public function test_fit_turns_a_jpeg_upright(): void
    {
        $sideways = TestImages::withMetadata(TestImages::jpegBytes(TestImages::draw(600, 300)), 6, gps: false, comment: false, icc: false);

        $logo = CleanImage::fit(TestImages::upload($sideways, 'logo.jpg'));

        $this->assertSame([200, 400], [$logo['width'], $logo['height']]);
    }

    public function test_fit_writes_a_png_without_text_chunks(): void
    {
        $original = TestImages::pngBytes(TestImages::draw(300, 150));
        $text = 'Comment'."\0".TestImages::MARKER;
        $chunk = pack('N', strlen($text)).'tEXt'.$text.pack('N', crc32('tEXt'.$text));
        $withText = substr($original, 0, 33).$chunk.substr($original, 33);
        $this->assertStringContainsString(TestImages::MARKER, $withText);
        $this->assertNotFalse(@imagecreatefromstring($withText));

        $logo = CleanImage::fit(TestImages::upload($withText))['png'];

        $this->assertSame("\x89PNG\r\n\x1a\n", substr($logo, 0, 8));
        $this->assertStringNotContainsString(TestImages::MARKER, $logo);
        foreach (['tEXt', 'iTXt', 'zTXt', 'eXIf'] as $name) {
            $this->assertStringNotContainsString($name, $logo);
        }
    }

    public function test_fit_refuses_svg_html_gif_and_an_empty_file(): void
    {
        $gif = imagecreatetruecolor(10, 10);
        ob_start();
        imagegif($gif);
        $gifBytes = (string) ob_get_clean();

        $this->assertSame(ImageRefused::NOT_IMAGE, $this->refusalOf('<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><script>alert(1)</script></svg>'));
        $this->assertSame(ImageRefused::NOT_IMAGE, $this->refusalOf('<!doctype html><html><body><script>alert(1)</script></body></html>'));
        $this->assertSame(ImageRefused::NOT_IMAGE, $this->refusalOf($gifBytes));
        $this->assertSame(ImageRefused::NOT_IMAGE, $this->refusalOf(''));
    }

    public function test_fit_refuses_more_than_4000_pixels(): void
    {
        $this->assertSame(ImageRefused::IMAGE_TOO_LARGE, $this->refusalOf(TestImages::pngBytes(imagecreatetruecolor(4001, 1))));
        $this->assertSame(ImageRefused::IMAGE_TOO_LARGE, $this->refusalOf(TestImages::pngBytes(imagecreatetruecolor(1, 4001))));
    }

    public function test_square_still_writes_a_white_backed_jpeg(): void
    {
        $jpeg = CleanImage::square(TestImages::upload(self::transparentPng(200, 100)));

        $this->assertSame("\xFF\xD8", substr($jpeg, 0, 2));
        $this->assertTrue(TestImages::near(TestImages::pixel($jpeg, 2, 2), [255, 255, 255]));
        $size = getimagesizefromstring($jpeg);
        $this->assertSame([400, 400], [$size[0], $size[1]]);
    }
}
